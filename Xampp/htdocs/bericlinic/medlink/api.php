<?php
// api.php
@ini_set('pcre.jit', 0);
ini_set('display_errors', 0);
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

require_once __DIR__ . "/includes/session.php"; app_session_start();
header('Content-Type: application/json');

// Database connection
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/finance_schema.php'; // fin_private_ar_acct()

// Audit trail: every successful write gets a generic activity_log row unless the handler logged one itself.
// Only the user, verb, endpoint and ids are stored (never request bodies: passwords, patient data).
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    require_once __DIR__ . '/includes/activity_log.php';
    function al_generic_log(PDO $pdo, string $body): void {
        global $endpoint, $method;
        if (!empty($GLOBALS['__al_logged']) || empty($_SESSION['user_id'])) return;
        if ($endpoint === '' || strpos($endpoint, 'auth/') === 0 || in_array($endpoint, ['notifications', 'activity-log'], true)) return;
        if (http_response_code() === 403) {
            $msg403 = (json_decode($body, true)['message'] ?? 'Forbidden');
            log_activity($pdo, 'DENIED', explode('/', $endpoint)[0], substr("Blocked $method $endpoint" . (isset($_GET['action']) ? ' action=' . $_GET['action'] : '') . ' - ' . $msg403, 0, 500));
            return;
        }
        if (http_response_code() >= 400) return;
        $res = json_decode($body, true);
        if (!is_array($res) || empty($res['success'])) return;
        $in = json_decode((string)file_get_contents('php://input'), true);
        $act = (string)($_GET['action'] ?? (is_array($in) ? ($in['action'] ?? '') : ''));
        if (preg_match('/^(get|list|search|find|view|fetch|check|load|preview|lookup|calc|export|count)/i', $act)) return;
        $verb = $method === 'DELETE' || preg_match('/delete|remove|void|cancel/i', $act) ? 'DELETE'
              : ($method === 'PUT' || preg_match('/update|edit|change|set_|assign|approve|reject|revoke/i', $act) ? 'UPDATE' : 'CREATE');
        $ids = [];
        foreach (array_merge($_GET, is_array($in) ? $in : []) as $k => $v) {
            if (($k === 'id' || substr((string)$k, -3) === '_id') && is_scalar($v) && $v !== '' && count($ids) < 6) $ids[$k] = $v;
        }
        if (isset($res['data']['id']) && is_scalar($res['data']['id'])) $ids['new_id'] = $res['data']['id'];
        $first = explode('/', $endpoint)[0];
        $module = in_array($first, ['deletion-requests', 'edit-requests'], true) ? 'deletions' : $first;
        $desc = "$method $endpoint" . ($act !== '' ? " action=$act" : '')
              . ($ids ? ' (' . implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($ids), $ids)) . ')' : '');
        $rid = isset($ids['id']) ? (int)$ids['id'] : (isset($ids['new_id']) ? (int)$ids['new_id'] : null);
        log_activity($pdo, $verb, $module, substr($desc, 0, 500), $rid);
    }
    ob_start(); // keep the response so the shutdown hook can inspect it before it is flushed
    register_shutdown_function(function () use ($pdo) {
        $alBody = ob_get_level() ? (string)ob_get_contents() : '';
        if ($pdo->inTransaction()) return; // request died mid-transaction
        try { al_generic_log($pdo, $alBody); } catch (Throwable $e) { /* logging never breaks a request */ }
    });
}

$method = $_SERVER['REQUEST_METHOD'];
$endpoint = isset($_GET['endpoint']) ? $_GET['endpoint'] : '';

// Every endpoint except login/session checks requires a logged-in user
$publicEndpoints = ['auth/login', 'auth/logout', 'auth/register', 'auth/check', 'auth/check-block-status'];
if (!in_array($endpoint, $publicEndpoints, true) && empty($_SESSION['user_id'])) {
    header_remove('Set-Cookie');   // a late request of an earlier user's page must not replace the cookie of the person who just signed in
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated. Please log in again.']);
    exit();
}

// The page says who opened it (assets/js/user-guard.js). If somebody else has signed in on this browser since then, nothing is done:
// it would be recorded under the wrong person.
$pageUser = (string)($_SERVER['HTTP_X_PAGE_USER'] ?? '');
if ($pageUser !== '' && !empty($_SESSION['user_id']) && !in_array($endpoint, ['auth/login', 'auth/logout'], true)) {
    if ((int)$pageUser !== (int)$_SESSION['user_id']) {
        $nowName = trim(($_SESSION['user_data']['first_name'] ?? '') . ' ' . ($_SESSION['user_data']['last_name'] ?? ''));
        http_response_code(409);
        echo json_encode(['success' => false, 'code' => 'user_changed', 'now' => $nowName, 'message' => "$nowName is now signed in on this browser. Reload the page. Nothing was saved."]);
        exit();
    }
    if ($endpoint === 'auth/same-user') { echo json_encode(['success' => true]); exit(); }
}

// 30 minutes without use = signed out, also for requests of a page left open. Only auth/ping (sent while the user is
// really using the page) renews the time: the pages' own refreshes would otherwise keep every session alive.
if (!empty($_SESSION['user_id']) && !in_array($endpoint, ['auth/login', 'auth/logout'], true)) {
    if (app_session_expired()) {
        app_session_reset();
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Signed out after 30 minutes without use. Please log in again.', 'redirect' => 'login.php?timeout=1']);
        exit();
    }
    if ($endpoint === 'auth/ping' && $method === 'POST') {
        $_SESSION['last_activity'] = time();
        echo json_encode(['success' => true]);
        exit();
    }
}

// Visits whose consultation was completed 48 h ago and nobody closed: closed now (at most every 5 minutes; skips hospitalised,
// observation and unpaid visits)
require_once __DIR__ . '/includes/visit_autoclose.php';
if (!empty($_SESSION['user_id'])) va_run($pdo);

// Doctors cannot read or change visits assigned to another doctor
require_once __DIR__ . '/includes/auth.php';
$jsonBody = json_decode(file_get_contents('php://input'), true);

// Reception never sees lab results; a doctor opening them closes reception's follow-up
require_once __DIR__ . '/includes/lab_followup.php';
lf_api_guard($pdo, $endpoint, (string)($_GET['action'] ?? (is_array($jsonBody) ? ($jsonBody['action'] ?? '') : '')));
// Store balances are only for stock officers and roles given an inventory page; the unused v2 copy of the inventory
// handler (it skips every permission check) is for stock officers only.
if (strpos($endpoint, 'inventory/inventory-management') === 0) {
    $stockAct = (string)($_GET['action'] ?? '');
    $stockDenied = $endpoint === 'inventory/inventory-management-v2' ? !isStockOfficer()
        : ($method === 'GET' && in_array($stockAct, apiStockReadActions(), true) && !canSeeStoreStock($pdo));
    if ($stockDenied) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Store stock is only visible to the storekeeper.']);
        exit();
    }
}
// Laboratory, pharmacy and reception staff do not read clinical notes (consultation, nursing, emergency, forms)
if ($method === 'GET') {
    require_once __DIR__ . '/includes/clinical_guard.php';
    cg_read_guard($pdo, $endpoint, (string)($_GET['action'] ?? ''));
}
$reqVisitId = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? (is_array($jsonBody) ? ($jsonBody['visit_id'] ?? 0) : 0));
if (!$reqVisitId && $endpoint === 'patients/visits') $reqVisitId = (int)($_GET['id'] ?? 0);
// A doctor whose patient was given to another doctor writes nothing on that patient, whichever record the request names
require_once __DIR__ . '/includes/doctor_switch.php';
if ($method !== 'GET' && !empty($_SESSION['user_id']) && !in_array($endpoint, ['auth/login', 'auth/logout', 'notifications'], true)
    && ($nowWith = dsw_write_refused($pdo, (int)$_SESSION['user_id'], $endpoint, (is_array($jsonBody) ? $jsonBody : []) + $_POST, $_GET)) !== null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => "This patient is now with $nowWith. You can no longer make changes."]);
    exit();
}
if ($reqVisitId && !canAccessVisit($pdo, $reqVisitId)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This patient is assigned to another doctor.']);
    exit();
}

// A doctor opens only the visits of their own department (imaging is done for every department)
require_once __DIR__ . '/includes/dept_scope.php';
$dsAction = (string)($_GET['action'] ?? (is_array($jsonBody) ? ($jsonBody['action'] ?? '') : ($_POST['action'] ?? '')));
if ($reqVisitId && !preg_match('/^(upload_)?imaging/', $dsAction) && !ds_can_open($pdo, $reqVisitId, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This patient belongs to another department.']);
    exit();
}

if ($method !== 'GET') {
    // CSRF: browsers send Origin (or at least Referer) on POST/PUT/DELETE — refuse writes started by another site
    $from = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    $fromHost = $from !== '' ? strtolower((string)parse_url($from, PHP_URL_HOST)) : '';
    $ownHost = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
    if ($from !== '' && $fromHost !== $ownHost) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Request refused: it did not come from this application.']);
        exit();
    }

    // Finance and stock writes need the matching page in Roles & Access
    $reqAction = (string)($_GET['action'] ?? (is_array($jsonBody) ? ($jsonBody['action'] ?? '') : ''));
    $writePages = apiWritePages($endpoint, $reqAction);
    if ($writePages && !canUsePage($pdo, ...$writePages)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You do not have permission for this action. Ask an administrator to grant it in Roles & Access.']);
        exit();
    }

    // Per-person add/edit/delete limits on the current page (Settings → Roles → Individual Role Management)
    require_once __DIR__ . '/includes/page_perms.php';
    pp_enforce($pdo, $endpoint, $method);
}

// A GET only reads the session. Release its lock now: PHP file sessions are exclusive, so a slow list
// would otherwise freeze every other request (and the 15 s polls) of the same user until it finished.
if ($method === 'GET' && strpos($endpoint, 'auth/') !== 0 && session_status() === PHP_SESSION_ACTIVE) {
    define('SESSION_RELEASED', true);   // includes/auth.php must not reopen it
    session_write_close();
}

$routeMap = [
    'POST' => [
        'auth/login'    => 'auth/login.php',
        'auth/register' => 'auth/register.php',
        'auth/logout'   => 'auth/logout.php',
        // Insurance
        'insurance/companies'      => 'insurance/companies.php',
        'insurance/prices'         => 'insurance/prices.php',
        'insurance/files'          => 'insurance/files.php',
        'insurance/coverage-types' => 'insurance/coverage-types.php',
        'insurance/packages'       => 'insurance/packages.php',
        'insurance/settlement'     => 'insurance/settlement.php',
        // Patients
        'patients/patients'        => 'patients/patients.php',
        'patients/visits'          => 'patients/visits.php',
        'procedures/procedures'      => 'procedures/procedures.php',
        'physiotherapy/packages'     => 'physiotherapy/packages.php',
        'patients/billing'         => 'patients/billing.php',
        // Finance
        'finance/chart-of-accounts' => 'finance/chart-of-accounts.php',
        'finance/invoices'          => 'finance/invoices.php',
        // HR
        'hr/employees'             => 'hr/employees.php',
        'hr/payroll'               => 'hr/payroll.php',
        'hr/documents'             => 'hr/documents.php',
        'hr/departments'           => 'hr/departments.php',
        'hr/attendance'            => 'hr/attendance.php',
        'hr/permissions'           => 'hr/permissions.php',
        'hr/leave'                 => 'hr/leave.php',
        'hr/my-requests'           => 'hr/my-requests.php',
        'hr/performance'           => 'hr/performance.php',
        'hr/licenses'              => 'hr/licenses.php',
        'hr/contracts'             => 'hr/contracts.php',
        'hr/shifts'                => 'hr/shifts.php',
        'hr/hr-enhanced'           => 'hr/hr_enhanced.php',
        // Settings
        'settings/users'           => 'settings/users.php',
        'settings/roles'           => 'settings/roles.php',
        'settings/menus'           => 'settings/menus.php',
        'settings/vital-signs'     => 'settings/vital-signs.php',
        'settings/hospital'        => 'settings/hospital.php',
        'service-catalog'          => 'settings/service-catalog.php',
        // Departments
        'departments/department-forms' => 'departments/department-forms.php',
        'documents/medical-documents' => 'documents/medical-documents.php',
        'departments/portal' => 'departments/portal.php',
        // Consultation
        'consultation/consult'       => 'consultation/consult.php',
        'consultation/queue'         => 'consultation/queue.php',
        'consultation/fp-visit' => 'consultation/fp-visit.php',
        'consultation/diagnoses'     => 'consultation/diagnoses.php',
        'appointments'                => 'appointments/appointments.php',
        // Ward Management
        'ward/ward-management'       => 'ward/ward-management.php',
        'workflow/workflow'          => 'workflow/workflow.php',
        'inventory/inventory-management' => 'inventory/inventory-management.php',
        'reports/general' => 'reports/general.php',
        'reports/hmis'    => 'reports/hmis.php',
        'reports/hmis-dx-map' => 'reports/hmis-dx-map.php',
        'reports/fp-items' => 'reports/fp-items.php',
        'requisitions' => 'requisitions/requisitions.php',
        // Pharmacy
        'pharmacy/items'              => 'pharmacy/pharmacy.php',
        'pharmacy/stock-request'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-receive'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-movements'    => 'pharmacy/pharmacy.php',
        'pharmacy/prescriptions'      => 'pharmacy/pharmacy.php',
        'pharmacy/pos'                => 'pharmacy/pharmacy.php',
        'pharmacy/dashboard'          => 'pharmacy/pharmacy.php',
        // Notifications
        'notifications'               => 'notifications/notifications.php',
        // System activity log
        'activity-log'                => 'activity-log.php',
        // Deletion Requests
        'deletion-requests'           => 'deletion-requests.php',
        // Edit Requests
        'edit-requests'               => 'edit-requests.php',
        // Documents
        'documents'                   => 'documents.php',
        // Expense Management
        'expenses/management'         => 'expenses/expense-management.php',
        // Requests & Requisitions / Procurement and Supplier
        'requests/management'         => 'requests/request-management.php',
        'procurement/procurement-ops' => 'procurement/procurement-ops.php',
        'procurement/procurement-ext' => 'procurement/procurement-ext.php',
    ],
    'GET' => [
        'auth/check'              => 'auth/checkAuth.php',
        'auth/profile'            => 'auth/getUserProfile.php',
        'auth/check-block-status' => 'auth/check-block-status.php',
        'settings/users/user-permissions' => 'settings/user-permissions.php',
        // Location data (cascading)
        'patients/locations'       => 'patients/locations.php',
        // Insurance
        'insurance/companies'      => 'insurance/companies.php',
        'insurance/prices'         => 'insurance/prices.php',
        'insurance/files'          => 'insurance/files.php',
        'insurance/coverage-types' => 'insurance/coverage-types.php',
        'insurance/packages'       => 'insurance/packages.php',
        'insurance/settlement'     => 'insurance/settlement.php',
        // Patients
        'patients/patients'        => 'patients/patients.php',
        'patients/visits'          => 'patients/visits.php',
        'procedures/procedures'      => 'procedures/procedures.php',
        'physiotherapy/packages'     => 'physiotherapy/packages.php',
        'patients/billing'         => 'patients/billing.php',
        // Finance
        'finance/chart-of-accounts' => 'finance/chart-of-accounts.php',
        'finance/invoices'          => 'finance/invoices.php',
        // HR
        'hr/employees'             => 'hr/employees.php',
        'hr/payroll'               => 'hr/payroll.php',
        'hr/documents'             => 'hr/documents.php',
        'hr/departments'           => 'hr/departments.php',
        'hr/attendance'            => 'hr/attendance.php',
        'hr/permissions'           => 'hr/permissions.php',
        'hr/leave'                 => 'hr/leave.php',
        'hr/my-requests'           => 'hr/my-requests.php',
        'hr/performance'           => 'hr/performance.php',
        'hr/licenses'              => 'hr/licenses.php',
        'hr/contracts'             => 'hr/contracts.php',
        'hr/shifts'                => 'hr/shifts.php',
        'hr/hr-enhanced'           => 'hr/hr_enhanced.php',
        // Settings  
        'settings/users'           => 'settings/users.php',
        'settings/roles'           => 'settings/roles.php',
        'settings/menus'           => 'settings/menus.php',
        'settings/vital-signs'     => 'settings/vital-signs.php',
        'settings/hospital'        => 'settings/hospital.php',
        'service-catalog'          => 'settings/service-catalog.php',
        // Departments
        'departments/department-forms' => 'departments/department-forms.php',
        'documents/medical-documents' => 'documents/medical-documents.php',
        'departments/portal' => 'departments/portal.php',
        'global-search'      => 'global-search.php',
        // Consultation
        'consultation/consult'       => 'consultation/consult.php',
        'consultation/queue'         => 'consultation/queue.php',
        'consultation/fp-visit' => 'consultation/fp-visit.php',
        'consultation/diagnoses'     => 'consultation/diagnoses.php',
        'appointments'                => 'appointments/appointments.php',
        // Ward Management
        'ward/ward-management'       => 'ward/ward-management.php',
        'workflow/workflow'          => 'workflow/workflow.php',
        'inventory/inventory-management' => 'inventory/inventory-management.php',
        'reports/general' => 'reports/general.php',
           'reports/hmis'    => 'reports/hmis.php',
        'reports/hmis-dx-map' => 'reports/hmis-dx-map.php',
        'reports/fp-items' => 'reports/fp-items.php',
        'requisitions' => 'requisitions/requisitions.php',
        // Pharmacy
        'pharmacy/items'              => 'pharmacy/pharmacy.php',
        'pharmacy/stock-request'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-receive'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-movements'    => 'pharmacy/pharmacy.php',
        'pharmacy/prescriptions'      => 'pharmacy/pharmacy.php',
        'pharmacy/pos'                => 'pharmacy/pharmacy.php',
        'pharmacy/dashboard'          => 'pharmacy/pharmacy.php',
        // Notifications
        'notifications'               => 'notifications/notifications.php',
        // System activity log
        'activity-log'                => 'activity-log.php',
        // Deletion Requests
        'deletion-requests'           => 'deletion-requests.php',
        // Edit Requests
        'edit-requests'               => 'edit-requests.php',
        // Documents
        'documents'                   => 'documents.php',
        // Expense Management
        'expenses/management'         => 'expenses/expense-management.php',
        // Requests & Requisitions / Procurement and Supplier
        'requests/management'         => 'requests/request-management.php',
        'procurement/procurement-ops' => 'procurement/procurement-ops.php',
        'procurement/procurement-ext' => 'procurement/procurement-ext.php',
    ],
    'PUT' => [
        // Deletion Requests
        'deletion-requests'        => 'deletion-requests.php',
        // Documents
        'documents'                => 'documents.php',
        // Insurance
        'insurance/companies'      => 'insurance/companies.php',
        'insurance/coverage-types' => 'insurance/coverage-types.php',
        'insurance/packages'       => 'insurance/packages.php',
        'insurance/settlement'     => 'insurance/settlement.php',
        // Patients
        'patients/patients'        => 'patients/patients.php',
        'patients/visits'          => 'patients/visits.php',
        'procedures/procedures'      => 'procedures/procedures.php',
        'patients/billing'         => 'patients/billing.php',
        // Finance
        'finance/chart-of-accounts' => 'finance/chart-of-accounts.php',
        // HR
        'hr/employees'             => 'hr/employees.php',
        'hr/departments'           => 'hr/departments.php',
        'hr/payroll'               => 'hr/payroll.php',
        'hr/attendance'            => 'hr/attendance.php',
        'hr/permissions'           => 'hr/permissions.php',
        'hr/leave'                 => 'hr/leave.php',
        'hr/my-requests'           => 'hr/my-requests.php',
        'hr/performance'           => 'hr/performance.php',
        'hr/licenses'              => 'hr/licenses.php',
        'hr/contracts'             => 'hr/contracts.php',
        'hr/shifts'                => 'hr/shifts.php',
        'hr/hr-enhanced'           => 'hr/hr_enhanced.php',
        // Settings
        'settings/users'           => 'settings/users.php',
        'settings/roles'           => 'settings/roles.php',
        'settings/menus'           => 'settings/menus.php',
        'settings/vital-signs'     => 'settings/vital-signs.php',
        'settings/hospital'        => 'settings/hospital.php',
        'service-catalog'          => 'settings/service-catalog.php',
        // Departments
        'departments/department-forms' => 'departments/department-forms.php',
        'documents/medical-documents' => 'documents/medical-documents.php',
        // Consultation
        'consultation/consult'       => 'consultation/consult.php',
        'consultation/queue'         => 'consultation/queue.php',
        'consultation/diagnoses'     => 'consultation/diagnoses.php',
        'appointments'                => 'appointments/appointments.php',
        // Ward Management
        'ward/ward-management'       => 'ward/ward-management.php',
        'inventory/inventory-management' => 'inventory/inventory-management.php',
        'reports/general' => 'reports/general.php',
        'reports/hmis'    => 'reports/hmis.php',
        'reports/hmis-dx-map' => 'reports/hmis-dx-map.php',
        'requisitions' => 'requisitions/requisitions.php',
        // Pharmacy
        'pharmacy/items'              => 'pharmacy/pharmacy.php',
        'pharmacy/stock-request'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-receive'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-movements'    => 'pharmacy/pharmacy.php',
        'pharmacy/prescriptions'      => 'pharmacy/pharmacy.php',
        'pharmacy/pos'                => 'pharmacy/pharmacy.php',
        'pharmacy/dashboard'          => 'pharmacy/pharmacy.php',
    ],
    'DELETE' => [
        'consultation/consult'     => 'consultation/consult.php', // emergency: delete an unbilled record
        // Deletion Requests
        'deletion-requests'        => 'deletion-requests.php',
        // Documents
        'documents'                => 'documents.php',
        // Insurance
        'insurance/companies'      => 'insurance/companies.php',
        'insurance/coverage-types' => 'insurance/coverage-types.php',
        'insurance/packages'       => 'insurance/packages.php',
        'insurance/settlement'     => 'insurance/settlement.php',
        // Patients
        'patients/patients'        => 'patients/patients.php',
        'patients/visits'          => 'patients/visits.php',
        'procedures/procedures'      => 'procedures/procedures.php',
        'patients/billing'         => 'patients/billing.php',
        // Finance
        'finance/chart-of-accounts' => 'finance/chart-of-accounts.php',
        // HR
        'hr/employees'             => 'hr/employees.php',
        'hr/departments'           => 'hr/departments.php',
        'hr/payroll'               => 'hr/payroll.php',
        'hr/documents'             => 'hr/documents.php',
        'hr/attendance'            => 'hr/attendance.php',
        'hr/permissions'           => 'hr/permissions.php',
        'hr/leave'                 => 'hr/leave.php',
        'hr/performance'           => 'hr/performance.php',
        'hr/licenses'              => 'hr/licenses.php',
        'hr/contracts'             => 'hr/contracts.php',
        'hr/shifts'                => 'hr/shifts.php',
        'hr/hr-enhanced'           => 'hr/hr_enhanced.php',
        // Settings
        'settings/users'           => 'settings/users.php',
        'settings/roles'           => 'settings/roles.php',
        'settings/menus'           => 'settings/menus.php',
        'settings/vital-signs'     => 'settings/vital-signs.php',
        'settings/hospital'        => 'settings/hospital.php',
        'service-catalog'          => 'settings/service-catalog.php',
        // Departments
        'departments/department-forms' => 'departments/department-forms.php',
        'documents/medical-documents' => 'documents/medical-documents.php',
        // Ward Management
        'ward/ward-management'       => 'ward/ward-management.php',
        'inventory/inventory-management' => 'inventory/inventory-management.php',
        'reports/general' => 'reports/general.php',
        'reports/hmis'    => 'reports/hmis.php',
        'reports/hmis-dx-map' => 'reports/hmis-dx-map.php',
        'requisitions' => 'requisitions/requisitions.php',
        // Pharmacy
        'pharmacy/items'              => 'pharmacy/pharmacy.php',
        'pharmacy/stock-request'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-receive'      => 'pharmacy/pharmacy.php',
        'pharmacy/stock-movements'    => 'pharmacy/pharmacy.php',
        'pharmacy/prescriptions'      => 'pharmacy/pharmacy.php',
        'pharmacy/pos'                => 'pharmacy/pharmacy.php',
        'pharmacy/dashboard'          => 'pharmacy/pharmacy.php',
    ]
];

// Assets Management (transfers, assignments, maintenance, disposals)
foreach (['GET', 'POST'] as $m) $routeMap[$m]['assets/asset-management'] = 'assets/asset-management.php';
// Inventory v2 (items/stock/movements API used by the newer workspace screens)
foreach (['GET', 'POST', 'PUT', 'DELETE'] as $m) $routeMap[$m]['inventory/inventory-management-v2'] = 'inventory/inventory-management-v2.php';
// Ported from Michel: approvals inbox, dedicated lab API, staff shift sessions
foreach (['GET', 'POST'] as $m) $routeMap[$m]['approvals/approvals'] = 'approvals/approvals.php';
foreach (['GET', 'POST', 'PUT', 'DELETE'] as $m) $routeMap[$m]['lab/lab'] = 'lab/lab.php';
foreach (['GET', 'POST'] as $m) $routeMap[$m]['patients/attachments'] = 'patients/attachments.php';
$routeMap['GET']['patients/patient-file'] = 'patients/patient-file.php';
$routeMap['GET']['settings/user-sessions'] = 'settings/user-sessions.php';
$routeMap['PATCH']['patients/patients'] = 'patients/patients.php';   // medical-profile save from the consultation page
foreach (['GET', 'POST', 'PUT', 'DELETE'] as $m) $routeMap[$m]['finance/finance-ops'] = 'finance/finance-ops.php';
$routeMap['GET']['consultation/hosp-invoicing'] = 'consultation/hosp-invoicing.php';
// Procurement and Purchasing forms, Digital Archive (ported from MedLink)
foreach (['GET', 'POST'] as $m) $routeMap[$m]['procurement/procurement'] = 'procurement/procurement.php';
foreach (['GET', 'POST'] as $m) $routeMap[$m]['documents/archive'] = 'documents/archive.php';
// Departments: Surgery & Anaesthesia, Obstetrics & Gynecology (ported from MedLink)
foreach (['GET', 'POST', 'PUT', 'DELETE'] as $m) $routeMap[$m]['surgery/registry'] = 'surgery/registry.php';
foreach (['GET', 'POST'] as $m) $routeMap[$m]['surgery/flow'] = 'surgery/flow.php';
$routeMap['GET']['obgyn/obgyn'] = 'obgyn/obgyn.php';   // Obstetrics & Gynecology worklist + form pre-fill
foreach (['GET', 'POST'] as $m) { $routeMap[$m]['finance/finance-close'] = 'finance/finance-close.php'; $routeMap[$m]['finance/receivables'] = 'finance/receivables.php'; $routeMap[$m]['hr/my-attendance'] = 'hr/attendance.php'; }

// Edit & Delete Records (includes/record_manage.php)
foreach (['GET', 'POST'] as $m) $routeMap[$m]['records/manage'] = 'records/manage.php';
foreach (['GET', 'POST'] as $m) $routeMap[$m]['patients/doctor-switch'] = 'patients/doctor-switch.php';   // administrators only

// Check if endpoint exists
if (isset($routeMap[$method]) && isset($routeMap[$method][$endpoint])) {
    $handlerFile = __DIR__ . '/handlers/' . $routeMap[$method][$endpoint];
    
    if (file_exists($handlerFile)) {
        // Handlers ported from the reference installation start with this guard.
        if (!defined('MEDLINK_API')) define('MEDLINK_API', true);
        require_once $handlerFile;
        exit();
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Handler not found: ' . $handlerFile
        ]);
        exit();
    }
}

// If endpoint not found
http_response_code(404);
echo json_encode([
    'success' => false,
    'message' => 'Endpoint not found',
    'method' => $method,
    'endpoint' => $endpoint
]);
exit();
?>
