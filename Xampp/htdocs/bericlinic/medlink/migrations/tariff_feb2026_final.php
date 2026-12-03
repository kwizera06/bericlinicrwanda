<?php
// Final Tariff Tables FEB2026 + BERI insurer list. Run through migrate.php. Applies ONCE (setting tariff_applied_at),
// so prices typed by staff afterwards are never overwritten. All data changes are in one transaction.
//  - public insurer (RSSB) = public column; every other insurer = private column; self pay (Rwanda) = private column
//  - foreigners = East Africa / Africa / World columns
//  - a price of 0 in the file, or a service not in the file = empty (stored 0): staff type the price when billing
//  - insurers not listed are deleted. Copies of the deleted rows go to *_removed_feb2026 so old invoices keep their patient share.

return function (PDO $pdo): void {
    $done = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key = 'tariff_applied_at'")->fetchColumn();
    if ($done !== false) { echo "  already applied on $done: nothing to change\n"; return; }

    $data = json_decode((string)@file_get_contents(__DIR__ . '/tariff_feb2026_final.json'), true);
    if (!$data || count($data) !== 3206) throw new RuntimeException('tariff data file is missing or incomplete');

    $public  = ['RSSB'];
    $private = ['PRIME', 'RADIANT', 'OLDMUTUAL', 'SANLAM', 'BRITAM', 'EDEN CARE', 'RWANDA BAR ASSOCIATION', 'EQUITY', 'UBF'];
    $new     = ['LANDY INDUSTRIES (R) Ltd' => 'LANDY', 'BERI CLINIC (Staff)' => 'BERISTAFF'];
    $remove  = ['MMI', 'UAP', 'MEDIPLAN', 'PSF', 'ITM', 'URWEGO', 'CITY MEDHUB CLINIC', 'GG MEDICAL', 'CIGNA', 'SAHAM', 'MAGERWA', 'TUGANE PHARMACY', 'General C', 'UR'];

    $idOf = $pdo->prepare("SELECT id FROM insurance_companies WHERE name = ?");
    $find = function (string $name) use ($idOf): ?int { $idOf->execute([$name]); $v = $idOf->fetchColumn(); return $v === false ? null : (int)$v; };
    foreach (array_merge($public, $private) as $n) if (!$find($n)) throw new RuntimeException("insurer not found: $n");

    // Backup tables first (DDL cannot be inside the transaction)
    foreach (['insurance_companies', 'insurance_packages', 'patient_insurance'] as $t) $pdo->exec("CREATE TABLE IF NOT EXISTS {$t}_removed_feb2026 LIKE $t");

    $pdo->beginTransaction();
    try {
        // ---- 1. remove unlisted insurers
        $ids = array_values(array_filter(array_map($find, $remove)));
        if ($ids) {
            $in = implode(',', $ids);
            $pdo->exec("REPLACE INTO insurance_companies_removed_feb2026 SELECT * FROM insurance_companies WHERE id IN ($in)");
            $pdo->exec("REPLACE INTO insurance_packages_removed_feb2026 SELECT * FROM insurance_packages WHERE company_id IN ($in)");
            $pdo->exec("REPLACE INTO patient_insurance_removed_feb2026 SELECT * FROM patient_insurance WHERE company_id IN ($in)");
            // open visits of those insurers continue as self pay (their existing invoices are not touched)
            $v = $pdo->exec("UPDATE visits v LEFT JOIN patient_insurance pi ON pi.id = v.insurance_id AND pi.patient_id = v.patient_id
                             SET v.payment_type = 'self_pay', v.insurance_id = NULL, v.insurance_status = NULL, v.insurance_note = 'Insurer removed'
                             WHERE v.status IN ('open','in_progress') AND v.payment_type <> 'self_pay' AND COALESCE(pi.company_id, v.insurance_id) IN ($in)");
            $a = $pdo->exec("DELETE FROM insurance_procedure_prices WHERE insurance_id IN ($in)");
            $b = $pdo->exec("DELETE FROM item_insurance_prices WHERE insurance_id IN ($in)");
            $c = $pdo->exec("DELETE FROM patient_insurance WHERE company_id IN ($in)");
            $pdo->exec("DELETE FROM insurance_packages WHERE company_id IN ($in)");
            $d = $pdo->exec("DELETE FROM insurance_companies WHERE id IN ($in)");
            echo "  insurers deleted: $d | patient insurance records: $c | service prices: $a | drug prices: $b | open visits set to self pay: $v\n";
        }

        // ---- 2. add new insurers, set groups
        $add = $pdo->prepare("INSERT INTO insurance_companies (name, code, contact_person, email, phone, address, status, tariff_group) VALUES (?, ?, '', '', '', '', 'active', 'private')");
        foreach ($new as $name => $code) if (!$find($name)) { $add->execute([$name, $code]); echo "  insurer added: $name\n"; }
        $group = $pdo->prepare("UPDATE insurance_companies SET tariff_group = ?, status = 'active' WHERE name = ?");
        foreach ($public as $n) $group->execute(['public', $n]);
        foreach (array_merge($private, array_keys($new)) as $n) $group->execute(['private', $n]);

        // ---- 3. service prices (no service is removed)
        $pdo->exec("UPDATE service_catalog SET primary_health_facility = 0, secondary_health_facility = 0, tertiary_health_facility = 0,
                    price_public = 0, price_private = 0, price_non_insured = 0, price_east_africa = 0, price_africa = 0, price_world = 0");
        $byCode = [];
        foreach ($pdo->query("SELECT id, rhic, speciality FROM service_catalog WHERE rhic IS NOT NULL AND rhic <> '' ORDER BY id")->fetchAll() as $r)
            $byCode[strtoupper(trim($r['rhic']))][] = $r;
        // speciality for a new service: the most common one among services with the same code prefix
        $spec = function (string $code, string $kind) use ($byCode): string {
            $prefix = substr($code, 0, strrpos($code, '-') + 1); $n = [];
            foreach ($byCode as $c => $rows) if (str_starts_with($c, $prefix)) foreach ($rows as $r) $n[$r['speciality']] = ($n[$r['speciality']] ?? 0) + 1;
            arsort($n);
            return $n ? (string)array_key_first($n) : ($kind === 'Acts' ? 'Medical Procedures' : $kind);
        };
        $price = $pdo->prepare("UPDATE service_catalog SET primary_health_facility = ?, secondary_health_facility = ?, tertiary_health_facility = ?,
                    price_public = ?, price_private = ?, price_non_insured = ?, price_east_africa = ?, price_africa = ?, price_world = ? WHERE id = ?");
        $insert = $pdo->prepare("INSERT INTO service_catalog (rhic, speciality, procedure_name, is_active) VALUES (?, ?, ?, 1)");
        $updated = $created = 0; $priced = [];
        foreach ($data as [$code, $kind, $name, $pub, $pri, $ea, $af, $wo]) {
            $key = strtoupper($code);
            $targets = array_map(fn($r) => (int)$r['id'], $byCode[$key] ?? []);
            if (!$targets) { $insert->execute([$code, $spec($key, $kind), $name]); $targets = [(int)$pdo->lastInsertId()]; $created++; }
            else $updated += count($targets);
            foreach ($targets as $sid) {
                // facility price = self-pay price, so every screen shows the same self-pay amount
                $price->execute([$pri, $pri, $pri, $pub, $pri, $pri, $ea, $af, $wo, $sid]);
                if ($pub > 0 || $pri > 0) $priced[$sid] = [$pub, $pri];
            }
        }
        echo "  services priced from the tariff: $updated | new services: $created\n";

        // ---- 4. every kept insurer gets its group's price
        $in = [];
        foreach (array_merge($public, $private, array_keys($new)) as $n) $in[$find($n)] = in_array($n, $public, true) ? 0 : 1;
        $pdo->exec("DELETE FROM insurance_procedure_prices WHERE insurance_id IN (" . implode(',', array_keys($in)) . ")");
        $rows = 0; $batch = [];
        $flush = function () use (&$batch, &$rows, $pdo) {
            if (!$batch) return;
            $pdo->exec("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price, primary_price, secondary_price) VALUES " . implode(',', $batch));
            $rows += count($batch); $batch = [];
        };
        foreach ($priced as $sid => $p) foreach ($in as $insId => $col) {
            $v = (int)$p[$col];
            if ($v <= 0) continue;
            $batch[] = "($sid,$insId,$v,$v,$v)";
            if (count($batch) >= 1000) $flush();
        }
        $flush();
        echo "  insurer price rows written: $rows\n";

        // invoices created before this moment keep their prices on Recalculate
        $pdo->exec("INSERT INTO hospital_settings (setting_key, setting_value) VALUES ('tariff_applied_at', NOW())");
        $pdo->commit();
        echo "  UPDATED: tariff applied\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e; // nothing of the tariff was changed
    }
};
