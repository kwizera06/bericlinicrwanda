<?php
// procurement.php — Procurement and Purchasing: one page, the sidebar item (?sub=) picks the form.
// Engine: assets/js/procurement.js, form definitions: assets/js/procurement-forms.js, API: handlers/procurement/procurement.php
// links and bookmarks to the old procurement tabs open the form that replaced them
$oldSubs = [
    'suppliers' => 'supplier-identification', 'supplier-docs' => 'supplier-identification', 'performance' => 'supplier-identification', 'proformas' => 'proforma',
    'approved-requests' => 'rfq', 'sourcing' => 'rfq', 'evaluation' => 'eval-three', 'awards' => 'notice-provisional', 'contracts' => 'contract', 'purchase-orders' => 'purchase-order',
    'expected-deliveries' => 'purchase-order', 'goods-received' => 'grn', 'discrepancies' => 'delivery-evaluation', 'supplier-invoices' => 'invoice', 'invoice-exceptions' => 'invoice', 'payment-status' => 'payment',
];
if (isset($oldSubs[$_GET['sub'] ?? ''])) { header('Location: procurement.php?module=procurement&sub=' . $oldSubs[$_GET['sub']]); exit; }
// open only to people given this page in Roles & Access
require_once __DIR__ . '/includes/session_check.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/page_guard.php';
pg_enforce_page($pdo);
require_once __DIR__ . '/includes/header.php';
$subTitles = [
    'supplier-identification' => 'Supplier Identification',
    'proforma' => 'Request for Proforma Invoice', 'rfq' => 'Request for Quotations (RFQ)',
    'eval-single' => 'Single Supplier Evaluation', 'eval-three' => 'Multiple Bidder Evaluation',
    'notice-provisional' => 'Provisional Notification', 'notice-final' => 'Final Notification',
    'appeal-submission' => 'Appeal Submission', 'appeal-decision' => 'Appeal Decision',
    'contract' => 'Contract Management', 'purchase-order' => 'Purchase Orders', 'delivery-note' => 'Goods Delivery Note',
    'delivery-evaluation' => 'Delivery Evaluation', 'grn' => 'Goods Received Note (GRN)',
    'invoice' => 'Supplier Invoice', 'payment' => 'Payment',
];
$sub = $_GET['sub'] ?? 'supplier-identification';
if (!isset($subTitles[$sub])) $sub = 'supplier-identification';
$ud = $_SESSION['user_data'] ?? [];
$userName = trim(($ud['first_name'] ?? '') . ' ' . ($ud['last_name'] ?? ''));
$th = 'padding:10px 14px;';
$btn = 'padding:8px 14px;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;color:white;';
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px;">
  <div>
    <h2 style="font-size:24px;font-weight:700;color:var(--gray-900);margin:0;"><i class="fas fa-handshake" style="color:var(--primary-color);margin-right:8px;"></i><?= htmlspecialchars($subTitles[$sub]) ?></h2>
    <p style="color:var(--gray-500);font-size:13px;margin:3px 0 0;">Procurement and Purchasing</p>
  </div>
  <div style="display:flex;gap:10px;align-items:center;">
    <input id="pr-search" type="search" placeholder="Search reference, supplier, title..." style="min-width:260px;padding:9px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
    <button id="pr-new" onclick="prNew()" style="<?= $btn ?>background:var(--success-color);padding:10px 18px;font-size:13px;"><i class="fas fa-plus"></i> New</button>
  </div>
</div>
<div id="pr-soon" style="display:none;padding:12px 16px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;margin-bottom:14px;font-size:13px;">This form is not built yet.</div>

<div style="background:white;border-radius:10px;box-shadow:var(--shadow);overflow:hidden;">
  <table style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead id="pr-thead"><tr style="background:var(--gray-50);text-align:left;">
      <th style="<?= $th ?>">Document No.</th><th style="<?= $th ?>">Procurement Ref. / Type</th><th style="<?= $th ?>">Supplier</th><th style="<?= $th ?>">Title / TIN</th>
      <th style="<?= $th ?>text-align:right;">Amount (RWF)</th><th style="<?= $th ?>">Date</th><th style="<?= $th ?>">Status</th><th style="<?= $th ?>"></th>
    </tr></thead>
    <tbody id="pr-tbody"><tr><td colspan="8" style="padding:40px;text-align:center;color:var(--gray-400);">Loading...</td></tr></tbody>
  </table>
</div>

<!-- editor: form on the left, live A4 preview on the right -->
<div id="pr-editor" style="display:none;position:fixed;inset:0;z-index:9999;background:#f1f5f9;flex-direction:column;">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px 18px;background:white;border-bottom:1px solid var(--gray-200);flex-wrap:wrap;">
    <strong id="pr-title" style="font-size:15px;"><?= htmlspecialchars($subTitles[$sub]) ?></strong>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <button id="pr-btn-alt" onclick="prToggleAlt()" style="<?= $btn ?>background:#7c3aed;display:none;"></button>
      <button id="pr-btn-save" onclick="prSave(false)" style="<?= $btn ?>background:var(--primary-color);"><i class="fas fa-save"></i> Save draft</button>
      <button id="pr-btn-final" onclick="prSave(true)" style="<?= $btn ?>background:#0f766e;"><i class="fas fa-check-double"></i> Finalize</button>
      <button id="pr-btn-print" onclick="prPrint()" style="<?= $btn ?>background:#059669;"><i class="fas fa-print"></i> Print</button>
      <button id="pr-btn-close" onclick="prClose()" style="<?= $btn ?>background:#64748b;"><i class="fas fa-times"></i> Close</button>
    </div>
  </div>
  <div id="pr-grid" style="flex:1;min-height:0;display:grid;grid-template-columns:minmax(340px,440px) 1fr;grid-template-rows:minmax(0,1fr);gap:16px;padding:16px;overflow:hidden;">
    <div id="pr-formcard" style="background:white;border-radius:10px;padding:16px;overflow-y:auto;">
      <div id="pr-lockmsg" style="display:none;padding:8px 10px;background:#eff6ff;border-radius:6px;font-size:12px;margin-bottom:10px;"><i class="fas fa-lock"></i> Finalized: view only.</div>
      <div id="pr-form" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;"></div>
    </div>
    <div id="pr-previewwrap" style="overflow-y:auto;">
      <div id="pr-preview" style="background:white;border:1px solid var(--gray-200);padding:28px 34px;font-family:'Times New Roman',serif;font-size:13px;line-height:1.5;min-height:700px;max-width:800px;margin:0 auto;position:relative;overflow:hidden;"></div>
    </div>
  </div>
</div>

<script>
const PR_SUB = <?= json_encode($sub) ?>;
const PR_USER = <?= json_encode($userName) ?>;
const PR_API = window.location.origin + '<?= rtrim(dirname($_SERVER["SCRIPT_NAME"]), "/") ?>/api.php?endpoint=procurement/procurement';
</script>
<script src="assets/js/qrcode.min.js?v=<?= @filemtime(__DIR__ . '/assets/js/qrcode.min.js') ?>"></script>
<script src="assets/js/procurement.js?v=<?= @filemtime(__DIR__ . '/assets/js/procurement.js') ?>"></script>
<script src="assets/js/procurement-forms.js?v=<?= @filemtime(__DIR__ . '/assets/js/procurement-forms.js') ?>"></script>
<script src="assets/js/procurement-forms-2.js?v=<?= @filemtime(__DIR__ . '/assets/js/procurement-forms-2.js') ?>"></script>
<script>prBoot();</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
