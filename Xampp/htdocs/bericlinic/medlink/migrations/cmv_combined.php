<?php
// CMV IgM and CMV IgG become ONE exam, "CMV IgM/IgG", at 4,000 RWF for every insurer and for private (self pay) patients.
// Run through migrate.php. Applies ONCE (setting cmv_combined_v1), so a price changed by staff afterwards is never overwritten.
// The two old exams are only hidden (is_active = 0): invoices, orders and results already made with them are not touched.

return function (PDO $pdo): void {
    $name = 'CMV IgM/IgG'; $price = 4000;
    $done = $pdo->query("SELECT setting_value FROM hospital_settings WHERE setting_key = 'cmv_combined_v1'")->fetchColumn();
    if ($done !== false) { echo "  already applied on $done: nothing to change\n"; return; }

    $byName = $pdo->prepare("SELECT id, speciality, ichi_code FROM service_catalog WHERE LOWER(TRIM(procedure_name)) = LOWER(?) ORDER BY is_active DESC, id");
    $find = function (string $n) use ($byName): array { $byName->execute([$n]); return $byName->fetchAll(PDO::FETCH_ASSOC); };
    $igm = $find('CMV IgM'); $igg = $find('CMV IgG');
    if (!$igm || !$igg) throw new RuntimeException('CMV IgM or CMV IgG not found in the service catalog');

    $pdo->beginTransaction();
    try {
        $new = (int)($find($name)[0]['id'] ?? 0);
        if (!$new) {
            $pdo->prepare("INSERT INTO service_catalog (speciality, ichi_code, procedure_name) VALUES (?, ?, ?)")
                ->execute([$igm[0]['speciality'], $igm[0]['ichi_code'], $name]);
            $new = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("UPDATE service_catalog SET is_active = 1, primary_health_facility = ?, secondary_health_facility = ?, tertiary_health_facility = ?,
                       price_public = ?, price_private = ?, price_non_insured = ?, price_east_africa = ?, price_africa = ?, price_world = ? WHERE id = ?")
            ->execute(array_merge(array_fill(0, 9, $price), [$new]));
        $ins = $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price) SELECT ?, id, ? FROM insurance_companies ON DUPLICATE KEY UPDATE price = VALUES(price)");
        $ins->execute([$new, $price]);

        // Results: the parameters of both exams, or one Negative / Positive line for each when none was set up
        $has = $pdo->prepare("SELECT COUNT(*) FROM lab_test_parameters WHERE service_id = ?");
        $has->execute([$new]);
        if (!$has->fetchColumn()) {
            $copy = $pdo->prepare("INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, normal_min, normal_max, options, normal_value, sort_order)
                SELECT ?, test_name, param_type, unit, normal_min, normal_max, options, normal_value, ? + sort_order FROM lab_test_parameters WHERE service_id = ? ORDER BY sort_order, id");
            $line = $pdo->prepare("INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, options, normal_value, sort_order) VALUES (?, ?, 'pos_neg', '', 'Negative,Positive', 'Negative', ?)");
            foreach ([['CMV IgM', $igm[0]['id'], 0], ['CMV IgG', $igg[0]['id'], 100]] as [$label, $old, $sort]) {
                $copy->execute([$new, $sort, $old]);
                if (!$copy->rowCount()) $line->execute([$new, $label, $sort + 1]);
            }
        }
        // Consumables linked to either exam (an item used by both is taken once)
        $items = $pdo->prepare("INSERT IGNORE INTO service_catalog_items (service_id, item_id, default_quantity, store_id, notes)
            SELECT ?, item_id, default_quantity, store_id, notes FROM service_catalog_items WHERE service_id = ?");
        $hide = $pdo->prepare("UPDATE service_catalog SET is_active = 0 WHERE id = ?");
        foreach (array_merge($igm, $igg) as $old) { $items->execute([$new, $old['id']]); $hide->execute([$old['id']]); }

        $pdo->prepare("INSERT INTO hospital_settings (setting_key, setting_value) VALUES ('cmv_combined_v1', ?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    echo "  $name (service $new): $price RWF for all insurers and private; CMV IgM and CMV IgG hidden\n";
};
