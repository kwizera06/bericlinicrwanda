<?php
if (!defined('MEDLINK_API') && PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
// handlers/physiotherapy/packages.php — packages ("abonnement") of physiotherapy.php; the rules are in includes/physio_packages.php
require_once __DIR__ . '/../../includes/database.php';
require_once __DIR__ . '/../../includes/physio_packages.php';
require_once __DIR__ . '/../../includes/activity_log.php';

function phy_out($d, int $s = 200, string $m = 'Success'): void { http_response_code($s); echo json_encode(['success' => $s < 400, 'message' => $m, 'data' => $d], JSON_INVALID_UTF8_SUBSTITUTE); exit(); }
if (!canUsePage($pdo, PHYSIO_PAGE)) phy_out(null, 403, 'You do not have access to Physiotherapy Packages. Ask an administrator to grant it in Roles & Access.');

$uid = (int)($_SESSION['user_id'] ?? 0);
$action = $_GET['action'] ?? '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($action === 'visits') {   // open self-pay visits, by patient name / number / phone / visit no., or one visit
            $one = (int)($_GET['visit_id'] ?? 0); $like = '%' . trim((string)($_GET['q'] ?? '')) . '%';
            $q = $pdo->prepare("SELECT v.id, v.visit_no, v.visit_date, CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_no, p.phone, " . physio_self_pay_sql() . " AS self_pay
                FROM visits v JOIN patients p ON p.id = v.patient_id
                WHERE v.closed_at IS NULL AND v.status <> 'cancelled' AND " . ($one ? 'v.id = ?' : physio_self_pay_sql() . " AND CONCAT_WS(' ', p.first_name, p.last_name, p.first_name, p.patient_no, p.phone, v.visit_no) LIKE ?") . "
                ORDER BY v.id DESC LIMIT 20");
            $q->execute([$one ?: $like]);
            phy_out($q->fetchAll(PDO::FETCH_ASSOC));
        }
        if ($action === 'services') {   // price of one session for this patient
            $vq = $pdo->prepare("SELECT patient_id FROM visits WHERE id = ?"); $vid = (int)($_GET['visit_id'] ?? 0); $vq->execute([$vid]);
            $pid = (int)$vq->fetchColumn();
            if (!$pid) phy_out(null, 404, 'Visit not found');
            $tariff = visitTariff($pdo, $vid, $pid); $out = [];
            foreach ($pdo->query("SELECT id, procedure_name FROM service_catalog WHERE speciality LIKE 'Physio%' AND is_active = 1 ORDER BY procedure_name")->fetchAll(PDO::FETCH_ASSOC) as $s)
                if (($price = servicePrice($pdo, (int)$s['id'], null, $tariff)) > 0) $out[] = ['id' => (int)$s['id'], 'name' => $s['procedure_name'], 'price' => $price];
            phy_out($out);
        }
        if ($action === 'sessions') {
            $q = $pdo->prepare("SELECT s.id, s.session_date, s.notes, s.done_by, CONCAT(u.first_name, ' ', u.last_name) AS by_name FROM physio_package_sessions s LEFT JOIN users u ON u.id = s.done_by WHERE s.package_id = ? ORDER BY s.session_date, s.id");
            $q->execute([(int)($_GET['id'] ?? 0)]);
            phy_out($q->fetchAll(PDO::FETCH_ASSOC));
        }
        $like = '%' . trim((string)($_GET['q'] ?? '')) . '%';   // list
        phy_out(physio_rows($pdo, "CONCAT_WS(' ', p.first_name, p.last_name, p.first_name, p.patient_no, p.phone, k.service_name) LIKE ?", [$like]));
    }

    $in = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($in['id'] ?? 0);
    if (in_array($action, ['add_session', 'remove_session'], true) && !physio_is_clinical($pdo)) phy_out(null, 403, 'Sessions are recorded by the physiotherapist or a nurse.');
    $who = fn($k) => "{$k['patient_name']} ({$k['patient_no']}), {$k['service_name']}";
    if ($action === 'create') {
        $k = physio_create($pdo, $in, $uid);
        log_activity($pdo, 'CREATE', 'physiotherapy', "Package of {$k['sessions']} sessions for " . $who($k) . ': ' . number_format((float)$k['total']) . " RWF, invoice {$k['invoice_no']}", (int)$k['id'], $k['invoice_no']);
        phy_out($k, 200, "{$k['sessions']} sessions × " . number_format((float)$k['unit_price']) . ' = ' . number_format((float)$k['total']) . " RWF sent to Billing (invoice {$k['invoice_no']}).");
    }
    if ($action === 'add_session') {
        $k = physio_add_session($pdo, $id, (string)($in['session_date'] ?? ''), (string)($in['notes'] ?? ''), $uid);
        log_activity($pdo, 'CREATE', 'physiotherapy', "Session {$k['used']} of {$k['sessions']}: " . $who($k), $id, $k['invoice_no']);
        phy_out($k, 200, "Session {$k['used']} of {$k['sessions']} recorded. {$k['left']} left.");
    }
    if ($action === 'remove_session') {
        $k = physio_remove_session($pdo, (int)($in['session_id'] ?? 0), $uid);
        log_activity($pdo, 'DELETE', 'physiotherapy', 'Session removed: ' . $who($k), (int)$k['id'], $k['invoice_no']);
        phy_out($k, 200, "Session removed. {$k['left']} left.");
    }
    if ($action === 'stop') {
        $k = physio_stop($pdo, $id, (string)($in['reason'] ?? ''), $uid);
        log_activity($pdo, 'UPDATE', 'physiotherapy', "Package stopped after {$k['used']} session(s): " . $who($k) . '. Reason: ' . $k['stop_reason'], $id, $k['invoice_no']);
        phy_out($k, 200, 'Package stopped.' . ($k['refund'] > 0 ? ' To give back to the patient: ' . number_format($k['refund']) . " RWF. The cashier does it in Invoicing, on invoice {$k['invoice_no']} (button \"Record refund\")." : ''));
    }
    phy_out(null, 404, 'Unknown action');
} catch (PDOException $e) { error_log('physio packages: ' . $e->getMessage()); phy_out(null, 500, 'Could not save. Please try again.');
} catch (RuntimeException $e) { phy_out(null, 409, $e->getMessage());
} catch (Throwable $e) { error_log('physio packages: ' . $e->getMessage()); phy_out(null, 500, 'Something went wrong. Please try again.'); }
