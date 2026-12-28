<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/insurance/settlement.php
// Processes an insurance payment settlement as one journal entry (via fin_post):
// Dr write-off loss (ins_writeoff), Dr WHT 3% (wht_receivable), Dr bank; Cr insurance receivable

require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/activity_log.php';
require_once __DIR__ . '/../../includes/finance_posting.php';

function jsonResponse($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit();
}
function success($data = null, $message = 'Success', $status = 200) {
    jsonResponse(['success' => true, 'message' => $message, 'data' => $data], $status);
}
function error($message, $status = 400) {
    jsonResponse(['success' => false, 'message' => $message], $status);
}

function ins_is_private(array $company): bool {
    return ((int)($company['id'] ?? 0) === 14)
        || in_array(strtolower(trim((string)($company['name'] ?? ''))), ['private','prive'], true);
}

/**
 * One rule for "what does insurer X owe us" - used by every number on the Insurance pages.
 * An invoice belongs to the insurer in invoices.insurance_id (the same field the ledger posts by).
 * Insurer share = what the ledger holds on that insurer's receivable account for the invoice
 * (so it always adds up to the Balance column); settled = posted settlement lines.
 * ponytail: ledger-driven; month/year of 0 means all.
 */
function ins_invoice_rows(PDO $pdo, int $insuranceId, int $month = 0, int $year = 0): array {
    $sql = "SELECT i.id, i.invoice_no, i.visit_id, i.patient_id, i.total, i.status, i.created_at,
                   YEAR(i.created_at) AS yr, MONTH(i.created_at) AS mo,
                   COALESCE((SELECT SUM(jl.debit - jl.credit)
                             FROM journal_entries je
                             JOIN journal_entry_lines jl ON jl.journal_entry_id = je.id
                             JOIN chart_of_accounts a ON a.id = jl.account_id
                             WHERE je.reference_type IN ('invoice','invoice_adj') AND je.reference_id = CAST(i.id AS CHAR)
                               AND a.linked_insurance_id = i.insurance_id), 0) AS insurer_share,
                   COALESCE((SELECT SUM(l.settled_amount) FROM insurance_settlement_lines l
                             JOIN insurance_settlements s ON s.id = l.settlement_id AND s.status = 'posted'
                             WHERE l.invoice_id = i.id AND s.insurance_id = $insuranceId), 0) AS insurer_settled,
                   NOT (i.insurance_id <=> $insuranceId) AS beri_part, i.beri_share
            FROM invoices i
            WHERE ((i.insurance_id = ? AND i.payment_type IN ('insurance','mixed'))" . ($insuranceId === beri_insurer_id($pdo) ? " OR i.beri_share > 0" : '') . ") AND i.status <> 'cancelled'";
    $params = [$insuranceId];
    if ($month) { $sql .= " AND MONTH(i.created_at) = ?"; $params[] = $month; }
    if ($year)  { $sql .= " AND YEAR(i.created_at) = ?";  $params[] = $year; }
    $sql .= " ORDER BY i.created_at, i.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['total']         = round((float)$r['total'], 2);
        $r['insurer_share'] = round((float)$r['insurer_share'], 2);
        // employee who used another insurer: BERI's bill is only the part it covers
        if ($r['beri_part']) $r['total'] = $r['insurer_share'] = round((float)$r['beri_share'], 2);
        $r['insurer_settled'] = round((float)$r['insurer_settled'], 2);
        $r['patient_share'] = round($r['total'] - $r['insurer_share'], 2);
        $r['outstanding']   = round($r['insurer_share'] - $r['insurer_settled'], 2);
        $out[] = $r;
    }
    return $out;
}

/** Invoices of the month that still owe this insurer money (oldest first), so a month can be settled in parts. */
function ins_outstanding_invoices(PDO $pdo, int $insuranceId, int $month, int $year, bool $isPrivate): array {
    if (!$isPrivate) {
        return array_values(array_filter(ins_invoice_rows($pdo, $insuranceId, $month, $year), fn($r) => $r['outstanding'] > 0.005));
    }
    $sql = "SELECT i.id, i.invoice_no, i.patient_id, i.total, i.paid_amount, i.balance,
                   i.status, i.payment_type, i.insurance_id, i.created_at,
                   COALESCE((SELECT SUM(l.settled_amount) FROM insurance_settlement_lines l WHERE l.invoice_id = i.id), 0) AS insurer_settled
            FROM invoices i
            LEFT JOIN visits v ON v.id = i.visit_id
            WHERE i.status <> 'cancelled'
              AND MONTH(i.created_at) = ? AND YEAR(i.created_at) = ?
              AND (i.payment_type = 'self_pay' OR i.insurance_id = 14 OR v.insurance_id = 14
                  OR EXISTS (SELECT 1 FROM patient_insurance pi WHERE pi.patient_id = i.patient_id AND pi.company_id = 14 AND pi.is_primary = 1))
            ORDER BY i.created_at, i.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$month, $year]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $total = round((float)$r['total'], 2);
        if ($total <= 0) continue;
        $outstanding = round($total - (float)$r['insurer_settled'], 2);
        if ($outstanding <= 0.005) continue;
        $r['patient_share'] = 0.0;
        $r['insurer_share'] = $total;
        $r['outstanding'] = $outstanding;
        $out[] = $r;
    }
    return $out;
}

$method = $_SERVER['REQUEST_METHOD'];

try {

    // ===== GET - Monthly Invoice Data =====
    if ($method === 'GET') {
        $action = $_GET['action'] ?? '';
        
    // Non-insured (self-pay) patients who still owe money on invoices of completed visits.
    if ($action === 'non_insured_unpaid') {
        $stmt = $pdo->query("
            SELECT p.id, p.patient_no, p.first_name, p.last_name, p.phone, DATE_FORMAT(v.created_at, '%Y-%m') AS ym,
                   COUNT(DISTINCT v.id) AS visits, SUM(i.total) AS billed, SUM(i.paid_amount) AS paid, SUM(i.balance) AS unpaid
            FROM invoices i
            JOIN visits v ON v.id = i.visit_id AND v.status = 'completed'
            JOIN patients p ON p.id = i.patient_id
            WHERE (i.payment_type NOT IN ('insurance','mixed') OR i.insurance_id = " . FIN_PRIVATE_INSURER . ")
              AND i.status IN ('issued','partial') AND i.balance > 0
            GROUP BY p.id, ym ORDER BY ym DESC, unpaid DESC");
        success($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

        // Patients of one insurance company: registered members plus anyone with invoices under it.
        // Amounts come from the same per-invoice rows as the Balance and the Months list.
        if ($action === 'company_patients') {
            $insuranceId = (int)($_GET['insurance_id'] ?? 0);
            if (!$insuranceId) error('insurance_id required', 422);
            $month = (int)($_GET['month'] ?? 0);
            $year  = (int)($_GET['year'] ?? 0);
            $amt = [];
            foreach (ins_invoice_rows($pdo, $insuranceId, $month, $year) as $r) {
                $a = &$amt[(int)$r['patient_id']];
                $a['billed'] = ($a['billed'] ?? 0) + $r['total'];
                $a['insurance_share'] = ($a['insurance_share'] ?? 0) + $r['insurer_share'];
                $a['settled'] = ($a['settled'] ?? 0) + $r['insurer_settled'];
                unset($a);
            }
            $stmt = $pdo->prepare("
                SELECT p.id, p.patient_no, p.first_name, p.last_name, p.gender, p.date_of_birth, p.phone,
                       pi.member_number, pi.status AS ins_status, ip.name AS package_name
                FROM patients p
                LEFT JOIN (SELECT patient_id, MIN(id) AS pid FROM patient_insurance WHERE company_id = ? GROUP BY patient_id) m ON m.patient_id = p.id
                LEFT JOIN patient_insurance pi ON pi.id = m.pid
                LEFT JOIN insurance_packages ip ON ip.id = pi.package_id
                WHERE m.pid IS NOT NULL
                   OR EXISTS (SELECT 1 FROM invoices x WHERE x.patient_id = p.id AND ((x.insurance_id = ? AND x.payment_type IN ('insurance','mixed'))" . ($insuranceId === beri_insurer_id($pdo) ? " OR x.beri_share > 0" : '') . ") AND x.status <> 'cancelled')
                ORDER BY p.first_name, p.last_name
            ");
            $stmt->execute([$insuranceId, $insuranceId]);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$row) {
                $a = $amt[(int)$row['id']] ?? [];
                $row['billed'] = round($a['billed'] ?? 0, 2);
                $row['insurance_share'] = round($a['insurance_share'] ?? 0, 2);
                $row['settled'] = round($a['settled'] ?? 0, 2);
                $row['outstanding'] = round($row['insurance_share'] - $row['settled'], 2);
                $row['ins_status'] = $row['ins_status'] ?? 'no policy';
            }
            unset($row);
            // With a month/year chosen, list only patients billed in that period
            if ($month || $year) $rows = array_values(array_filter($rows, fn($r) => $r['billed'] > 0));
            success($rows);
        }

        // Non-insured (self-pay) patients who still owe money on invoices of completed visits.
        if ($action === 'non_insured_unpaid') {
            $stmt = $pdo->query("
                SELECT p.id, p.patient_no, p.first_name, p.last_name, p.phone, DATE_FORMAT(v.created_at, '%Y-%m') AS ym,
                       COUNT(DISTINCT v.id) AS visits, SUM(i.total) AS billed, SUM(i.paid_amount) AS paid, SUM(i.balance) AS unpaid
                FROM invoices i
                JOIN visits v ON v.id = i.visit_id AND v.status = 'completed'
                JOIN patients p ON p.id = i.patient_id
                WHERE (i.payment_type NOT IN ('insurance','mixed') OR i.insurance_id = 14) -- 14 = PRIVE (FIN_PRIVATE_INSURER)
                  AND i.status IN ('issued','partial') AND i.balance > 0
                GROUP BY p.id, ym ORDER BY ym DESC, unpaid DESC");
            success($stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($action === 'monthly_invoice') {
            $insuranceId = (int)($_GET['insurance_id'] ?? 0);
            $month = (int)($_GET['month'] ?? 0);
            $year = (int)($_GET['year'] ?? 0);
            
            if (!$insuranceId) error('insurance_id required', 422);
            if (!$month || $month < 1 || $month > 12) error('Valid month (1-12) required', 422);
            if (!$year || $year < 2020) error('Valid year required', 422);
            
            // Get insurance company details
            $compStmt = $pdo->prepare("SELECT * FROM insurance_companies WHERE id = ?");
            $compStmt->execute([$insuranceId]);
            $company = $compStmt->fetch();
            if (!$company) error('Insurance company not found', 404);
            
            $isPrivate = ($insuranceId == 14 || strtolower($company['name']) === 'private');
            $whereClause = $isPrivate
                ? "(i.payment_type = 'self_pay' OR v.payment_type = 'self_pay' OR i.insurance_id = 14 OR v.insurance_id = 14 OR pi_ins.company_id = 14)"
                : "((i.insurance_id = ? AND i.payment_type IN ('insurance','mixed'))" . ($insuranceId === beri_insurer_id($pdo) ? " OR i.beri_share > 0" : '') . ") AND i.status <> 'cancelled'";
            $beriPart = $isPrivate ? '0' : "NOT (i.insurance_id <=> $insuranceId)";   // BERI insurance: employees who used another insurer, kept on their own row

            // Group by visit_id so one row = one patient visit (a visit may have multiple invoices)
            $stmt = $pdo->prepare("
                SELECT
                    i.visit_id,
                    p.id AS patient_id,
                    v.visit_no,
                    MIN(DATE(i.created_at)) AS visit_date,
                    p.first_name,
                    p.last_name,
                    p.date_of_birth,
                    p.gender,
                    pi_ins.member_number,
                    pi_ins.principal_member_number,
                    COALESCE(ip.copayment_percentage, " . ($isPrivate ? "100" : "15") . ") AS copayment_percentage,
                    SUM(ii.total) AS gross_total, $beriPart AS beri_part
                FROM invoices i
                JOIN invoice_items ii ON ii.invoice_id = i.id
                LEFT JOIN service_catalog sc ON sc.id = ii.service_id
                JOIN patients p ON p.id = i.patient_id
                LEFT JOIN visits v ON v.id = i.visit_id
                LEFT JOIN patient_insurance pi_ins ON pi_ins.id = (SELECT MIN(px.id) FROM patient_insurance px WHERE px.patient_id = p.id AND px.company_id = ?)
                LEFT JOIN insurance_packages ip ON ip.id = pi_ins.package_id
                WHERE {$whereClause}" . ($isPrivate ? '' : " AND ii.is_private = 0") . "
                  AND MONTH(i.created_at) = ?
                  AND YEAR(i.created_at) = ?
                GROUP BY i.visit_id, v.visit_no, p.id, p.first_name, p.last_name, p.date_of_birth, p.gender,
                         pi_ins.member_number, pi_ins.principal_member_number, ip.copayment_percentage, beri_part
                ORDER BY visit_date ASC
            ");
            if ($isPrivate) {
                $stmt->execute([$insuranceId, $month, $year]);
            } else {
                $stmt->execute([$insuranceId, $insuranceId, $month, $year]);
            }
            $rows = $stmt->fetchAll();

            // Insurer share per visit comes from the ledger rows (same figure as Balance / Months / Patients)
            $shareByVisit = $beriLines = [];
            if (!$isPrivate) foreach (ins_invoice_rows($pdo, $insuranceId, $month, $year) as $ir) {
                $k = (int)$ir['visit_id'] . '|' . (int)$ir['patient_id'] . '|' . (int)$ir['beri_part'];
                $shareByVisit[$k] = ($shareByVisit[$k] ?? 0) + $ir['insurer_share'];
                if ($ir['beri_part']) $beriLines[$k] = ($beriLines[$k] ?? []) + (beri_split($pdo, (int)$ir['id'])['lines'] ?? []);   // BERI's part of each bill line
            }

            // Every invoice item lands in exactly ONE column, decided by the same rule the ledger uses for revenue
            // (fin_revenue_key), so the columns add up to the bill and nothing is counted twice.
            $itemStmt = $pdo->prepare("
                SELECT i.visit_id, i.patient_id, LOWER(TRIM(COALESCE(ii.category,''))) AS c, LOWER(TRIM(COALESCE(sc.speciality,''))) AS s, SUM(ii.total) AS t, $beriPart AS beri_part
                FROM invoices i
                JOIN invoice_items ii ON ii.invoice_id = i.id
                LEFT JOIN service_catalog sc ON sc.id = ii.service_id
                JOIN patients p ON p.id = i.patient_id
                LEFT JOIN visits v ON v.id = i.visit_id
                LEFT JOIN patient_insurance pi_ins ON pi_ins.id = (SELECT MIN(px.id) FROM patient_insurance px WHERE px.patient_id = p.id AND px.company_id = ?)
                WHERE {$whereClause}" . ($isPrivate ? '' : " AND ii.is_private = 0") . "
                  AND MONTH(i.created_at) = ?
                  AND YEAR(i.created_at) = ?
                GROUP BY i.visit_id, i.patient_id, c, s, beri_part
            ");
            $itemStmt->execute($isPrivate ? [$insuranceId, $month, $year] : [$insuranceId, $insuranceId, $month, $year]);
            $bucketOf = ['rev_consultation' => 'consult', 'rev_accommodation' => 'hosp', 'rev_lab' => 'lab', 'rev_radiology' => 'imaging', 'rev_pharmacy' => 'med'];
            $buckets = [];
            foreach ($itemStmt->fetchAll() as $it) {
                $col = $bucketOf[fin_revenue_key($it['c'], $it['s'])] ?? 'proc'; // nursing, dentistry, surgery, emergency, physio, ... = procedures
                $k = (int)$it['visit_id'] . '|' . (int)$it['patient_id'] . '|' . (int)$it['beri_part'];
                $buckets[$k][$col] = ($buckets[$k][$col] ?? 0) + (float)$it['t'];
            }

            if ($beriLines) {   // rows of employees who used another insurer: BERI's part only, each line in its column
                $ids = implode(',', array_merge(...array_map('array_keys', array_values($beriLines))) ?: [0]);
                $cat = $pdo->query("SELECT ii.id, LOWER(TRIM(COALESCE(ii.category,''))) AS c, LOWER(TRIM(COALESCE(sc.speciality,''))) AS s FROM invoice_items ii LEFT JOIN service_catalog sc ON sc.id = ii.service_id WHERE ii.id IN ($ids)")->fetchAll(PDO::FETCH_UNIQUE);
                foreach ($beriLines as $k => $parts) {
                    $buckets[$k] = [];
                    foreach ($parts as $iid => $amt) { $col = $bucketOf[fin_revenue_key($cat[$iid]['c'], $cat[$iid]['s'])] ?? 'proc'; $buckets[$k][$col] = ($buckets[$k][$col] ?? 0) + $amt; }
                }
            }

            $processedItems = [];
            $total = 0;
            $totConsult = 0; $totHosp = 0; $totLab = 0; $totImaging = 0; $totProc = 0; $totMed = 0;
            $totBenef = 0; $totGross = 0;
            
            foreach ($rows as $row) {
                $grossBill = (float)$row['gross_total'];
                if ($grossBill <= 0) continue;

                $copayPct = (float)($row['copayment_percentage'] ?? 100);

                // Columns are the FULL (100%) bill; patient pays copay%, insurer pays the rest.
                $key     = (int)$row['visit_id'] . '|' . (int)$row['patient_id'] . '|' . (int)$row['beri_part'];
                $bk      = $buckets[$key] ?? [];
                if ($row['beri_part'] && ($grossBill = $shareByVisit[$key] ?? 0) <= 0) continue;   // the bill to BERI is its part only
                $consult = round($bk['consult'] ?? 0, 0);
                $hosp    = round($bk['hosp'] ?? 0, 0);
                $lab     = round($bk['lab'] ?? 0, 0);
                $imaging = round($bk['imaging'] ?? 0, 0);
                $med     = round($bk['med'] ?? 0, 0);
                // Procedures & materials = what is left, so the row always foots to the bill (also absorbs rounding)
                $proc    = round($grossBill, 0) - $consult - $hosp - $lab - $imaging - $med;

                $rowTotal   = round($grossBill, 0);
                $insShare   = $isPrivate ? 0 : round($shareByVisit[$key] ?? 0, 2);
                $benefShare = $isPrivate ? $rowTotal : round($rowTotal - $insShare, 2);
                
                // Prefer patient's own member number, else principal
                $memberNo = $row['member_number'] ?: $row['principal_member_number'] ?: '';
                
                $processedItems[] = [
                    'visit_no'       => $row['visit_no'] ?: '',
                    'patient_name'   => $row['first_name'] . ' ' . $row['last_name'],
                    'date_of_birth'  => $row['date_of_birth'] ?: '',
                    'gender'         => $row['gender'] ?: '',
                    'member_number'  => $memberNo,
                    'relationship'   => 'Self',
                    'date'           => $row['visit_date'],
                    'consult'        => $consult,
                    'hosp'           => $hosp,
                    'lab'            => $lab,
                    'imaging'        => $imaging,
                    'proc'           => $proc,
                    'med'            => $med,
                    'total'          => $rowTotal,
                    'beneficiary'    => $benefShare,
                    'insurance'      => $insShare,
                    'amount'         => $isPrivate ? $rowTotal : $insShare
                ];
                
                $total      += $isPrivate ? $rowTotal : $insShare; // invoice amount = insurer share
                $totGross   += $rowTotal;
                $totConsult += $consult;
                $totHosp    += $hosp;
                $totLab     += $lab;
                $totImaging += $imaging;
                $totProc    += $proc;
                $totMed     += $med;
                $totBenef   += $benefShare;
            }
            
            $months = ['','January','February','March','April','May','June','July','August','September','October','November','December'];

            // SEC-07: what is still owed after any earlier settlement lines
            $outstandingRows = ins_outstanding_invoices($pdo, $insuranceId, $month, $year, $isPrivate);
            $outstandingTotal = round(array_sum(array_column($outstandingRows, 'outstanding')), 2);

            success([
                'insurance_id'      => $insuranceId,
                'insurance_name'    => $company['name'],
                'insurance_code'    => $company['code'],
                'insurance_contact' => $company['contact_person'],
                'insurance_phone'   => $company['phone'],
                'insurance_email'   => $company['email'],
                'insurance_address' => $company['address'],
                'month'             => $month,
                'year'              => $year,
                'month_name'        => $months[$month],
                'items'             => $processedItems,
                'total'             => $total,
                'outstanding_total' => $outstandingTotal,
                'outstanding_invoices' => count($outstandingRows),
                'totals'            => [
                    'consult'    => $totConsult,
                    'hosp'       => $totHosp,
                    'lab'        => $totLab,
                    'imaging'    => $totImaging,
                    'proc'       => $totProc,
                    'med'        => $totMed,
                    'total'      => $totGross,
                    'beneficiary'=> $totBenef,
                    'insurance'  => $isPrivate ? 0 : $totGross - $totBenef
                ],
                'item_count'        => count($processedItems)
            ]);
        }

        // ===== GET - Paid/Pending months per insurance =====
        if ($action === 'paid_pending_months') {
            $insuranceId = (int)($_GET['insurance_id'] ?? 0);
            if (!$insuranceId) error('insurance_id required', 422);

            // Get insurance company details
            $compStmt = $pdo->prepare("SELECT * FROM insurance_companies WHERE id = ?");
            $compStmt->execute([$insuranceId]);
            $company = $compStmt->fetch();
            if (!$company) error('Insurance company not found', 404);

            $isPrivate = ($insuranceId == 14 || strtolower($company['name']) === 'private');

            if (!$isPrivate) {
                // Insurer share per month, and what is still unsettled; paid = nothing left to collect from the insurer
                $monthsNames = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
                $agg = [];
                foreach (ins_invoice_rows($pdo, $insuranceId) as $r) {
                    $k = $r['yr'] . '-' . $r['mo'];
                    $e = &$agg[$k];
                    $e = $e ?? ['month' => (int)$r['mo'], 'year' => (int)$r['yr'], 'total_amount' => 0.0, 'pending_amount' => 0.0, 'gross_amount' => 0.0, 'invoice_count' => 0];
                    $e['total_amount'] += $r['insurer_share'];
                    $e['gross_amount'] += $r['total'];
                    $e['pending_amount'] += max(0, $r['outstanding']);
                    $e['invoice_count']++;
                    unset($e);
                }
                uasort($agg, fn($x, $y) => [$y['year'], $y['month']] <=> [$x['year'], $x['month']]);
                $paid = []; $pending = [];
                foreach ($agg as $e) {
                    $e['total_amount'] = round($e['total_amount'], 2);
                    $e['pending_amount'] = round($e['pending_amount'], 2);
                    $e['gross_amount'] = round($e['gross_amount'], 2);
                    $e['month_name'] = $monthsNames[$e['month']];
                    $e['status'] = $e['pending_amount'] > 0.005 ? 'pending' : 'paid';
                    if ($e['status'] === 'paid') $paid[] = $e; else $pending[] = $e;
                }
                success(['insurance_id' => $insuranceId, 'insurance_name' => $company['name'], 'pending' => $pending, 'paid' => $paid]);
            }
            $whereClause = $isPrivate
                ? "(i.payment_type = 'self_pay' OR v.payment_type = 'self_pay' OR i.insurance_id = 14 OR v.insurance_id = 14 OR pi_ins.company_id = 14)"
                : "(i.insurance_id = ? OR v.insurance_id = ? OR pi_ins.company_id = ? OR EXISTS (SELECT 1 FROM patient_insurance pi2 WHERE pi2.patient_id = p.id AND pi2.company_id = ? AND (pi2.id = i.insurance_id OR pi2.id = v.insurance_id OR pi2.is_primary = 1))) AND (i.payment_type = 'insurance' OR v.payment_type = 'insurance')";

            // Find every month/year that has insurance invoices
            $stmt = $pdo->prepare("
                SELECT
                    YEAR(i.created_at)  AS yr,
                    MONTH(i.created_at) AS mo,
                    SUM(i.total)        AS total_amount,
                    SUM(i.balance)      AS pending_amount,
                    COUNT(DISTINCT i.id) AS invoice_count,
                    SUM(CASE WHEN i.status IN ('paid','cancelled') THEN 1 ELSE 0 END) AS paid_count
                FROM invoices i
                JOIN patients p ON p.id = i.patient_id
                LEFT JOIN visits v ON v.id = i.visit_id
                LEFT JOIN patient_insurance pi_ins ON pi_ins.patient_id = p.id AND pi_ins.company_id = ?
                WHERE {$whereClause}
                GROUP BY YEAR(i.created_at), MONTH(i.created_at)
                ORDER BY yr DESC, mo DESC
            ");
            if ($isPrivate) {
                $stmt->execute([$insuranceId]);
            } else {
                $stmt->execute([$insuranceId, $insuranceId, $insuranceId, $insuranceId, $insuranceId]);
            }
            $rows = $stmt->fetchAll();

            $months = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
            $paid = [];
            $pending = [];

            foreach ($rows as $row) {
                $isPaid = ((int)$row['paid_count'] === (int)$row['invoice_count']);
                $entry = [
                    'month'          => (int)$row['mo'],
                    'year'           => (int)$row['yr'],
                    'month_name'     => $months[(int)$row['mo']],
                    'total_amount'   => (float)$row['total_amount'],
                    'pending_amount' => (float)$row['pending_amount'],
                    'invoice_count'  => (int)$row['invoice_count'],
                    'status'         => $isPaid ? 'paid' : 'pending'
                ];
                if ($isPaid) $paid[] = $entry;
                else         $pending[] = $entry;
            }

            success([
                'insurance_id'   => $insuranceId,
                'insurance_name' => $company['name'],
                'pending'        => $pending,
                'paid'           => $paid
            ]);
        }
        
        error('Invalid action', 400);
    }

    if ($method !== 'POST') error('Method not allowed', 405);

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    $insuranceId    = (int)($input['insurance_id'] ?? 0);
    $insuranceAccId = (int)($input['insurance_account_id'] ?? 0);
    $bankAccountId  = (int)($input['bank_account_id'] ?? 0);
    $writeoffAmount = round(max(0, (float)($input['writeoff_amount'] ?? 0)), 2);
    $whtAmount      = round(max(0, (float)($input['wht_amount'] ?? 0)), 2);
    $netAmount      = round(max(0, (float)($input['net_amount'] ?? 0)), 2);
    $entryDate      = (string)($input['entry_date'] ?? date('Y-m-d'));
    $reference      = trim((string)($input['reference'] ?? ''));
    $month          = (int)($input['month'] ?? 0);
    $year           = (int)($input['year'] ?? 0);

    if (!$insuranceId) error('insurance_id required', 422);
    if (!$insuranceAccId) error('insurance_account_id required', 422);
    if (!$bankAccountId) error('bank_account_id required', 422);
    if (!$month || $month < 1 || $month > 12) error('Valid month (1-12) is required', 422);
    if (!$year || $year < 2020) error('Valid year is required', 422);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) error('Invalid entry_date', 422);

    $settlementTotal = round($writeoffAmount + $whtAmount + $netAmount, 2);
    if ($settlementTotal <= 0) error('Settlement total must be greater than 0', 422);

    $accCheck = $pdo->prepare("SELECT id, account_name FROM chart_of_accounts WHERE id = ? AND linked_insurance_id = ?");
    $accCheck->execute([$insuranceAccId, $insuranceId]);
    if (!$accCheck->fetch()) error('Insurance receivable account not found', 404);

    $bankCheck = $pdo->prepare("SELECT id, account_name FROM chart_of_accounts WHERE id = ? AND parent_id = 3");
    $bankCheck->execute([$bankAccountId]);
    if (!$bankCheck->fetch()) error('Bank account not found', 404);

    $compStmt = $pdo->prepare("SELECT * FROM insurance_companies WHERE id = ?");
    $compStmt->execute([$insuranceId]);
    $company = $compStmt->fetch(PDO::FETCH_ASSOC);
    if (!$company) error('Insurance company not found', 404);
    $companyName = $company['name'] ?: 'Insurance';
    $isPrivate = ins_is_private($company);

    // Idempotency: a retried submit returns the original settlement instead of
    // posting the journals twice. The UI sends a per-attempt key; API clients
    // that omit one get a deterministic key for the same period/amounts.
    $idempotencyKey = trim((string)($input['idempotency_key'] ?? ''));
    if ($idempotencyKey === '') {
        $idempotencyKey = hash('sha256', implode('|', [
            $insuranceId, $insuranceAccId, $bankAccountId, $month, $year,
            $entryDate, $writeoffAmount, $whtAmount, $netAmount, $reference
        ]));
    }
    $existingStmt = $pdo->prepare("SELECT s.id, s.total_settled, s.journal_entry_id, j.reference
                                   FROM insurance_settlements s
                                   LEFT JOIN journal_entries j ON j.id = s.journal_entry_id
                                   WHERE s.idempotency_key = ?");
    $existingStmt->execute([$idempotencyKey]);
    if ($existing = $existingStmt->fetch(PDO::FETCH_ASSOC)) {
        success([
            'settlement_id' => (int)$existing['id'],
            'journal_refs' => $existing['reference'] ? [$existing['reference']] : [],
            'total_settled' => (float)$existing['total_settled'],
            'duplicate' => true
        ], 'Settlement already posted (idempotent request).');
    }

    // What the insurer still owes for this period, invoice by invoice.
    $outstandingRows = ins_outstanding_invoices($pdo, $insuranceId, $month, $year, $isPrivate);
    $outstandingTotal = round(array_sum(array_column($outstandingRows, 'outstanding')), 2);
    if ($outstandingTotal <= 0.005) {
        error('No outstanding insurer balance for ' . $companyName . ' in ' . sprintf('%04d-%02d', $year, $month), 422);
    }
    if ($settlementTotal > $outstandingTotal + 1) {
        error('Settlement total ' . number_format($settlementTotal, 2) . ' exceeds the outstanding insurer balance ' . number_format($outstandingTotal, 2), 422);
    }
    if ($settlementTotal > $outstandingTotal && $settlementTotal <= $outstandingTotal + 1) {
        $netAmount = round($outstandingTotal - $writeoffAmount - $whtAmount, 2);
        $settlementTotal = round($writeoffAmount + $whtAmount + $netAmount, 2);
    }

    $balStmt = $pdo->prepare("SELECT COALESCE(SUM(jl.debit)-SUM(jl.credit), 0) FROM journal_entry_lines jl WHERE jl.account_id = ?");
    $balStmt->execute([$insuranceAccId]);
    $currentBalance = round((float)$balStmt->fetchColumn(), 2);
    if ($settlementTotal > $currentBalance + 1) {
        error('Settlement total ' . number_format($settlementTotal, 2) . ' exceeds the insurer receivable ledger balance ' . number_format($currentBalance, 2), 422);
    }

    $memo = $companyName . ($reference ? ' - ' . $reference : '');
    $pdo->beginTransaction();

    try {
        // Allocate the settlement across the oldest outstanding invoices first.
        // Each line carries its own write-off/WHT/net split, and the invoice keeps
        // its patient copay balance untouched.
        $remaining = $settlementTotal;
        $lines = [];
        foreach ($outstandingRows as $row) {
            if ($remaining <= 0.005) break;
            $alloc = round(min((float)$row['outstanding'], $remaining), 2);
            if ($alloc <= 0.005) continue;

            $lineWriteoff = $settlementTotal > 0 ? round($alloc * $writeoffAmount / $settlementTotal, 2) : 0.0;
            $lineWht      = $settlementTotal > 0 ? round($alloc * $whtAmount / $settlementTotal, 2) : 0.0;
            $lineNet      = round($alloc - $lineWriteoff - $lineWht, 2);
            // Absorb any 1-cent rounding drift in the bank line.
            $drift = round($alloc - ($lineWriteoff + $lineWht + $lineNet), 2);
            $lineNet = round($lineNet + $drift, 2);

            $lines[] = [
                'invoice_id' => (int)$row['id'],
                'insurer_share' => (float)$row['insurer_share'],
                'patient_share' => (float)$row['patient_share'],
                'writeoff' => $lineWriteoff,
                'wht' => $lineWht,
                'net' => $lineNet,
                'settled' => $alloc,
                'beri_part' => !empty($row['beri_part']),
            ];
            $remaining = round($remaining - $alloc, 2);
        }
        if ($remaining > 0.01 || !$lines) {
            throw new RuntimeException('Unable to allocate the settlement across outstanding invoices');
        }

        $insSettlement = $pdo->prepare("INSERT INTO insurance_settlements
            (insurance_id, insurance_account_id, bank_account_id, period_month, period_year,
             entry_date, reference, writeoff_amount, wht_amount, net_amount, total_settled,
             idempotency_key, status, created_by, approved_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'posted',?,?)");
        $userId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $insSettlement->execute([
            $insuranceId, $insuranceAccId, $bankAccountId, $month, $year,
            $entryDate, $reference ?: null, $writeoffAmount, $whtAmount, $netAmount,
            $settlementTotal, $idempotencyKey, $userId, $userId
        ]);
        $settlementId = (int)$pdo->lastInsertId();

        $insLine = $pdo->prepare("INSERT INTO insurance_settlement_lines
            (settlement_id, invoice_id, insurer_share, patient_share, writeoff_amount, wht_amount, net_amount, settled_amount)
            VALUES (?,?,?,?,?,?,?,?)");
        $updInvoice = $pdo->prepare("UPDATE invoices SET insurer_paid_amount = insurer_paid_amount + ? WHERE id = ?");
        $chkInvoice = $pdo->prepare("SELECT balance, insurer_paid_amount FROM invoices WHERE id = ?");
        $markPaid = $pdo->prepare("UPDATE invoices SET status = 'paid' WHERE id = ? AND balance <= 0.005");

        $updBeri = $pdo->prepare("UPDATE invoices SET beri_paid = beri_paid + ? WHERE id = ?");   // BERI's part is followed apart from the insurer's
        foreach ($lines as $line) {
            $insLine->execute([
                $settlementId, $line['invoice_id'], $line['insurer_share'], $line['patient_share'],
                $line['writeoff'], $line['wht'], $line['net'], $line['settled']
            ]);
            if ($line['beri_part']) { $updBeri->execute([$line['settled'], $line['invoice_id']]); continue; }
            $updInvoice->execute([$line['settled'], $line['invoice_id']]);
            $chkInvoice->execute([$line['invoice_id']]);
            $inv = $chkInvoice->fetch(PDO::FETCH_ASSOC);
            if ($inv && (float)$inv['insurer_paid_amount'] + 0.005 >= $line['insurer_share']) {
                $markPaid->execute([$line['invoice_id']]);
            }
        }

        $journalLines = [];
        if ($writeoffAmount > 0) $journalLines[] = ['account_id' => fin_acct($pdo, 'ins_writeoff'), 'debit' => $writeoffAmount, 'desc' => 'Insurance write-off loss - ' . $companyName];
        if ($whtAmount > 0)      $journalLines[] = ['account_id' => fin_acct($pdo, 'wht_receivable'), 'debit' => $whtAmount, 'desc' => 'Withholding tax 3% - ' . $companyName];
        if ($netAmount > 0)      $journalLines[] = ['account_id' => $bankAccountId, 'debit' => $netAmount, 'desc' => 'Insurance payment - ' . $companyName];
        $journalLines[] = ['account_id' => $insuranceAccId, 'credit' => $settlementTotal, 'desc' => 'Settled - ' . $companyName];

        $jeId = fin_post($pdo, [
            'date' => $entryDate,
            'type' => 'insurance_settlement',
            'ref_id' => $settlementId,
            'description' => 'Insurance settlement - ' . $memo,
            'lines' => $journalLines,
        ]);
        $pdo->prepare("UPDATE insurance_settlements SET journal_entry_id = ? WHERE id = ?")->execute([$jeId, $settlementId]);
        $journalRef = $pdo->prepare("SELECT reference FROM journal_entries WHERE id = ?");
        $journalRef->execute([$jeId]);
        $journalRefs = [$journalRef->fetchColumn()];

        $pdo->commit();
        log_activity($pdo, 'SETTLEMENT', 'finance', 'Insurance settlement from ' . $companyName . ': received ' . number_format($netAmount, 2) . ', write-off ' . number_format($writeoffAmount, 2) . ', WHT ' . number_format($whtAmount, 2) . ', invoices ' . count($lines), $insuranceId);

        success([
            'settlement_id' => $settlementId,
            'journal_refs' => $journalRefs,
            'writeoff' => $writeoffAmount,
            'wht' => $whtAmount,
            'net_payment' => $netAmount,
            'total_settled' => $settlementTotal,
            'outstanding_before' => $outstandingTotal,
            'outstanding_after' => round($outstandingTotal - $settlementTotal, 2),
            'invoice_count' => count($lines),
            'duplicate' => false
        ], 'Settlement posted successfully. Journals: ' . implode(', ', $journalRefs));

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error('Failed to post settlement: ' . $e->getMessage(), 422);
    }

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error('Database error: ' . $e->getMessage(), 500);
}
?>
