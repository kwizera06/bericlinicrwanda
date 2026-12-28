<?php
// digital-archive.php — Digital Archive: Documents / Correspondence / Reports (?sub=). Engine: assets/js/digital-archive.js, style: assets/css/digital-archive.css, API: handlers/documents/archive.php
// open only to people given this page in Roles & Access
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/page_guard.php';
pg_enforce_page($pdo);
require_once __DIR__ . '/includes/header.php';
// sub => [title, blurb, engine (documents|correspondence|reports), tab preset, filter preset]
$subs = [
    'internal' => ['Internal Documents', 'Documents created and kept inside the organization.', 'documents', 'internal', ''],
    'outgoing' => ['Internal Outgoing Documents', 'Documents leaving the organization.', 'documents', 'outgoing', ''],
    'external' => ['External Incoming Documents', 'Documents received from outside organizations.', 'documents', 'external', ''],
    'processing' => ['Documents for Processing', 'Documents waiting for someone to act.', 'documents', 'all', 'pending'],
    'assign' => ['Assign Documents', 'Hand pending documents to an officer or department.', 'documents', 'all', 'pending'],
    'progress' => ['Progress Tracking & Approval', 'Follow each document through its steps to approval.', 'documents', 'all', 'tasks'],
    'reports' => ['Consolidated Document Reports', 'Registers, summaries, overdue items, retention and access history. Filter, print or export to CSV.', 'reports', 'all', ''],
    // old links keep working
    'documents' => ['Documents', 'Register once, retrieve anytime. Every document keeps a permanent ID, its full history and its confidentiality level.', 'documents', 'all', ''],
    'correspondence' => ['Correspondence', 'Letters received and sent, grouped into cases so the whole conversation with an organization stays together.', 'correspondence', 'all', ''],
];
$sub = isset($subs[$_GET['sub'] ?? '']) ? $_GET['sub'] : 'internal';
[$title, $blurb, $engine, $tab, $flt] = $subs[$sub];
?>
<link rel="stylesheet" href="assets/css/digital-archive.css?v=<?= @filemtime(__DIR__ . '/assets/css/digital-archive.css') ?>">
<div class="da">
  <div class="da-head">
    <div></div>
    <div id="da-actions" class="da-actions"></div>
  </div>
  <div id="da-cards" class="da-cards"></div>
  <div id="da-root"></div>
  <div id="da-modal-host"></div>
  <div id="da-dialog-host"></div>
  <div id="da-toasts" class="da-toasts" aria-live="polite"></div>
</div>
<script>
const DA_PAGE = <?= json_encode($sub) ?>, DA_SUB = <?= json_encode($engine) ?>, DA_TAB = <?= json_encode($tab) ?>, DA_FLT = <?= json_encode($flt) ?>;
const DA_API = window.location.origin + '<?= rtrim(dirname($_SERVER["SCRIPT_NAME"]), "/") ?>/api.php?endpoint=documents/archive';
</script>
<script src="assets/js/digital-archive.js?v=<?= @filemtime(__DIR__ . '/assets/js/digital-archive.js') ?>"></script>
<script>daBoot();</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
