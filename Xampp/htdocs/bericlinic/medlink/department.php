<?php
// department.php - Front-end page (like patients.php pattern)
require_once __DIR__ . '/includes/signature.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/dept_scope.php';
$ownDeptOnly = ds_dept($pdo) !== null;   // a doctor: only their own department's patients, no department choice
$departmentSignature = get_user_signature($pdo, (int)($_SESSION['user_id'] ?? 0));
$departmentStamp = get_hospital_stamp($pdo);

// Check if user is an administrator (can see all departments and restricted sections)
$isAdminUser = false;
if (isset($_SESSION['user_id'])) {
    if (!empty($_SESSION['user_data']['is_admin'])) {
        $isAdminUser = true;
    } elseif (isset($_SESSION['user_data']['role']) && in_array(strtolower($_SESSION['user_data']['role']), ['admin', 'administrator'])) {
        $isAdminUser = true;
    } elseif (isset($_SESSION['user_data']['role_slugs']) && (in_array('admin', $_SESSION['user_data']['role_slugs']) || in_array('administrator', $_SESSION['user_data']['role_slugs']))) {
        $isAdminUser = true;
    } elseif (isset($_SESSION['user_role']) && in_array(strtolower($_SESSION['user_role']), ['admin', 'administrator'])) {
        $isAdminUser = true;
    } elseif (function_exists('userHasRole') && (userHasRole('admin') || userHasRole('administrator'))) {
        $isAdminUser = true;
    } else {
        require_once __DIR__ . '/includes/database.php';
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM user_roles ur
            JOIN roles r ON r.id = ur.role_id
            WHERE ur.user_id = ? AND (r.slug IN ('admin', 'administrator') OR LOWER(r.name) IN ('admin', 'administrator'))
        ");
        $stmt->execute([$_SESSION['user_id']]);
        $isAdminUser = (int)$stmt->fetchColumn() > 0;
    }
}
?>

<!-- Page Header -->
<script>
// Date pickers fire "change" for every typed year digit (0002, 0020, 0202, 2021): wait until typing stops and skip half-typed years
let _dqDebT; function dqDeb(el,fn){ clearTimeout(_dqDebT); if(el.value && el.value.slice(0,4) < '1990') return; _dqDebT=setTimeout(fn,500); }
</script>
<!-- PATIENT BOARD: header, 4 count cards, tabs, then Waiting | In Consultation | Completed | Lab Results cards.
     Breadcrumb hidden on this page. Element ids are the ones the queue scripts fill. -->
<style>
.content-area > .breadcrumb{display:none !important;}
<?php if ($ownDeptOnly): ?>#dq-dept-filter,#dq-consult-dept-filter,#dq-completed-dept-filter{display:none !important;}
<?php endif; ?>.pb-head{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;margin-bottom:18px;}
.pb-head h2{font-size:26px;font-weight:700;color:var(--gray-900);line-height:1.1;}
.pb-head p{color:var(--gray-500);font-size:14px;margin-top:4px;}
.pb-date{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;background:white;border:1px solid var(--gray-200);border-radius:8px;box-shadow:var(--shadow-sm);font-size:13px;color:var(--gray-700);}
.pb-date input{border:none;font-size:13px;color:var(--gray-700);background:transparent;outline:none;}
.pb-link{display:inline-flex;align-items:center;gap:6px;padding:8px 12px;background:white;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;color:var(--gray-700);cursor:pointer;}
.pb-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;margin-bottom:18px;}
.pb-stat{display:flex;align-items:center;gap:16px;padding:18px 20px;border-radius:12px;border:1px solid;}
.pb-stat .ic{width:62px;height:62px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:26px;flex-shrink:0;}
.pb-stat b{display:block;font-size:30px;font-weight:700;color:var(--gray-900);line-height:1.1;}
.pb-stat span{font-size:14px;color:var(--gray-700);}
.pb-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px;}
.pb-tabs{display:flex;gap:8px;flex-wrap:wrap;}
.pb-tabs button{padding:10px 18px;border:none;border-radius:10px;background:var(--gray-100);color:var(--gray-700);font-size:14px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:8px;}
.pb-tabs button.on{background:var(--primary-color);color:white;}
.pb-in{padding:9px 12px;border:1px solid var(--gray-200);border-radius:8px;font-size:13px;background:white;}
.pb-btn{padding:9px 16px;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:6px;white-space:nowrap;}
#dq-board-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(460px,1fr));gap:26px;}
#dq-board-cols.one{grid-template-columns:1fr;}
/* strong cards: one header colour (--pb) for all, the same as the sidebar (--gray-900 in header.php), border, deep shadow: they stand out from the page */
.pb-card{--pb:var(--gray-900);scroll-margin-top:12px;background:white;border-radius:14px;overflow:hidden;border:1px solid #cbd5e1;border-top:4px solid var(--pb);box-shadow:0 8px 24px rgba(15,23,42,.12), 0 2px 6px rgba(15,23,42,.06);}
.pb-card-h{padding:12px 16px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:16px;font-weight:700;background:var(--pb);color:white;}
.pb-search{margin-left:auto;display:inline-flex;align-items:center;gap:8px;background:white;border-radius:8px;padding:0 10px;box-shadow:inset 0 0 0 1px rgba(0,0,0,.06);}
.pb-search i{color:var(--gray-400);font-size:13px;}
.pb-search input{border:none;outline:none;padding:7px 0;font-size:13px;width:200px;background:transparent;color:var(--gray-800);font-weight:400;}
.pb-t{width:100%;border-collapse:collapse;font-size:13px;}
.pb-t th{padding:9px 12px;text-align:left;font-weight:700;color:#334155;background:#f1f5f9;border-bottom:1px solid #e2e8f0;}
.pb-t td{padding:9px 12px;border-top:1px solid var(--gray-100);vertical-align:middle;}
.pb-t tbody tr:hover{background:#f8fafc;}
.pb-t .vno{font-family:monospace;font-size:12px;color:var(--primary-color);white-space:nowrap;}
.pb-t a.vno{text-decoration:none;} .pb-t a.vno:hover{text-decoration:underline;}
.pb-act{padding:6px 12px;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:5px;white-space:nowrap;}
.pb-tag{display:inline-block;padding:3px 10px;border-radius:6px;font-size:12px;font-weight:600;white-space:nowrap;}
</style>

<!-- header and count cards hidden (kept: the scripts still fill them) -->
<div class="pb-head" style="display:none;">
  <div style="display:flex;gap:14px;align-items:center;">
    <i class="fas fa-stethoscope" style="font-size:36px;color:var(--primary-color);"></i>
    <div>
      <h2>Patient Board <span id="dept-page-title" style="display:none;">My Department</span></h2>
      <p id="dept-page-subtitle">Loading...</p>
    </div>
  </div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
    <button class="pb-link" id="dq-nav-referrals" onclick="dqSwitchTab('referrals')" title="Patients I referred"><i class="fas fa-share" style="color:#7c3aed;"></i> My Referrals <span id="dq-tab-referrals-count" style="background:var(--gray-100);padding:0 7px;border-radius:10px;font-size:11px;">0</span></button>
  </div>
  <!-- the queue's date range (set by the day picker) -->
  <input type="hidden" id="dq-waiting-date-from"><input type="hidden" id="dq-waiting-date-to">
</div>

<!-- QUEUE STATS -->
<div id="dq-main-content">
<!-- dates (From - To) shown by the four lists (visit date; completion date for Completed) -->
<div class="pb-bar" id="dq-day-bar">
  <h2 style="font-size:20px;font-weight:700;color:var(--gray-900);margin:0;"><i class="far fa-calendar-alt" style="color:var(--primary-color);"></i> <span id="dq-day-label">Today</span></h2>
  <div style="margin-left:auto;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
    <button type="button" class="pb-link" onclick="dqMoveDay(-1)" title="Previous day / period" aria-label="Previous day or period"><i class="fas fa-chevron-left"></i></button>
    <label class="pb-date" title="Show the patients from this date">From <input type="date" id="dq-day" onchange="dqDeb(this,()=>dqPickRange('from'))"></label>
    <label class="pb-date" title="Show the patients up to this date">To <input type="date" id="dq-day-to" onchange="dqDeb(this,()=>dqPickRange('to'))"></label>
    <button type="button" class="pb-link" onclick="dqMoveDay(1)" title="Next day / period" aria-label="Next day or period"><i class="fas fa-chevron-right"></i></button>
    <button type="button" class="pb-link" id="dq-day-today" onclick="dqSetDay('')" style="display:none;">Today</button>
  </div>
</div>
<div class="pb-stats" style="display:none;">
  <div class="pb-stat" style="background:#eff6ff;border-color:#bfdbfe;"><div class="ic" style="background:#dbeafe;color:#2563eb;"><i class="fas fa-users"></i></div><div><b id="dq-waiting">—</b><span>Waiting Patients</span></div></div>
  <div class="pb-stat" style="background:#ecfdf5;border-color:#bbf7d0;"><div class="ic" style="background:#d1fae5;color:#059669;"><i class="fas fa-stethoscope"></i></div><div><b id="dq-consulting">—</b><span>In Consultation</span></div></div>
  <div class="pb-stat" style="background:#fff7ed;border-color:#fed7aa;"><div class="ic" style="background:#ffedd5;color:#ea580c;"><i class="fas fa-flask"></i></div><div><b id="dq-lab-card">—</b><span>Lab Results Pending</span></div></div>
  <div class="pb-stat" style="background:#f5f3ff;border-color:#ddd6fe;"><div class="ic" style="background:#ede9fe;color:#7c3aed;"><i class="fas fa-check-circle"></i></div><div><b id="dq-today-card">—</b><span>Today's Visits</span></div></div>
</div>
<!-- filled by the queue scripts, not shown -->
<span id="dq-done" style="display:none;"></span><span id="dq-current" style="display:none;"></span>
<span id="dq-bc-total" style="display:none;"></span><span id="dq-tab-labpending-count" style="display:none;"></span><span id="dq-tab-results-count" style="display:none;"></span>

<!-- MAIN LAYOUT -->
<div style="display:grid;grid-template-columns:1fr;gap:24px;">
  <div>
    <div class="pb-bar">
      <div id="dq-stage" class="pb-tabs">
        <button data-s="waiting" class="on" onclick="dqStage('waiting')"><i class="fas fa-clock"></i> Waiting (<span id="dq-tab-waiting-count">0</span>)</button>
        <button data-s="consulting" onclick="dqStage('consulting')"><i class="fas fa-stethoscope"></i> In Consultation (<span id="dq-tab-consult-count">0</span>)</button>
        <button data-s="done" id="dq-nav-completed" onclick="dqStage('done')"><i class="fas fa-check-circle"></i> Completed (<span id="dq-tab-completed-count">0</span>)</button>
        <button data-s="lab" onclick="dqStage('lab')"><i class="fas fa-flask"></i> Lab Results (<span id="dq-tab-lab-count">0</span>)</button>
      </div>
      <div style="margin-left:auto;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <?php if ($ownDeptOnly): ?><span id="dq-own-dept" class="pb-link" style="cursor:default;" title="You see the patients of your own department"></span><?php endif; ?>
        <select title="Department" id="dq-dept-filter" class="pb-in" onchange="dqSetDept(this.value)" style="max-width:170px;"><option value="">All</option></select>
        <button class="pb-btn" onclick="dqBoardExcel()" style="background:#16a34a;color:white;" title="Excel"><i class="fas fa-file-excel"></i></button>
        <button class="pb-btn" onclick="document.querySelectorAll('.pb-search input').forEach(i => i.value='');dqLoad()" style="background:var(--primary-color);color:white;" title="Clear the searches and reload"><i class="fas fa-sync-alt"></i> Refresh</button>
      </div>
    </div>

    <!-- Patient Board: 4 cards -->
    <div id="dq-panel-board">
      <div id="dq-board-cols" class="one">
        <div id="dq-col-waiting" class="pb-card">
          <div class="pb-card-h"><i class="fas fa-clock"></i> Waiting Patients (<span id="dq-col-waiting-n">0</span>)
            <label class="pb-search"><i class="fas fa-search"></i><input type="text" id="dq-s-w" placeholder="Search waiting..." oninput="dqBoardSearch(this)"></label>
            <span id="dq-vf" style="display:inline-flex;border-radius:6px;overflow:hidden;border:1px solid rgba(255,255,255,.5);font-size:12px;">
              <button type="button" data-vf="" onclick="dqSetVitalsFilter('')" style="padding:5px 10px;border:none;cursor:pointer;font-weight:600;">All (<span id="dq-vf-all">0</span>)</button>
              <button type="button" data-vf="pending" onclick="dqSetVitalsFilter('pending')" style="padding:5px 10px;border:none;cursor:pointer;font-weight:600;" title="Vital signs / triage not finished yet"><i class="fas fa-hourglass-half"></i> Vitals pending (<span id="dq-vf-pending">0</span>)</button>
              <button type="button" data-vf="done" onclick="dqSetVitalsFilter('done')" style="padding:5px 10px;border:none;cursor:pointer;font-weight:600;" title="Vital signs recorded: ready for the doctor"><i class="fas fa-heartbeat"></i> Vitals done (<span id="dq-vf-done">0</span>)</button>
            </span>
            <button onclick="dqCallNext()" id="dqCallNextBtn" class="pb-act" style="background:white;color:var(--gray-900);"><i class="fas fa-forward"></i> Call Next</button>
            </div>
          <table class="pb-t"><thead><tr><th style="width:36px;">#</th><th>Patient</th><th>Visit No.</th><th>Reason</th><th style="text-align:center;">Action</th></tr></thead>
            <tbody id="dq-board-tbody-w"><tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:22px;"></i></td></tr></tbody></table>
        </div>
        <div id="dq-col-consult" class="pb-card">
          <div class="pb-card-h"><i class="fas fa-stethoscope"></i> In Consultation (<span id="dq-col-consult-n">0</span>)
            <label class="pb-search"><i class="fas fa-search"></i><input type="text" id="dq-s-c" placeholder="Search in consultation..." oninput="dqBoardSearch(this)"></label>
            </div>
          <table class="pb-t"><thead><tr><th style="width:36px;">#</th><th>Patient</th><th>Visit No.</th><th>With</th><th style="text-align:center;">Action</th></tr></thead>
            <tbody id="dq-board-tbody"><tr><td colspan="5" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:22px;"></i></td></tr></tbody></table>
        </div>
        <div id="dq-col-done" class="pb-card">
          <div class="pb-card-h"><i class="fas fa-check-circle"></i> <span id="dq-col-done-label">Completed Today</span> (<span id="dq-col-done-n">0</span>)
            <label class="pb-search"><i class="fas fa-search"></i><input type="text" id="dq-s-d" placeholder="Search completed (all dates)..." oninput="dqBoardSearch(this)"></label>
            <button class="pb-act" style="background:white;color:var(--gray-900);" onclick="dqSwitchTab('completed')" title="All completed consultations: dates, pages, reopen"><i class="fas fa-history"></i> Full history</button>
            </div>
          <table class="pb-t"><thead><tr><th style="width:36px;">#</th><th>Patient</th><th>Visit No.</th><th>Completed At</th><th style="text-align:center;">Action</th></tr></thead>
            <tbody id="dq-board-tbody-d"></tbody></table>
        </div>
        <div id="dq-col-lab" class="pb-card">
          <div class="pb-card-h"><i class="fas fa-flask"></i> Laboratory Results (<span id="dq-col-lab-n">0</span>)
            <label class="pb-search"><i class="fas fa-search"></i><input type="text" id="dq-s-l" placeholder="Search lab results..." oninput="dqBoardSearch(this)"></label>
            </div>
          <table class="pb-t"><thead><tr><th style="width:36px;">#</th><th>Patient</th><th>Test</th><th>Result</th><th style="text-align:center;">Status</th></tr></thead>
            <tbody id="dq-board-tbody-l"></tbody></table>
          <div id="dq-lab-closed-link" style="display:none;padding:10px 16px;border-top:1px solid var(--gray-100);text-align:right;"><button class="pb-act" style="background:var(--gray-100);color:var(--gray-700);" onclick="dqSwitchTab('closedresults')"><i class="fas fa-lock"></i> Results of closed visits</button></div>
        </div>
      </div>
    </div>

    <!-- Waiting list (hidden: feeds the Patient Board and the cards) -->
    <div id="dq-panel-waiting" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-list-ol" style="color:var(--warning-color);"></i> Waiting Queue
        </h3>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <input type="text" id="dq-search" style="display:none;">
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Visit</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Registered</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Department</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Status</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;color:var(--gray-700);">Action</th>
            </tr>
          </thead>
          <tbody id="dq-tbody">
            <tr><td colspan="7" style="padding:48px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i></td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- In Consultation Tab Content -->
    <div id="dq-panel-consulting" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-stethoscope" style="color:var(--primary-color);"></i> Currently In Consultation
        </h3>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select title="Department" id="dq-consult-dept-filter" onchange="dqSetDept(this.value)" style="padding:7px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;max-width:180px;"><option value="">All</option></select>
          <button onclick="dqExcel('consulting')" style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-file-excel"></i> Excel</button>
          <input type="text" id="dq-consult-search" placeholder="Search patient, doctor, visit..." oninput="dqFilterTab('consulting')" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:200px;">
          <button onclick="document.getElementById('dq-consult-search').value='';dqLoad()" style="padding:8px 14px;background:var(--gray-50);color:var(--gray-600);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;" title="Clear filter & Refresh">
            <i class="fas fa-sync-alt"></i>
          </button>
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Visit</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Registered</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Doctor</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Department</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Started</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;color:var(--gray-700);">Action</th>
            </tr>
          </thead>
          <tbody id="dq-consult-tbody">
            <tr><td colspan="7" style="padding:48px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i></td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Result Pending Tab Content -->
    <div id="dq-panel-labpending" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-hourglass-half" style="color:#d97706;"></i> Patients With Lab Results Pending
        </h3>
        <div style="display:flex;gap:8px;align-items:center;">
          <input type="text" id="dq-labpending-search" placeholder="Search patient, visit, test..." oninput="dqFilterTab('labpending')" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:220px;">
          <button onclick="dqLoadLabPending()" style="padding:8px 14px;background:var(--gray-50);color:var(--gray-600);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Visit</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Pending Tests</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Department</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Ordered</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;color:var(--gray-700);">Action</th>
            </tr>
          </thead>
          <tbody id="dq-labpending-tbody"></tbody>
        </table>
      </div>
    </div>

    <!-- Results Tab Content -->
    <div id="dq-panel-results" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-flask" style="color:#0891b2;"></i> Lab Results by Visit State
        </h3>
        <div style="display:flex;gap:8px;align-items:center;">
          <select id="dq-results-state" onchange="dqLoadResults()" title="Visit state" style="padding:7px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"><option value="open">Open</option><option value="closed">Closed</option></select>
          <input type="text" id="dq-results-search" placeholder="Search patient, visit, test..." oninput="dqFilterTab('results')" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:220px;">
          <button onclick="dqLoadResults()" style="padding:8px 14px;background:var(--gray-50);color:var(--gray-600);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;" title="Refresh"><i class="fas fa-sync-alt"></i></button>
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:2px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Visit</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Results</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Diagnosis</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Department</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;color:var(--gray-700);">Resulted</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;color:var(--gray-700);">Action</th>
            </tr>
          </thead>
          <tbody id="dq-results-tbody"></tbody>
        </table>
      </div>
    </div>

    <!-- Completed Tab Content -->
    <div id="dq-panel-completed" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-check-circle" style="color:var(--success-color);"></i> Completed Consultations
        </h3>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <input type="date" id="dq-completed-date-from" onchange="dqDeb(this,dqLoadCompleted)" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;" title="From date">
          <span style="font-size:12px;color:var(--gray-400);">to</span>
          <input type="date" id="dq-completed-date-to" onchange="dqLoadCompleted()" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;" title="To date">
          <select title="Department" id="dq-completed-dept-filter" onchange="dqSetDept(this.value)" style="padding:7px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;max-width:180px;"><option value="">All</option></select>
          <button onclick="dqExcel('completed')" style="padding:8px 14px;background:#16a34a;color:white;border:none;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;"><i class="fas fa-file-excel"></i> Excel</button>
          <input type="text" id="dq-completed-search" placeholder="Search patient, phone, doctor, diagnosis (all dates)..." oninput="dqDeb(this,dqLoadCompleted)" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:220px;">
          <button onclick="document.getElementById('dq-completed-date-from').value='';document.getElementById('dq-completed-date-to').value='';document.getElementById('dq-completed-search').value='';dqLoadCompleted()" style="padding:7px 12px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;" title="Clear filter">All</button>
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Visit No.</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Registered</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Doctor</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Diagnosis</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Department</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;">Action</th>
            </tr>
          </thead>
          <tbody id="dq-completed-tbody">
            <tr><td colspan="7" style="padding:48px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i></td></tr>
          </tbody>
        </table>
      </div>
      <div id="dq-completed-pager" style="display:none;padding:12px 20px;border-top:1px solid var(--gray-200);align-items:center;justify-content:space-between;gap:10px;font-size:13px;color:var(--gray-600);">
        <span><span id="dq-completed-pager-info"></span> &middot; Show <select onchange="DQ_COMP_PER=+this.value;dqLoadCompleted(1)" style="padding:4px 6px;border:1px solid var(--gray-200);border-radius:6px;"><option value="20">20</option><option value="50">50</option><option value="100">100</option><option value="0">All</option></select></span>
        <span style="display:flex;gap:6px;">
          <button id="dq-completed-prev" onclick="dqLoadCompleted(dqCompPage-1)" style="padding:6px 12px;border:1px solid var(--gray-200);border-radius:6px;background:white;cursor:pointer;">&laquo; Prev</button>
          <button id="dq-completed-next" onclick="dqLoadCompleted(dqCompPage+1)" style="padding:6px 12px;border:1px solid var(--gray-200);border-radius:6px;background:white;cursor:pointer;">Next &raquo;</button>
        </span>
      </div>
    </div>

    <!-- Referrals Tab Content -->
    <div id="dq-panel-referrals" style="display:none;background:white;border-radius:0 0 var(--radius) var(--radius);box-shadow:var(--shadow);overflow:hidden;">
      <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);">
          <i class="fas fa-share" style="color:#7c3aed;"></i> Patients I Referred
        </h3>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <input type="date" id="dq-referrals-date-from" onchange="dqDeb(this,dqLoadReferrals)" style="padding:7px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;" title="From date">
          <span style="font-size:12px;color:var(--gray-400);">to</span>
          <input type="date" id="dq-referrals-date-to" onchange="dqDeb(this,dqLoadReferrals)" style="padding:7px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;" title="To date">
          <input type="text" id="dq-referrals-search" placeholder="Search patient, dept, reason (all dates)..." oninput="clearTimeout(window._dqRefT);window._dqRefT=setTimeout(dqLoadReferrals,400)" style="padding:7px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;width:210px;">
          <button onclick="document.getElementById('dq-referrals-date-from').value='';document.getElementById('dq-referrals-date-to').value='';document.getElementById('dq-referrals-search').value='';dqLoadReferrals()" style="padding:7px 12px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;" title="Clear filter & Refresh"><i class="fas fa-sync-alt"></i></button>
        </div>
      </div>
      <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:14px;">
          <thead>
            <tr style="background:var(--gray-50);border-bottom:1px solid var(--gray-200);">
              <th style="padding:10px 12px;text-align:left;font-weight:600;">#</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Patient</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Visit No.</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Referred To</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Diagnosis</th>
              <th style="padding:10px 12px;text-align:left;font-weight:600;">Date</th>
              <th style="padding:10px 12px;text-align:center;font-weight:600;">Status</th>
            </tr>
          </thead>
          <tbody id="dq-referrals-tbody">
            <tr><td colspan="7" style="padding:48px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i></td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Quick Actions (only when patient selected) -->
    <div id="dq-actions" style="display:none;margin-top:16px;">
      <div style="background:white;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;">
        <div style="padding:14px 20px;border-bottom:1px solid var(--gray-200);">
          <h3 style="font-size:15px;font-weight:600;color:var(--gray-900);">
            <i class="fas fa-clipboard-check" style="color:var(--primary-color);"></i> Orders & Notes
          </h3>
          <p id="dq-action-patient" style="font-size:13px;color:var(--gray-500);margin-top:2px;">No patient selected</p>
        </div>
        <div style="padding:16px 20px;">
          <div id="dq-order-list" style="font-size:13px;color:var(--gray-500);">Select a patient to see orders.</div>
        </div>
      </div>
    </div>

  </div>
</div>

<!-- ============================================
MODALS
============================================ -->

<!-- Order Menu Modal -->
<div id="modal-orderMenu" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:400px;max-width:90vw;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;color:var(--gray-900);"><i class="fas fa-file-medical" style="color:var(--primary-color);"></i> Electronic Orders</h3>
      <button onclick="hideModal('orderMenu')" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:16px 20px;">
      <p style="font-size:12px;color:var(--gray-500);margin-bottom:12px;" id="om-patient-label">Select an order type</p>
      <div style="display:flex;flex-direction:column;gap:8px;">
        <button onclick="hideModal('orderMenu');rxOpenModal();" style="display:flex;align-items:center;gap:12px;padding:14px 16px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;cursor:pointer;text-align:left;width:100%;">
          <i class="fas fa-prescription" style="font-size:18px;color:#16a34a;width:24px;text-align:center;"></i>
          <div><div style="font-size:13px;font-weight:600;color:#166534;">Drug Prescription</div><div style="font-size:11px;color:var(--gray-500);">Prescribe medications</div></div>
        </button>
        <button onclick="hideModal('orderMenu');showLabModal('lab');" style="display:flex;align-items:center;gap:12px;padding:14px 16px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;cursor:pointer;text-align:left;width:100%;">
          <i class="fas fa-flask" style="font-size:18px;color:#2563eb;width:24px;text-align:center;"></i>
          <div><div style="font-size:13px;font-weight:600;color:#1e40af;">Lab Test</div><div style="font-size:11px;color:var(--gray-500);">Order laboratory investigation</div></div>
        </button>
        <button onclick="hideModal('orderMenu');showLabModal('radiology');" style="display:flex;align-items:center;gap:12px;padding:14px 16px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;cursor:pointer;text-align:left;width:100%;">
          <i class="fas fa-x-ray" style="font-size:18px;color:#d97706;width:24px;text-align:center;"></i>
          <div><div style="font-size:13px;font-weight:600;color:#92400e;">Radiology / Imaging</div><div style="font-size:11px;color:var(--gray-500);">X-Ray, Ultrasound, CT, MRI</div></div>
        </button>
        <button onclick="hideModal('orderMenu');showModal('referral');" style="display:flex;align-items:center;gap:12px;padding:14px 16px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;cursor:pointer;text-align:left;width:100%;">
          <i class="fas fa-share" style="font-size:18px;color:#dc2626;width:24px;text-align:center;"></i>
          <div><div style="font-size:13px;font-weight:600;color:#991b1b;">Referral</div><div style="font-size:11px;color:var(--gray-500);">Refer to another department</div></div>
        </button>
        <button onclick="hideModal('orderMenu');document.getElementById('admit-patient-info').textContent=dqCurrentPatient?dqCurrentPatient.patientName+' ('+dqCurrentPatient.visitNo+')':'';showModal('admission');" style="display:flex;align-items:center;gap:12px;padding:14px 16px;background:#f5f3ff;border:1px solid #ddd6fe;border-radius:8px;cursor:pointer;text-align:left;width:100%;">
          <i class="fas fa-procedures" style="font-size:18px;color:#7c3aed;width:24px;text-align:center;"></i>
          <div><div style="font-size:13px;font-weight:600;color:#5b21b6;">Admit Patient</div><div style="font-size:11px;color:var(--gray-500);">Admit to ward / inpatient</div></div>
        </button>
      </div>
    </div>
  </div>
</div>

</div><!-- end dq-main-content -->

<!-- Patient Details Section -->
<div id="modal-patientDetails" style="display:none;">
  <div style="background:white;border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;padding-bottom:12px;border-bottom:2px solid var(--gray-200);">
      <h3 style="font-size:18px;font-weight:600;color:var(--gray-900);"><i class="fas fa-user-circle" style="color:var(--primary-color);"></i> Patient Details</h3>
      <div style="display:flex;gap:8px;">
        <button onclick="pvOpen()" style="padding:8px 16px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;font-weight:600;"><i class="fas fa-clock-rotate-left"></i> Previous Visit</button>
        <button onclick="printExternalRx()" id="btn-print-ext-rx" style="display:none;padding:8px 16px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;cursor:pointer;font-weight:600;"><i class="fas fa-print"></i> Print External Prescription</button>
        <button onclick="hideModal('patientDetails')" style="padding:8px 16px;background:var(--gray-100);color:var(--gray-700);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;font-weight:600;"><i class="fas fa-arrow-left"></i> Back</button>
      </div>
    </div>
    <div id="pd-content">
      <div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i></div>
    </div>
  </div>
</div>

<!-- Edit patient modal (same fields as reception edit) -->
<div id="dq-pe-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:10000;align-items:center;justify-content:center;padding:16px;">
  <div style="background:white;border-radius:12px;padding:28px;width:100%;max-width:850px;max-height:90vh;overflow-y:auto;position:relative;">
    <button onclick="dqPeClose()" style="position:absolute;top:16px;right:16px;background:none;border:none;font-size:20px;cursor:pointer;color:var(--gray-400);"><i class="fas fa-times"></i></button>
    <h3 style="font-size:18px;font-weight:600;margin-bottom:20px;"><i class="fas fa-user-edit" style="color:var(--primary-color);margin-right:8px;"></i> Edit Patient</h3>
    <div id="dq-pe-alert" style="display:none;"></div>
    <form id="dq-pe-form" onsubmit="dqPeSubmit(event)"></form>
  </div>
</div>

<!-- Previous visits modal (same as consultation.php) -->
<div id="pv-modal" onclick="if(event.target===this)pvClose()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:10000;align-items:center;justify-content:center;padding:16px;">
  <div style="background:white;border-radius:12px;width:100%;max-width:1100px;height:90vh;display:flex;flex-direction:column;position:relative;">
    <div style="padding:16px 24px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:17px;font-weight:700;margin:0;"><i class="fas fa-clock-rotate-left" style="color:var(--primary-color);"></i> Previous Visits</h3>
      <button onclick="pvClose()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--gray-400);"><i class="fas fa-times"></i></button>
    </div>
    <div id="pv-cards" style="padding:12px 24px;display:flex;gap:10px;overflow-x:auto;border-bottom:1px solid var(--gray-200);flex-shrink:0;"></div>
    <div id="pv-detail" style="padding:20px 24px;overflow-y:auto;flex:1;"></div>
  </div>
</div>

<!-- Department Form Modal -->
<div id="modal-departmentForm" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:600px;max-width:90vw;max-height:85vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <!-- Header with patient info -->
    <div style="padding:20px;border-bottom:1px solid var(--gray-200);background:var(--gray-50);">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px;">
        <div>
          <h2 style="font-size:18px;font-weight:700;color:var(--gray-900);margin:0;">Department Form</h2>
          <p style="font-size:12px;color:var(--gray-500);margin:4px 0 0 0;">Fill out the department-specific form for this consultation</p>
        </div>
        <button onclick="hideFormModal()" style="border:none;background:none;font-size:28px;cursor:pointer;color:var(--gray-400);">&times;</button>
      </div>
      
      <!-- Patient Info Card -->
      <div style="background:white;border:1px solid var(--gray-200);border-radius:8px;padding:12px;margin-top:12px;">
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;">
          <div>
            <div style="font-size:11px;font-weight:600;color:var(--gray-500);text-transform:uppercase;">Patient Name</div>
            <div style="font-size:14px;font-weight:600;color:var(--gray-900);margin-top:2px;" id="mf-patient-name">—</div>
          </div>
          <div>
            <div style="font-size:11px;font-weight:600;color:var(--gray-500);text-transform:uppercase;">Patient ID</div>
            <div style="font-size:14px;font-weight:600;color:var(--primary-color);margin-top:2px;font-family:monospace;" id="mf-patient-id">—</div>
          </div>
          <div>
            <div style="font-size:11px;font-weight:600;color:var(--gray-500);text-transform:uppercase;">Queue #</div>
            <div style="font-size:14px;font-weight:600;color:var(--gray-900);margin-top:2px;" id="mf-queue-no">—</div>
          </div>
        </div>
      </div>
    </div>
    
    <!-- Form Content -->
    <div style="padding:20px;">
      <!-- Form selector -->
      <div style="margin-bottom:16px;">
        <label style="display:block;font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;">
          <i class="fas fa-clipboard-list"></i> Select Form
        </label>
        <select id="mf-form-select" onchange="mfLoadFormFields()" style="width:100%;padding:10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;">
          <option value="">— Select Form —</option>
        </select>
      </div>

      <!-- Form fields container -->
      <div id="mf-form-fields" style="display:none;background:var(--gray-50);border-radius:6px;padding:16px;border:1px solid var(--gray-200);max-height:350px;overflow-y:auto;margin-bottom:16px;"></div>

      <!-- Action Buttons -->
      <div style="display:flex;gap:8px;">
        <button onclick="hideFormModal()" style="flex:1;padding:11px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-weight:600;cursor:pointer;font-size:13px;color:var(--gray-700);">
          <i class="fas fa-times"></i> Cancel
        </button>
        <button onclick="mfSaveForm()" style="flex:1;padding:11px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-weight:600;cursor:pointer;font-size:13px;">
          <i class="fas fa-save"></i> Save Form & Serve Patient
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Lab / Radiology Order Modal -->
<div id="modal-labOrder" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:600px;max-width:95vw;max-height:85vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;" id="modal-labOrder-title"><i class="fas fa-flask" style="color:#2563eb;"></i> Lab Test Order</h3>
      <button onclick="hideModal('labOrder')" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <!-- Patient info -->
      <div style="background:var(--gray-50);border-radius:6px;padding:10px 14px;margin-bottom:16px;font-size:13px;font-weight:600;color:var(--gray-700);" id="lab-patient-info">No patient selected</div>

      <!-- Order Type -->
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Order Type</label>
        <select id="mo-lab-type" onchange="labLoadTests()" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;">
          <option value="lab">Lab Test</option>
          <option value="radiology">Radiology / Imaging</option>
        </select>
      </div>

      <!-- Available Tests -->
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;">Select Tests</label>
        <div id="lab-tests-list" style="border:1px solid var(--gray-200);border-radius:8px;max-height:200px;overflow-y:auto;padding:4px;">
          <div style="padding:20px;text-align:center;color:var(--gray-400);font-size:12px;">Loading tests...</div>
        </div>
      </div>

      <!-- Selected Tests Summary -->
      <div id="lab-selected-summary" style="display:none;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px;margin-bottom:12px;">
        <div style="font-size:12px;font-weight:600;color:#1e40af;margin-bottom:6px;">Selected Tests:</div>
        <div id="lab-selected-list" style="font-size:12px;color:#1e40af;"></div>
        <div class="px" style="display:flex;justify-content:space-between;margin-top:8px;padding-top:8px;border-top:1px solid #bfdbfe;">
          <span style="font-size:13px;font-weight:700;color:#1e40af;">Total:</span>
          <span style="font-size:13px;font-weight:700;color:#1e40af;" id="lab-total-price">0 RWF</span>
        </div>
      </div>

      <!-- Notes -->
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Clinical Notes</label>
        <textarea id="mo-lab-details" rows="2" placeholder="Any specific instructions..." style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;resize:vertical;font-size:13px;"></textarea>
      </div>

      <!-- Insurance toggle -->
      <div style="margin-bottom:12px;" id="lab-ins-toggle">
        <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:var(--gray-700);cursor:pointer;">
          <input type="checkbox" id="lab-apply-insurance" onchange="labUpdateSummary()"> Apply Insurance Coverage
        </label>
        <div id="lab-ins-info" class="px" style="display:none;margin-top:6px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:6px;padding:8px 10px;font-size:12px;color:#1e40af;">
          <span id="lab-ins-detail"></span>
        </div>
      </div>

      <button onclick="labSubmitOrder()" id="btn-mo-lab" style="width:100%;padding:10px;background:var(--primary-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;">
        <i class="fas fa-paper-plane"></i> Send Order & Create Invoice
      </button>
    </div>
  </div>
</div>

<!-- Prescription Modal (Multi-Drug) -->
<div id="modal-prescription" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:700px;max-width:95vw;max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-prescription" style="color:#16a34a;"></i> Drug Prescription</h3>
      <button onclick="hideModal('prescription')" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <!-- Patient Info -->
      <div style="background:var(--gray-50);border-radius:6px;padding:10px 14px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;">
        <span style="font-size:13px;font-weight:600;color:var(--gray-700);" id="rx-patient-info">No patient selected</span>
        <span style="font-size:12px;color:var(--gray-500);" id="rx-visit-info"></span>
      </div>

      <!-- Diagnosis -->
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Diagnosis / Indication</label>
        <input type="text" id="rx-diagnosis" placeholder="e.g. Upper Respiratory Infection" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
      </div>

      <!-- Drug Items Table -->
      <div style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
          <label style="font-size:13px;font-weight:600;color:var(--gray-700);">Medications</label>
          <button onclick="rxAddRow()" type="button" style="padding:6px 12px;background:#16a34a;color:white;border:none;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;">
            <i class="fas fa-plus"></i> Add Drug
          </button>
        </div>
        <div style="border:1px solid var(--gray-200);border-radius:8px;overflow:hidden;">
          <table style="width:100%;border-collapse:collapse;font-size:12px;" id="rx-drugs-table">
            <thead>
              <tr style="background:var(--gray-50);">
                <th style="padding:8px;text-align:left;font-weight:600;color:var(--gray-600);width:30%;">Drug</th>
                <th style="padding:8px;text-align:left;font-weight:600;color:var(--gray-600);">Dosage</th>
                <th style="padding:8px;text-align:left;font-weight:600;color:var(--gray-600);">Frequency</th>
                <th style="padding:8px;text-align:left;font-weight:600;color:var(--gray-600);">Duration</th>
                <th style="padding:8px;text-align:left;font-weight:600;color:var(--gray-600);">Qty</th>
                <th style="padding:8px;text-align:center;font-weight:600;color:var(--gray-600);width:30px;"></th>
              </tr>
            </thead>
            <tbody id="rx-drugs-tbody">
            </tbody>
          </table>
        </div>
      </div>

      <!-- Notes -->
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Notes</label>
        <textarea id="rx-notes" rows="2" placeholder="Additional notes..." style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;resize:vertical;"></textarea>
      </div>

      <!-- Destination -->
      <div style="margin-bottom:16px;">
        <label style="display:block;font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;">Send To</label>
        <div style="display:flex;gap:12px;">
          <label style="flex:1;display:flex;align-items:center;gap:8px;padding:12px;border:2px solid var(--primary-color);border-radius:8px;cursor:pointer;background:var(--primary-light);">
            <input type="radio" name="rx-destination" value="hospital" checked style="accent-color:var(--primary-color);">
            <div>
              <div style="font-size:13px;font-weight:600;color:var(--gray-900);">Hospital Pharmacy</div>
              <div style="font-size:11px;color:var(--gray-500);">Send to dispensing queue</div>
            </div>
          </label>
          <label style="flex:1;display:flex;align-items:center;gap:8px;padding:12px;border:2px solid var(--gray-200);border-radius:8px;cursor:pointer;" id="rx-external-label">
            <input type="radio" name="rx-destination" value="external" style="accent-color:var(--primary-color);">
            <div>
              <div style="font-size:13px;font-weight:600;color:var(--gray-900);">External Pharmacy</div>
              <div style="font-size:11px;color:var(--gray-500);">Print for patient</div>
            </div>
          </label>
        </div>
      </div>

      <!-- Action Buttons -->
      <div style="display:flex;gap:8px;">
        <button onclick="hideModal('prescription')" style="padding:10px 16px;background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;font-weight:500;cursor:pointer;font-size:13px;color:var(--gray-700);">
          Cancel
        </button>
        <button onclick="rxSubmitPrescription()" style="flex:1;padding:10px;background:#16a34a;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;">
          <i class="fas fa-check"></i> Submit Prescription
        </button>
        <button onclick="rxSubmitAndPrint()" style="padding:10px 16px;background:#1e40af;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;" id="rx-print-btn" title="Submit & Print">
          <i class="fas fa-print"></i> Print
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Referral Modal -->
<div id="modal-referral" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.4);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:500px;max-width:90vw;max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;">Refer to Department</h3>
      <button onclick="hideModal('referral')" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Referred To <span style="color:var(--danger-color)">*</span></label>
        <select id="mo-ref-dept" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;">
        <option value="">Select department...</option>
        </select>
      </div>
      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Referral Notes / Reason</label>
        <textarea id="mo-ref-notes" rows="3" placeholder="Reason for referral, findings, suspected diagnosis..." style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;resize:vertical;"></textarea>
      </div>
      <button onclick="submitReferral()" id="btn-mo-ref" style="width:100%;padding:10px;background:#dc2626;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;">
        <i class="fas fa-share"></i> Send Referral
      </button>
    </div>
  </div>
</div>

<!-- Admission Modal -->
<!-- Admission Request Modal (Doctor just sends request) -->
<div id="modal-admission" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;">
  <div style="background:white;border-radius:12px;width:450px;max-width:90vw;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
    <div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);display:flex;justify-content:space-between;align-items:center;">
      <h3 style="font-size:16px;font-weight:600;"><i class="fas fa-procedures" style="color:#7c3aed;"></i> Request Admission</h3>
      <button onclick="hideModal('admission')" style="border:none;background:none;font-size:22px;cursor:pointer;color:var(--gray-400);">&times;</button>
    </div>
    <div style="padding:20px;">
      <div style="background:var(--gray-50);border-radius:6px;padding:10px 14px;margin-bottom:16px;font-size:13px;font-weight:600;color:var(--gray-700);" id="admit-patient-info">No patient selected</div>

      <div style="margin-bottom:12px;">
        <label style="display:block;font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:4px;">Admission Reason <span style="color:var(--danger-color);">*</span></label>
        <textarea id="admit-diagnosis" rows="3" placeholder="Reason for admission / diagnosis..." style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;resize:vertical;font-size:13px;"></textarea>
      </div>

      <div style="margin-bottom:16px;display:grid;grid-template-columns:1fr 1fr;gap:12px;">
        <div>
          <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Type</label>
          <select id="admit-type" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
            <option value="elective">Normal Admission</option>
            <option value="emergency">Emergency</option>
            <option value="transfer">Transfer</option>
          </select>
        </div>
        <div>
          <label style="display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">Preferred Ward</label>
          <select id="admit-ward-pref" style="width:100%;padding:9px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
            <option value="">Any available</option>
            <option value="general">General</option>
            <option value="vip">VIP</option>
            <option value="icu">ICU</option>
            <option value="maternity">Maternity</option>
            <option value="pediatric">Pediatric</option>
            <option value="isolation">Isolation</option>
          </select>
        </div>
      </div>

      <button onclick="admitSubmit()" style="width:100%;padding:10px;background:#7c3aed;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;">
        <i class="fas fa-paper-plane"></i> Send Admission Request
      </button>
    </div>
  </div>
</div>

<script src="vendor/js/html2pdf.bundle.min.js"></script>
<script src="vendor/js/xlsx.full.min.js"></script>
<script src="js/approved-edit.js?v=<?= filemtime(__DIR__ . '/js/approved-edit.js') ?>"></script>
<script>
// Session data injected from PHP
window._sessionUserId = <?php echo isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0; ?>;
window._sessionUserData = <?php echo json_encode($_SESSION['user_data'] ?? []); ?>;
window._isAdminUser = <?php echo $isAdminUser ? 'true' : 'false'; ?>;
</script>
<script>
// ============================================================
// Configuration — ALL data fetched via API (like patients.php)
// ============================================================
const _deptBase = (typeof window.appBasePath !== 'undefined' && window.appBasePath !== null) ? window.appBasePath : (window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/')) || '');
const dqAPI = window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms';
const consultAPI = window.location.origin + _deptBase + '/api.php?endpoint=consultation/consult';
const visitsAPI = window.location.origin + _deptBase + '/api.php?endpoint=patients/visits';
const deptAPI = window.location.origin + _deptBase + '/api.php?endpoint=hr/departments';
const usersAPI = window.location.origin + _deptBase + '/api.php?endpoint=settings/users';
window._departmentSignature = <?php echo json_encode($departmentSignature['data_uri'] ?? null); ?>;
window._departmentStamp = <?php echo json_encode($departmentStamp); ?>;
<?php require_once __DIR__ . '/includes/auth.php'; ?>
// Closed visits: admin / Approvals > Visit Requests access reopens directly; doctors and nurses send a request there
const DQ_CAN_REOPEN = <?= (isUserAdmin($pdo) || canUsePage($pdo, 'visit-requests.php')) ? 'true' : 'false' ?>;
const DQ_CAN_CLOSE = <?= canUsePage($pdo, 'workflow.php?module=workflow&sub=closure') ? 'true' : 'false' ?>; // Visit Closure rights: "Close Visit" in the Completed card
const wfAPI = window.location.origin + _deptBase + '/api.php?endpoint=workflow/workflow&action=';
let dqMyReopenReq = {}; // my pending reopen requests: visit_id (closed visit) or 'c<visit>:<dept>' (completed consultation)
const dqReqMap = rows => Object.fromEntries((rows||[]).map(x => [x.kind === 'consultation' ? 'c'+x.visit_id+':'+(x.department_id||0) : x.visit_id, x]));

let loggedUserId = 0;
let deptId = 0;
const DQ_OWN_ONLY = <?= $ownDeptOnly ? 'true' : 'false' ?>;   // a doctor: own department only (the server enforces it)
let deptAll = !DQ_OWN_ONLY;    // queue spans every department for everyone else
let ownDeptName = '', dqAllDepts = [];
let ownDeptId = 0;             // the signed-in user's own department, used by Call Next
const dqVisitDept = {};        // 'visitId:deptId' -> deptId; a visit in two departments has one queue row each
let loggedUserName = '';
let dqCurrentPatient = null;
let dqCurrentVisitId = null;
let dqCurrentConsultId = null;

// ============================================================
// Bootstrap — get department from users table via API
// ============================================================
async function bootDepartment() {
  try {
    // Get user data from PHP session (injected below)
    loggedUserId = window._sessionUserId || 0;

    if (!loggedUserId) {
      document.getElementById('dept-page-title').textContent = 'Not Logged In';
      document.getElementById('dept-page-subtitle').textContent = 'Please log in to view department queue.';
      return;
    }

    // Load full user details including department_id and department_name from API
    const r = await fetch(usersAPI + '&id=' + loggedUserId);
    const j = await r.json();
    if (j.success && j.data) {
      const u = j.data;
      loggedUserName = (u.first_name || '') + ' ' + (u.last_name || '');
      loggedUserName = loggedUserName.trim() || 'User';
      
      // Get department_id from users table
      if (u.department_id) {
        deptId = parseInt(u.department_id);
        ownDeptId = deptId;
        ownDeptName = u.department_name || '';
      }

      // Department name comes from the JOIN in settings/users API
      let deptName = u.department_name || 'My Department';
      if (!deptId && !window._isAdminUser) deptName = 'No Department Assigned';

      // Queue spans all departments; the table's Department filter defaults to the user's own
      deptAll = !DQ_OWN_ONLY;
      if(DQ_OWN_ONLY){ dqDept = ''; const o = document.getElementById('dq-own-dept'); if(o) o.textContent = deptName; }
      document.getElementById('dept-page-title').textContent = deptName;
      document.getElementById('dept-page-subtitle').textContent = DQ_OWN_ONLY ? 'Patients of your department' : 'Showing consultations from all departments';

      try { dqAllDepts = ((await (await fetch(deptAPI + '&consult=1&limit=200')).json()).data || []).map(d => ({department_id: d.id, department_name: d.name})); } catch(e) {}

      // Load departments for referral dropdown
      loadReferralDepartments();

      // Load medications for prescription
      rxLoadMedications();

      // Load lab/radiology services
      labLoadServices();

      // Default date filters: today
      ['waiting','completed','referrals'].forEach(t => dfRange('dq-'+t+'-date-from','dq-'+t+'-date-to',0));
      { const f = document.getElementById('dq-waiting-date-from'), t = document.getElementById('dq-waiting-date-to'), day = document.getElementById('dq-day'), dayTo = document.getElementById('dq-day-to');
        if(!f.value){ f.value = new Date(Date.now() - new Date().getTimezoneOffset()*60000).toISOString().slice(0,10); }
        if(!t.value) t.value = f.value; if(day) day.value = f.value; if(dayTo) dayTo.value = t.value; }   // the board's From / To pickers drive the waiting date range
      // Start queue polling
      dqLoad();
      const pollEvery=(fn,ms,pauseHidden)=>{let busy=0;const run=async()=>{if(busy)return;busy=1;try{await fn()}finally{busy=0}};setInterval(()=>{if(!(pauseHidden&&document.hidden))run()},ms);if(pauseHidden)document.addEventListener('visibilitychange',()=>{if(!document.hidden)run()})};
      pollEvery(() => dqRangeDays() > 31 ? null : dqLoad(), 15000, true);   // a long period is heavy: loaded when chosen or on Refresh only
      // Load referrals count badge
      dqLoadReferralsCount();
    } else {
      document.getElementById('dept-page-subtitle').textContent = 'Could not load user data';
    }
  } catch(e) {
    document.getElementById('dept-page-subtitle').textContent = 'Error loading: ' + e.message;
  }
}

// Load all departments for referral modal
async function loadReferralDepartments() {
  const sel = document.getElementById('mo-ref-dept');
  sel.innerHTML = '<option value="">Select department...</option>';
  try {
    const r = await fetch(deptAPI + '&limit=200');
    const j = await r.json();
    if (j.success && j.data) {
      j.data.forEach(d => {
        if (parseInt(d.id) === deptId) return; // skip own department
        const o = document.createElement('option');
        o.value = d.id;
        o.textContent = d.name;
        sel.appendChild(o);
      });
    }
  } catch(e) {}
}

// ============================================================
// Utilities
// ============================================================
function dqEsc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

// Render a structured (imaging) report object as readable label/value rows instead of raw JSON
function dqFmtReport(o){
  const label = k => k.replace(/_/g,' ').replace(/\b\w/g, c => c.toUpperCase());
  const rows = (obj) => Object.entries(obj).map(([k,v]) => {
    if(k === 'attachments' || v === null || v === '' || (Array.isArray(v) && !v.length)) return '';
    if(Array.isArray(v)) v = v.join(', ');
    if(typeof v === 'object'){
      const inner = rows(v);
      return inner ? `<div style="margin-top:6px;"><div style="font-weight:700;color:#065f46;">${dqEsc(label(k))}</div><div style="padding-left:10px;">${inner}</div></div>` : '';
    }
    return `<div><span style="color:var(--gray-500);">${dqEsc(label(k))}:</span> <strong>${dqEsc(v)}</strong></div>`;
  }).join('');
  return rows(o);
}
// Payment state of a visit's invoices: paid (with invoice no.), not paid, or no invoice yet
function dqRenderPaidBadge(c){
  const n = parseInt(c.invoice_count) || 0, open = parseInt(c.unpaid_count) || 0;
  const b = (bg, fg, icon, txt) => `<div style="margin-top:4px;"><span style="background:${bg};color:${fg};padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;"><i class="fas ${icon}"></i> ${txt}</span></div>`;
  if(!n) return b('#f3f4f6', '#6b7280', 'fa-file-invoice', 'No invoice');
  if(open) return b('#fef3c7', '#92400e', 'fa-clock', 'Not paid');
  // At most 2 invoice numbers, then "+N more" (all of them on hover): a long list widened the whole page
  const nos = String(c.paid_invoice_nos || '').split(',').map(s => s.trim()).filter(Boolean);
  const shown = nos.slice(0, 2).map(dqEsc).join(', ') + (nos.length > 2 ? ' +' + (nos.length - 2) + ' more' : '');
  return `<div style="margin-top:4px;"><span title="${dqEsc(nos.join(', '))}" style="background:#d1fae5;color:#065f46;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px;white-space:normal;overflow-wrap:anywhere;max-width:100%;"><i class="fas fa-check-circle"></i> Paid · ${shown}</span></div>`;
}
// Excel export of the lists last loaded for each tab (respects the date filters, not the search box)
const dqExportData = {waiting:[], consulting:[], completed:[]};
function dqExcel(tab){
  const list = dqExportData[tab] || [];
  if(!list.length) return alert('Nothing to export.');
  const pay = v => (v.payment_type === 'insurance' || v.payment_type === 'mixed') && v.company_name ? v.company_name + ' (' + (v.copayment_percentage ?? 15) + '% Copay)' : 'Self-Pay';
  const time = t => t ? new Date(t).toLocaleString() : '';
  let head, row;
  if(tab === 'waiting'){
    head = ['#','Patient','Patient No','Visit No','Payment','Status','Department','Vitals'];
    row = (v,i) => [i+1, v.patient_name, v.patient_no, v.visit_no, pay(v), 'Waiting', v.department_name, parseInt(v.vitals_count) ? 'Recorded' : 'None'];
  } else if(tab === 'consulting'){
    head = ['#','Patient','Patient No','Visit No','Payment','Doctor','Department','Started','Vitals'];
    row = (v,i) => [i+1, v.patient_name, v.patient_no, v.visit_no, pay(v), v.doctor_name, v.department_name, time(v.consultation_started_at || v.queued_at), parseInt(v.vitals_count) ? 'Recorded' : 'None'];
  } else {
    head = ['#','Patient','Patient No','Visit No','Payment','Invoice Status','Invoice No','Doctor','Diagnosis','Department'];
    row = (v,i) => {
      const n = parseInt(v.invoice_count) || 0, open = parseInt(v.unpaid_count) || 0;
      return [i+1, v.patient_name, v.patient_no, v.visit_no, pay(v), !n ? 'No invoice' : open ? 'Not paid' : 'Paid', v.paid_invoice_nos || '', v.doctor_name, v.diagnosis || v.chief_complaint, v.department_name];
    };
  }
  const ws = XLSX.utils.aoa_to_sheet([head].concat(list.map((v,i) => row(v,i).map(x => x ?? ''))));
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, tab.charAt(0).toUpperCase() + tab.slice(1));
  XLSX.writeFile(wb, 'department_' + tab + '_' + new Date().toISOString().slice(0,10) + '.xlsx');
}
function dqRenderInsuranceBadge(v) {
  if (!v) return '';
  const isIns = (v.payment_type === 'insurance' || v.payment_type === 'mixed' || (v.insurance_id && v.insurance_id != 13)) && v.company_name;
  if (isIns) {
    const copay = (v.copayment_percentage !== undefined && v.copayment_percentage !== null) ? parseFloat(v.copayment_percentage) : 15;
    const pkg = v.package_name ? ` · ${dqEsc(v.package_name)}` : '';
    return `<div style="margin-top:4px;"><span style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;" title="Insurance Coverage: ${100-copay}%"><i class="fas fa-shield-alt"></i> ${dqEsc(v.company_name)}${pkg} <span style="background:#dbeafe;color:#1e40af;padding:1px 5px;border-radius:4px;font-weight:700;">${copay}% Copay</span></span></div>`;
  } else {
    return `<div style="margin-top:4px;"><span style="background:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:500;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;"><i class="fas fa-user"></i> Self-Pay (100% Copay)</span></div>`;
  }
}
function showModal(id){
  if(id==='patientDetails'){
    document.getElementById('modal-patientDetails').style.display='block';
    // Hide the main queue content
    document.getElementById('dq-main-content').style.display='none';
  } else {
    document.getElementById('modal-'+id).style.display='flex';
  }
}
function hideModal(id){
  document.getElementById('modal-'+id).style.display='none';
  if(id==='patientDetails'){
    document.getElementById('dq-main-content').style.display='block';
  }
}
function getAPIPath(p){ return p; }

// Search/filter queue table on any tab
// One department choice drives the 3 tab selects AND the top cards. null = not chosen yet (defaults to own dept), '' = All.
let dqDept = null, dqDoneToday = [], dqDeptNames = {};   // dqDept = department id as string ('' = All)
function dqSetDept(v){
  dqDept = v;
  ['dq-dept-filter','dq-consult-dept-filter','dq-completed-dept-filter'].forEach(id => { const s = document.getElementById(id); if(s) s.value = v; });
  ['waiting','consulting','completed'].forEach(dqFilterTab);
  dqUpdateDoneCard();
  dqRenderBoard();
}
function dqUpdateDoneCard(){
  const n = dqDoneToday.filter(v => !dqDept || String(v.department_id) === dqDept).length;
  ['dq-done','dq-tab-completed-count'].forEach(id => { const el = document.getElementById(id); if(el) el.textContent = n; });
}
function dqFilterTab(tab){
  let inputId, tbodyId;
  if(tab === 'waiting'){ inputId = 'dq-search'; tbodyId = 'dq-tbody'; }
  else if(tab === 'consulting'){ inputId = 'dq-consult-search'; tbodyId = 'dq-consult-tbody'; }
  else if(tab === 'completed'){ inputId = 'dq-completed-search'; tbodyId = 'dq-completed-tbody'; }
  else if(tab === 'referrals'){ inputId = 'dq-referrals-search'; tbodyId = 'dq-referrals-tbody'; }
  else if(tab === 'labpending'){ inputId = 'dq-labpending-search'; tbodyId = 'dq-labpending-tbody'; }
  else if(tab === 'results'){ inputId = 'dq-results-search'; tbodyId = 'dq-results-tbody'; }
  else return;

  const input = document.getElementById(inputId);
  const term = (input?.value || '').toLowerCase().trim();
  const rows = document.querySelectorAll('#' + tbodyId + ' tr');
  let deptCount = 0;
  rows.forEach(row => {
    if(row.querySelector('td[colspan]')) return;
    const col = {waiting:3, consulting:4, completed:5}[tab];
    const dept = col ? (dqDept || '') : '';
    const okDept = !dept || row.dataset.did === dept;
    if(okDept) deptCount++;
    row.style.display = okDept && (!term || row.textContent.toLowerCase().includes(term)) ? '' : 'none';
  });
  // counts follow the selected department ("All" = every row)
  // completed: the card + badge come from dqUpdateDoneCard (today's list), not from the Completed tab's own date range
  const cnt = {waiting:['dq-tab-waiting-count','dq-waiting'], consulting:['dq-tab-consult-count','dq-consulting'], completed:['dq-tab-completed-count']}[tab];
  if(cnt) cnt.forEach(id => { const el = document.getElementById(id); if(el) el.textContent = deptCount; });
  if(tab === 'waiting'){ const b = document.getElementById('deptQueueBadge'); if(b) b.textContent = deptCount; }
  // keep # as 1,2,3... over visible rows
  let n = 0;
  rows.forEach(row => {
    const c = row.querySelector('td.dq-no');
    if(c && row.style.display !== 'none') c.textContent = ++n;
  });
}
function dqFilterQueue(){ dqFilterTab('waiting'); }

// Fill Department selects of the Consultation + Completed tabs
function dqFillDeptSelects(){
  if (dqDept === null) dqDept = ownDeptId ? String(ownDeptId) : '';   // first render: the user's own department
  [...dqAllDepts, ...dqDoneToday, ...['waiting','consulting','completed'].flatMap(k => dqExportData[k]||[])].forEach(v => { if (v.department_id && v.department_name) dqDeptNames[v.department_id] = v.department_name; });
  if (ownDeptId && ownDeptName) dqDeptNames[ownDeptId] = ownDeptName;
  const ids = Object.keys(dqDeptNames).sort((a,b) => dqDeptNames[a].localeCompare(dqDeptNames[b]));
  ['dq-dept-filter','dq-consult-dept-filter','dq-completed-dept-filter'].forEach(id => {
    const s = document.getElementById(id); if(!s) return;
    s.innerHTML = '<option value="">All</option>' + ids.map(i => `<option value="${i}">${dqEsc(dqDeptNames[i])}</option>`).join('');
    s.value = dqDept;
  });
}

// Start consultation — update queue status and record doctor, then redirect
async function dqStartConsult(visitId, patientId, deptId){
  try{
    await fetch(visitsAPI+'&id='+visitId, {
      method:'PUT',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({consultation_status:'in_consultation', doctor_id:loggedUserId, doctor_name:loggedUserName, for_department_id:deptId})
    });
  }catch(e){}
  window.location.href=dqConsultUrl(visitId, patientId, deptId);
}
// consultation page opens on this queue's department, so two departments on one visit keep separate files
function dqConsultUrl(visitId, patientId, rowDept){
  const d = (deptAll ? rowDept : deptId) || 0;
  return 'consultation.php?visit_id='+visitId+'&patient_id='+patientId+(d ? '&department_id='+d : '');
}

// Load completed consultations
let dqCompPage=1, DQ_COMP_PER=20; // 0 = all
async function dqLoadCompleted(page){
  dqCompPage = Number.isInteger(page) && page>0 ? page : 1;  // onchange/oninput pass an Event: treat as page 1
  const tbody=document.getElementById('dq-completed-tbody');
  tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</td></tr>';
  const dateFrom=document.getElementById('dq-completed-date-from').value;
  const dateTo=document.getElementById('dq-completed-date-to').value;
  try{
    // Use the department_queue endpoint which returns done visits
    let url=window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&action=department_queue&department_id='+(deptAll?'all':deptId);
    if(dateFrom) url+='&date_from='+dateFrom;
    if(dateTo) url+='&date_to='+dateTo;
    const q=document.getElementById('dq-completed-search').value.trim(), dn=document.getElementById('dq-completed-dept-filter').value;
    if(q) url+='&done_q='+encodeURIComponent(q);
    if(dn) url+='&done_dept='+encodeURIComponent(dn);
    url+='&done_per='+(DQ_COMP_PER||'all')+'&done_page='+dqCompPage;
    const r=await fetch(url);
    const j=await r.json();
    if(!j.success){tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:#dc2626;">'+dqEsc(j.message)+'</td></tr>';return;}
    let list=j.data?.done||[];
    dqExportData.completed=list;
    if(!DQ_CAN_REOPEN && list.length){ // mark visits / consultations I already asked to reopen
      try{ const rq=await (await fetch(wfAPI+'reopen_requests')).json(); dqMyReopenReq=dqReqMap(rq.success?rq.data:[]); }catch(e){}
    }
    // one row per patient: pages count patients; the tab badge counts completed consultations
    const consults=j.data?.stats?.done_today ?? list.length, total=j.data?.stats?.done_patients ?? list.length, pages=DQ_COMP_PER?Math.max(1,Math.ceil(total/DQ_COMP_PER)):1;
    document.getElementById('dq-tab-completed-count').textContent=consults;
    const pg=document.getElementById('dq-completed-pager');
    pg.style.display=total>20||DQ_COMP_PER!==20?'flex':'none';
    document.getElementById('dq-completed-pager-info').textContent=(DQ_COMP_PER?'Page '+dqCompPage+' of '+pages:'All')+' ('+total+' patients, '+consults+' consultations)';
    document.getElementById('dq-completed-prev').disabled=dqCompPage<=1;
    document.getElementById('dq-completed-next').disabled=dqCompPage>=pages;
    if(!list.length){
      tbody.innerHTML='<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-clipboard-check" style="font-size:24px;display:block;margin-bottom:8px;"></i>No completed consultations found.</td></tr>';
      return;
    }
    dqCompRows=list;
    tbody.innerHTML=list.map((c, i)=>{
      const visitId = c.visit_id || c.id;
      if(c.department_id) dqVisitDept[visitId+':'+c.department_id]=parseInt(c.department_id);
      const many = parseInt(c.records_count||1) > 1, nv = parseInt(c.visits_count||1);
      const view = many ? `dqOpenPatientFile(${i})` : `dqOpenDetails(${visitId},${c.patient_id},'${dqEsc(c.visit_no||'')}','${dqEsc(c.patient_name||'').replace(/'/g,"\\'")}','',${c.department_id||0})`;
      return `<tr data-did="${c.department_id||''}" style="border-bottom:1px solid var(--gray-100);">
        <td class="dq-no" style="padding:10px 12px;font-weight:700;color:var(--gray-700);">${(dqCompPage-1)*DQ_COMP_PER+i+1}</td>
        <td style="padding:10px 12px;">
          <div style="font-weight:600;">${dqEsc(c.patient_name||'')}${nv>1?` <span onclick="dqOpenPatientFile(${i})" title="This patient came ${nv} times: open the patient file" style="cursor:pointer;background:#ede9fe;color:#6b21a8;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:700;margin-left:4px;"><i class="fas fa-folder-open"></i> ${nv} visits</span>`:''}</div>
          <div style="font-size:12px;color:var(--gray-500);">${dqEsc(c.patient_no||'')}</div>
          ${dqRenderInsuranceBadge(c)}
          ${dqRenderPaidBadge(c)}
        </td>
        <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(c.visit_no||'')}</td>
        <td style="padding:10px 12px;font-size:12px;color:var(--gray-500);">${dqEsc(String(c.created_at||c.visit_date||c.queued_at||'').replace('T',' ').substring(0,16))}</td>
        <td style="padding:10px 12px;font-size:13px;color:var(--gray-700);">${dqEsc(c.doctor_name||'—')}</td>
        <td style="padding:10px 12px;font-size:13px;">${dqEsc(c.diagnosis||c.chief_complaint||'—')}</td>
        <td style="padding:10px 12px;font-size:13px;color:var(--gray-700);">${dqEsc(c.department_name||'—')}</td>
        <td style="padding:10px 12px;text-align:center;white-space:nowrap;">
          <div style="display:flex;gap:4px;justify-content:center;flex-wrap:wrap;">
            <button onclick="${view}" style="padding:5px 10px;background:#6b21a8;color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;" title="${many?'Patient file: all visits':'View Details'}"><i class="fas ${many?'fa-folder-open':'fa-eye'}"></i></button>
            ${c.closed_at ? `<span title="Visit closed: records can only be viewed" style="padding:5px 10px;background:#f3f4f6;color:#6b7280;border-radius:4px;font-size:11px;font-weight:500;"><i class="fas fa-lock"></i> Closed</span>${dqReopenVisitBtn(c, visitId)}` : `${dqReopenConsultBtn(visitId, c.patient_id, c.patient_name, c.department_id, false)}`}
          </div>
        </td>
      </tr>`;
    }).join('');
    dqFillDeptSelects();
  }catch(e){
    tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:#dc2626;">Error: '+e.message+'</td></tr>';
  }
}

// ============================================================
// Patient file: every completed visit of one patient; a click opens that visit's full record
// ============================================================
let dqCompRows=[];
async function dqOpenPatientFile(i){
  const c=dqCompRows[i]; if(!c) return;
  document.getElementById('dq-pfile')?.remove();
  const box=document.createElement('div');
  box.id='dq-pfile';
  box.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9998;display:flex;align-items:flex-start;justify-content:center;padding:50px 16px;overflow-y:auto;';
  box.onclick=e=>{ if(e.target===box) box.remove(); };
  box.innerHTML=`<div style="background:white;border-radius:12px;width:100%;max-width:900px;box-shadow:0 20px 50px rgba(0,0,0,.25);overflow:hidden;">
    <div style="background:#6b21a8;color:white;padding:14px 20px;display:flex;justify-content:space-between;align-items:center;">
      <div><div style="font-size:16px;font-weight:700;"><i class="fas fa-folder-open"></i> Patient file: ${dqEsc(c.patient_name||'')}</div>
        <div style="font-size:12px;opacity:.85;">${dqEsc(c.patient_no||'')}${c.patient_phone?' · '+dqEsc(c.patient_phone):''} · click a visit to see all its records</div></div>
      <button onclick="document.getElementById('dq-pfile').remove()" style="background:none;border:none;color:white;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div id="dq-pfile-body" style="padding:16px 20px;"><div style="text-align:center;padding:20px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading visits...</div></div>
  </div>`;
  document.body.appendChild(box);
  let rows=[];
  try{
    const j=await (await fetch(window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&action=patient_completed&patient_id='+c.patient_id+'&department_id='+(deptAll?'all':deptId))).json();
    if(!j.success) throw new Error(j.message||'Could not load the visits');
    rows=j.data||[];
  }catch(e){ document.getElementById('dq-pfile-body').innerHTML='<div style="color:#dc2626;">'+dqEsc(e.message)+'</div>'; return; }
  window._dqPfileRows=rows;
  document.getElementById('dq-pfile-body').innerHTML=!rows.length?'<div style="color:var(--gray-400);">No completed visit.</div>':
    `<table style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr style="background:var(--gray-50);text-align:left;">
      <th style="padding:8px 10px;">Date</th><th style="padding:8px 10px;">Visit No.</th><th style="padding:8px 10px;">Department</th><th style="padding:8px 10px;">Doctor</th><th style="padding:8px 10px;">Diagnosis</th><th style="padding:8px 10px;">Payment</th><th></th></tr></thead><tbody>`
    + rows.map((r,k)=>`<tr onclick="dqPfileOpen(${k})" style="border-bottom:1px solid var(--gray-100);cursor:pointer;" onmouseover="this.style.background='#faf5ff'" onmouseout="this.style.background=''">
      <td style="padding:8px 10px;white-space:nowrap;">${dqEsc(String(r.done_at||r.visit_date||'').substring(0,10))}</td>
      <td style="padding:8px 10px;font-family:monospace;color:var(--primary-color);">${dqEsc(r.visit_no||'')}</td>
      <td style="padding:8px 10px;">${dqEsc(r.department_name||'—')}</td>
      <td style="padding:8px 10px;">${dqEsc(r.doctor_name||'—')}</td>
      <td style="padding:8px 10px;">${dqEsc(r.diagnosis||r.chief_complaint||'—')}</td>
      <td style="padding:8px 10px;">${dqRenderPaidBadge(r)}</td>
      <td style="padding:8px 10px;text-align:right;"><span style="padding:5px 10px;background:#6b21a8;color:white;border-radius:4px;font-size:11px;white-space:nowrap;"><i class="fas fa-eye"></i> Open</span></td></tr>`).join('')
    + '</tbody></table>';
}
function dqPfileOpen(k){
  const r=(window._dqPfileRows||[])[k]; if(!r) return;
  document.getElementById('dq-pfile')?.remove();
  const vid=r.visit_id||r.id;
  if(r.department_id) dqVisitDept[vid+':'+r.department_id]=parseInt(r.department_id);
  dqOpenDetails(vid, r.patient_id, r.visit_no||'', r.patient_name||'', '', r.department_id||0);
}

// ============================================================
// Re-open a completed consultation
// ============================================================
// A completed consultation is locked: approvers (admin / Approvals > Visit Requests) reopen it, everyone else asks them
function dqReopenConsultBtn(vid, pid, pname, deptId, board){
  const mine = dqMyReopenReq['c'+vid+':'+(deptId||0)];
  const st = board ? '' : 'padding:5px 10px;border-radius:4px;font-size:11px;font-weight:500;';
  if(mine) return `<span ${board?'class="pb-tag" ':''}title="Waiting in Approvals > Visit Requests" style="${st}background:#fef3c7;color:#92400e;"><i class="fas fa-hourglass-half"></i> Reopen requested</span>`;
  const label = DQ_CAN_REOPEN ? 'Reopen' : 'Request reopen';
  const title = DQ_CAN_REOPEN ? 'Reopen the consultation: the patient goes back to In Consultation' : 'Ask an approver to reopen this completed consultation';
  const on = `dqReopenConsultation(${vid},${pid},'${dqEsc(pname||'').replace(/'/g,"\\'")}',${deptId||0})`;
  return `<button ${board?'class="pb-act" ':''}onclick="${on}" style="${st}background:#d97706;color:white;${board?'':'border:none;cursor:pointer;'}" title="${title}"><i class="fas fa-undo"></i> ${label}</button>`;
}
async function dqReopenConsultation(visitId, patientId, patientName, deptId){
  if(!DQ_CAN_REOPEN){ // send a request to Approvals > Visit Requests
    const reason=prompt('Ask to reopen the completed consultation of '+patientName+'.\nYour request goes to Approvals > Visit Requests. Once approved, you can add to it.\n\nReason (required):');
    if(reason===null) return;
    if(reason.trim().length<3){alert('Write the reason (at least 3 characters).');return;}
    try{
      const j=await (await fetch(wfAPI+'reopen',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({kind:'consultation',visit_id:visitId,department_id:deptId||0,reason:reason.trim()})})).json();
      alert((j.success?'✓ ':'')+(j.message||'Failed'));
      if(j.success){ dqLoadCompleted(); dqLoad(); }
    }catch(e){alert('Error: '+e.message);}
    return;
  }
  if(!confirm('Re-open consultation for '+patientName+'?\nThis will move them back to your queue.')) return;
  try{
    const r=await fetch(window.location.origin + _deptBase + '/api.php?endpoint=consultation/consult',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
      action:'reopen', visit_id:visitId, patient_id:patientId, doctor_id:loggedUserId, department_id:deptId||null
    })});
    const j=await r.json();
    if(j.success){
      await dqLoad();
      dqLoadCompleted();
      dqSwitchTab('consulting');
    } else {
      alert('Failed: '+(j.message||'Error'));
    }
  }catch(e){alert('Error: '+e.message);}
}

// ============================================================
// Closed visit: ask to reopen it (Approvals > Visit Requests decides), or reopen it directly with that access.
// A reopened visit is open to every doctor and nurse.
// ============================================================
function dqReopenVisitBtn(c, visitId){
  const st='padding:5px 10px;border-radius:4px;font-size:11px;font-weight:500;';
  const mine=dqMyReopenReq[visitId];
  if(mine) return `<span title="Waiting in Approvals > Visit Requests" style="${st}background:#fef3c7;color:#92400e;"><i class="fas fa-hourglass-half"></i> Reopen requested</span>`;
  const label=DQ_CAN_REOPEN?'Reopen visit':'Request reopen';
  return `<button onclick="dqRequestReopen(${visitId},'${dqEsc(c.visit_no||'').replace(/'/g,"\\'")}','${dqEsc(c.patient_name||'').replace(/'/g,"\\'")}')" style="${st}background:white;color:#b45309;border:1px solid #d97706;cursor:pointer;" title="${DQ_CAN_REOPEN?'Unlock this visit for every doctor and nurse':'Ask an approver to reopen this closed visit'}"><i class="fas fa-lock-open"></i> ${label}</button>`;
}
async function dqRequestReopen(visitId, visitNo, patientName){
  const reason=prompt((DQ_CAN_REOPEN
      ? 'Reopen visit '+visitNo+' ('+patientName+')?\nIt will be unlocked for every doctor and nurse.'
      : 'Ask to reopen visit '+visitNo+' ('+patientName+').\nYour request goes to Approvals > Visit Requests.')+'\n\nReason (required):');
  if(reason===null) return;
  if(reason.trim().length<3){alert('Write the reason (at least 3 characters).');return;}
  try{
    const j=await (await fetch(wfAPI+'reopen',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({visit_id:visitId,reason:reason.trim()})})).json();
    alert((j.success?'✓ ':'')+(j.message||'Failed'));
    if(j.success) dqLoadCompleted();
  }catch(e){alert('Error: '+e.message);}
}

// ============================================================
// Load My Referrals count for badge (lightweight)
// ============================================================
async function dqLoadReferralsCount(){
  try{
    const r=await fetch(window.location.origin + _deptBase + '/api.php?endpoint=consultation/consult&action=my_referrals&doctor_id='+loggedUserId);
    const j=await r.json();
    if(j.success){
      document.getElementById('dq-tab-referrals-count').textContent=(j.data||[]).length;
    }
  }catch(e){}
}

// ============================================================
// Load My Referrals — patients this doctor referred out
// ============================================================
async function dqLoadReferrals(){
  const tbody=document.getElementById('dq-referrals-tbody');
  tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</td></tr>';
  const rDateFrom = document.getElementById('dq-referrals-date-from')?.value || '';
  const rDateTo = document.getElementById('dq-referrals-date-to')?.value || '';
  const rQ = (document.getElementById('dq-referrals-search')?.value || '').trim();
  try{
    const r=await fetch(window.location.origin + _deptBase + '/api.php?endpoint=consultation/consult&action=my_referrals&doctor_id='+loggedUserId+(rQ?'&q='+encodeURIComponent(rQ):''));
    const j=await r.json();
    if(!j.success){tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:#dc2626;">'+dqEsc(j.message)+'</td></tr>';return;}
    let list=j.data||[];
    // Client-side date range filtering; a search looks through every date
    if((rDateFrom || rDateTo) && !(document.getElementById('dq-referrals-search')?.value||'').trim()){
      list = list.filter(c => {
        const d = (c.created_at || '').split(' ')[0].split('T')[0];
        if(rDateFrom && d < rDateFrom) return false;
        if(rDateTo && d > rDateTo) return false;
        return true;
      });
    }
    document.getElementById('dq-tab-referrals-count').textContent=list.length;
    if(!list.length){
      tbody.innerHTML='<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-share" style="font-size:24px;display:block;margin-bottom:8px;"></i>No referrals found.</td></tr>';
      return;
    }
    tbody.innerHTML=list.map((c, i)=>{
      const statusColors={waiting:'#fef3c7',in_consultation:'#dbeafe',done:'#dcfce7'};
      const statusTextColors={waiting:'#92400e',in_consultation:'#1e40af',done:'#166534'};
      const qStatus=c.queue_status||'sent';
      return `<tr style="border-bottom:1px solid var(--gray-100);">
        <td class="dq-no" style="padding:10px 12px;font-weight:700;color:var(--gray-700);">${i+1}</td>
        <td style="padding:10px 12px;">
          <div style="font-weight:600;">${dqEsc(c.patient_name||'')}</div>
          <div style="font-size:12px;color:var(--gray-500);">${dqEsc(c.patient_no||'')}</div>
          ${dqRenderInsuranceBadge(c)}
        </td>
        <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(c.visit_no||'')}</td>
        <td style="padding:10px 12px;font-size:13px;font-weight:500;">${dqEsc(c.referred_dept_name||'—')}</td>
        <td style="padding:10px 12px;font-size:13px;">${dqEsc(c.diagnosis||'—')}</td>
        <td style="padding:10px 12px;font-size:12px;color:var(--gray-500);">${c.created_at?new Date(c.created_at).toLocaleDateString():''}</td>
        <td style="padding:10px 12px;text-align:center;"><span style="padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;background:${statusColors[qStatus]||'#f3f4f6'};color:${statusTextColors[qStatus]||'#6b7280'};">${(qStatus||'sent').replace('_',' ')}</span></td>
      </tr>`;
    }).join('');
    // no row-text filter here: the server already searched (name, no, phone, visit, dept, diagnosis) over all dates
  }catch(e){
    tbody.innerHTML='<tr><td colspan="7" style="padding:30px;text-align:center;color:#dc2626;">Error: '+e.message+'</td></tr>';
  }
}

// ============================================================
// Show Lab/Radiology Modal with pre-selected type
// ============================================================
// Quick action from queue row - set patient context then open order menu
function dqOpenOrderMenu(visitId, patientId, visitNo, patientName, queueNo, rowDept){
  if (deptAll && dqVisitDept[visitId+':'+rowDept]) deptId = dqVisitDept[visitId+':'+rowDept];
  dqCurrentVisitId = visitId;
  dqCurrentPatient = {visitId, patientId, visitNo, patientName, queueNo};
  document.getElementById('om-patient-label').textContent = 'Patient: ' + patientName + ' (' + visitNo + ')';
  showModal('orderMenu');
}

// Open patient details modal - show form data, prescriptions, orders
// Age in years (or months/days for infants) from a date of birth
function dqAgeFromDob(dob){ return patAge(dob); }

// ---- Add procedures to billing from the details modal (same flow as consultation Step 2) ----
const DQ_PROC_EXCLUDED = ['bacteriology','biochemistry','hematology','immuno-serology','parasitology','molecular','anatomical pathology','blood transfusion','laboratory'];
let dqProcServices = [], dqProcPicked = [], dqProcMatches = [];
function dqProcCardHtml(allPaid){
  dqProcPicked = [];
  const head = `<div style="border:1px solid var(--gray-200);border-radius:10px;padding:20px;margin-bottom:16px;"><h4 style="font-size:15px;font-weight:600;color:#9d174d;margin-bottom:14px;"><i class="fas fa-syringe"></i> Add Procedure</h4>`;
  if(allPaid) return head + `<div style="padding:12px;background:#f3f4f6;border-radius:6px;font-size:12px;color:var(--gray-600);"><i class="fas fa-lock"></i> This visit is already paid — procedures can no longer be added.</div></div>`;
  return head + `<div id="dq-proc-rows"></div>
    <button onclick="dqProcAddRow()" style="padding:8px 14px;background:var(--gray-50);color:var(--gray-600);border:1px solid var(--gray-200);border-radius:6px;font-size:12px;cursor:pointer;margin-bottom:14px;"><i class="fas fa-plus"></i> Add Procedure</button>
    <div><label style="font-size:12px;font-weight:500;color:var(--gray-600);">Clinical Notes</label>
      <textarea id="dq-proc-notes" rows="2" placeholder="Procedure notes / indications..." style="width:100%;padding:9px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;resize:vertical;"></textarea></div>
    <button id="dq-proc-save" onclick="dqProcSave()" style="margin-top:12px;padding:10px 20px;background:#db2777;color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;"><i class="fas fa-syringe"></i> Save Procedure & Generate Invoice</button>
  </div>`;
}
function dqProcAddRow(){
  const i = dqProcPicked.length; dqProcPicked.push({id:'', name:'', note:'', qty:1});
  const row = document.createElement('div');
  row.className = 'dq-proc-row'; row.dataset.pi = i;
  row.style.cssText = 'display:grid;grid-template-columns:2fr 1fr 70px auto;gap:10px;margin-bottom:10px;align-items:end;';
  row.innerHTML = `<div style="position:relative;"><label style="font-size:12px;font-weight:500;color:var(--gray-600);">Procedure</label>
      <input type="text" placeholder="Search procedure..." autocomplete="off" oninput="dqProcSearch(this)" onfocus="dqProcSearch(this)" style="width:100%;padding:9px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;">
      <div class="dq-proc-dd" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:100;background:white;border:1px solid var(--gray-200);border-radius:6px;max-height:180px;overflow-y:auto;box-shadow:0 4px 12px rgba(0,0,0,.1);margin-top:2px;"></div></div>
    <div><label style="font-size:12px;font-weight:500;color:var(--gray-600);">Notes</label>
      <input type="text" placeholder="Optional notes" oninput="dqProcPicked[${i}].note=this.value" style="width:100%;padding:9px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;"></div>
    <div><label style="font-size:12px;font-weight:500;color:var(--gray-600);">Qty</label>
      <input type="number" min="1" value="1" oninput="dqProcPicked[${i}].qty=Math.max(1,parseInt(this.value)||1)" style="width:100%;padding:9px 8px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;text-align:center;"></div>
    <button onclick="dqProcRemoveRow(this)" style="padding:9px 12px;background:var(--danger-color);color:white;border:none;border-radius:6px;cursor:pointer;font-size:12px;"><i class="fas fa-times"></i></button>`;
  document.getElementById('dq-proc-rows').appendChild(row);
}
function dqProcRemoveRow(btn){
  const row = btn.closest('.dq-proc-row'); dqProcPicked[row.dataset.pi] = null; row.remove();
  if(!document.querySelector('.dq-proc-row')) dqProcAddRow();
}
async function dqProcLoad(){
  if(dqProcServices.length) return;
  try{
    const j = await (await fetch(window.location.origin + _deptBase + '/api.php?endpoint=service-catalog&priced=1&category=procedure&visit_id=' + dqCurrentPatient.visitId)).json();
    dqProcServices = (j.data || []).filter(s => { const sp = (s.speciality||'').toLowerCase(); return !sp.startsWith('imaging') && !DQ_PROC_EXCLUDED.some(e => sp.includes(e)); });
  }catch(e){ dqProcServices = []; }
}
async function dqProcSearch(inp){
  await dqProcLoad();
  const row = inp.closest('.dq-proc-row'), dd = row.querySelector('.dq-proc-dd');
  dqProcPicked[row.dataset.pi].id = ''; dqProcPicked[row.dataset.pi].name = '';
  const q = inp.value.toLowerCase().trim();
  if(!q){ dd.style.display = 'none'; return; }
  dqProcMatches = dqProcServices.filter(s => (s.procedure_name||'').toLowerCase().includes(q) || (s.speciality||'').toLowerCase().includes(q) || (s.ichi_code||'').toLowerCase().includes(q)).slice(0, 15);
  dd.innerHTML = dqProcMatches.length ? dqProcMatches.map((s, k) => `<div onclick="dqProcPick(this,${k})" style="padding:8px 12px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--gray-100);" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''"><div style="font-weight:500;">${dqEsc(s.procedure_name)}</div><div style="font-size:11px;color:var(--gray-500);">${dqEsc(s.speciality||'')}</div></div>`).join('')
    : '<div style="padding:10px;color:var(--gray-400);font-size:12px;">No procedures found</div>';
  dd.style.display = 'block';
}
function dqProcPick(el, k){
  const s = dqProcMatches[k]; if(!s) return;
  const row = el.closest('.dq-proc-row');
  Object.assign(dqProcPicked[row.dataset.pi], {id:s.id, name:s.procedure_name});
  row.querySelector('input').value = s.procedure_name;
  el.closest('.dq-proc-dd').style.display = 'none';
}
async function dqProcSave(){
  const picked = dqProcPicked.filter(x => x && x.id);
  if(!picked.length) return alert('Please select at least one procedure.');
  const p = dqCurrentPatient, btn = document.getElementById('dq-proc-save');
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
  try{
    const v = (await (await fetch(window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&id=' + p.visitId)).json()).data || {};
    const hasIns = v.insurance_id && (v.payment_type === 'insurance' || v.payment_type === 'mixed');
    const j = await (await fetch(window.location.origin + _deptBase + '/api.php?endpoint=patients/billing', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({
      visit_id: p.visitId, patient_id: p.patientId, department_id: deptId || 0,
      payment_type: hasIns ? v.payment_type : 'self_pay', insurance_id: hasIns ? v.insurance_id : null,
      allow_repeat: true, // the same procedure again on purpose: billing.php skips its duplicate-procedure block
      notes: document.getElementById('dq-proc-notes').value.trim(),
      items: picked.map(x => ({service_id:x.id, description:x.name + (x.note ? ' — ' + x.note : ''), category:'procedure', quantity:x.qty||1, unit_price:0, discount:0, total:0}))
    })})).json();
    if(!j.success){ alert('Failed: ' + (j.message || 'Error')); btn.disabled = false; btn.innerHTML = '<i class="fas fa-syringe"></i> Save Procedure & Generate Invoice'; return; }
    if(j.data && j.data.id && deptId) fetch(consultAPI, {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action:'invoice_department', invoice_id:j.data.id, department_id:deptId})}).catch(()=>{});   // billing does not store the department
    alert('✓ Procedure(s) saved & invoice ' + ((j.data && j.data.invoice_no) || '') + ' generated!');
    dqReloadDetails();
  }catch(e){ alert('Error: ' + e.message); btn.disabled = false; }
}

// ---- Approval-gated corrections from the details modal (see js/approved-edit.js) ----
function dqReloadDetails(){ const p = dqCurrentPatient; dqOpenDetails(p.visitId, p.patientId, p.visitNo, p.patientName, p.queueNo); }
function dqEditDiagnosis(){
  const c = window._dqDiag; if(!c) return;
  approvedEdit('consult_diagnosis', c.id, 'Diagnosis — ' + dqCurrentPatient.visitNo, [
    {key:'diagnosis', label:'Final Diagnosis', value:c.diagnosis||''},
    {key:'differential_diagnosis', label:'Differential Diagnosis', value:c.differential_diagnosis||'', multiline:true}
  ], dqReloadDetails);
}
function dqEditAllVitals(){ const p = dqCurrentPatient; editAllVitals(p.visitId, p.patientId, dqReloadDetails, dqEditVital); }
function dqEditVital(id){
  const r = window._dqVitals[id]; if(!r) return;
  approvedEdit('consult_vital', id, r.sign_name + ' — ' + dqCurrentPatient.visitNo, [
    {key:'value', label:r.sign_name + (r.unit ? ' (' + r.unit + ')' : ''), value:r.value}
  ], dqReloadDetails);
}
function dqEditOrder(id){
  const o = window._dqOrders[id]; if(!o) return;
  let rows = null; try{ const p = JSON.parse(o.result); if(Array.isArray(p)) rows = p; else if(p && typeof p === 'object') rows = false; }catch(e){}
  // false = structured imaging report: only the order note is editable here
  const fields = rows ? rows.map((r, i) => ({key:'v'+i, label:(r.test_name||'Result')+(r.unit?' ('+r.unit+')':''), value:r.value||''}))
    : rows === false ? [] : [{key:'result', label:'Result', value:o.result||'', multiline:true}];
  fields.push({key:'details', label:'Notes', value:o.details||'', multiline:true});
  approvedEdit('consult_order', id, (o.description||o.order_type) + ' — ' + dqCurrentPatient.visitNo, fields, dqReloadDetails, rows ? body => {
    body.result = JSON.stringify(rows.map((r, i) => Object.assign({}, r, {value: body['v'+i]})));
    rows.forEach((r, i) => delete body['v'+i]);
  } : null);
}

// ---- Edit patient (mirrors reception edit form; saves via patients/patients PUT) ----
const DQ_PE_LOC = ['province_id','district_id','sector_id','cell_id','village_id'];
const DQ_PE_LOC_TYPE = ['provinces','districts','sectors','cells','villages'];
const DQ_PE_SECTIONS = [
  ['fa-user','Personal Information',[
    ['first_name','First Name *','text'],['last_name','Last Name *','text'],['date_of_birth','Date of Birth *','date'],
    ['gender','Gender *','select',[['male','Male'],['female','Female'],['other','Other']]],
    ['national_id','National ID / Passport','text'],
    ['tariff_category','Origin','select',[['rwanda','Rwandan'],['east_africa','Foreigner — East Africa'],['africa','Foreigner — Africa'],['world','Foreigner — Rest of the World']]],
    ['blood_group','Blood Group','select',[['','—'],...['A+','A-','B+','B-','AB+','AB-','O+','O-'].map(b=>[b,b])]]]],
  ['fa-phone','Contact',[
    ['phone','Phone *','tel'],['email','Email','email'],['next_of_kin','Next of Kin Full Name','text'],['emergency_contact','Emergency Contact','tel'],
    ['kin_relationship','Relationship','select',[['','—'],['spouse','Spouse'],['parent','Parent'],['child','Child'],['sibling','Sibling'],['friend','Friend'],['other','Other']]]]],
  ['fa-map-marker-alt','Location / Address',DQ_PE_LOC.map(f=>[f,f.replace('_id','').replace(/^./,c=>c.toUpperCase()),'select',[]])],
  ['fa-notes-medical','Medical Information',[
    ['allergies','Allergies','text'],['chronic_diseases','Non-communicable diseases (NCDs)','text'],['current_medications','Current Medications','text'],['medical_alerts','Medical Alerts','text']]]
];
let dqPeData = null;
// Only these fields are editable in the modal; the rest are sent back unchanged (PUT overwrites all)
const DQ_PE_SHOWN = ['blood_group','allergies'];

function dqPeBuild(){
  const st='width:100%;padding:9px 12px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;box-sizing:border-box;';
  document.getElementById('dq-pe-form').innerHTML = DQ_PE_SECTIONS.map(([ic,t,fs])=>[ic,t,fs.filter(f=>DQ_PE_SHOWN.includes(f[0]))]).filter(s=>s[2].length).map(([ic,t,fs])=>`<div style="margin-bottom:20px;">
    <h4 style="font-size:14px;font-weight:600;color:var(--gray-800);margin-bottom:10px;padding-bottom:8px;border-bottom:1px solid var(--gray-100);"><i class="fas ${ic}" style="color:var(--primary-color);margin-right:6px;"></i>${t}</h4>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">${fs.map(([id,l,ty,opts])=>{
      const lvl=DQ_PE_LOC.indexOf(id);
      const oc=lvl>=0 && lvl<4 ? ` onchange="dqPeLoadLoc(${lvl+1},this.value)"` : '';
      const f = ty==='select'
        ? `<select id="dq-pe-${id}"${oc} style="${st}">${lvl>=0?'<option value="">— Select —</option>':opts.map(o=>`<option value="${o[0]}">${o[1]}</option>`).join('')}</select>`
        : `<input id="dq-pe-${id}" type="${ty}" style="${st}">`;
      return `<div><label style="display:block;font-size:12px;font-weight:500;color:var(--gray-600);margin-bottom:3px;">${l}</label>${f}</div>`;}).join('')}</div></div>`).join('')
    + `<div style="display:flex;gap:10px;padding-top:16px;border-top:1px solid var(--gray-200);">
      <button type="submit" id="dq-pe-save" style="padding:10px 28px;background:var(--primary-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px;"><i class="fas fa-save"></i> Save Changes</button>
      <button type="button" onclick="dqPeClose()" style="padding:10px 28px;background:white;color:var(--gray-700);border:1px solid var(--gray-200);border-radius:8px;font-weight:500;cursor:pointer;font-size:14px;">Cancel</button></div>`;
}
function dqPeClose(){ document.getElementById('dq-pe-modal').style.display='none'; }
// Fill location select at level lvl from its parent, and reset the deeper levels
async function dqPeLoadLoc(lvl, parentId, selected){
  for(let i=lvl;i<5;i++) document.getElementById('dq-pe-'+DQ_PE_LOC[i]).innerHTML='<option value="">— Select —</option>';
  if(lvl>0 && !parentId) return;
  try{
    const j=await (await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/locations&type='+DQ_PE_LOC_TYPE[lvl]+(lvl?'&parent_id='+parentId:'')))).json();
    if(j.success){
      const sel=document.getElementById('dq-pe-'+DQ_PE_LOC[lvl]);
      sel.innerHTML='<option value="">— Select —</option>'+j.data.map(d=>`<option value="${d.id}">${dqEsc(d.name)}</option>`).join('');
      if(selected) sel.value=selected;
    }
  }catch(e){}
}
async function dqEditPatient(id){
  dqPeBuild();
  document.getElementById('dq-pe-alert').style.display='none';
  document.getElementById('dq-pe-modal').style.display='flex';
  try{
    const j=await (await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/patients&id='+id))).json();
    if(!j.success){alert('Error loading patient');dqPeClose();return;}
    const p=dqPeData=j.data;
    DQ_PE_SHOWN.forEach(f=>{ document.getElementById('dq-pe-'+f).value=p[f]||''; });
  }catch(e){alert('Failed to load patient: '+e.message);dqPeClose();}
}
async function dqPeSubmit(e){
  e.preventDefault();
  const p=dqPeData, al=document.getElementById('dq-pe-alert'), btn=document.getElementById('dq-pe-save');
  const v=id=>document.getElementById('dq-pe-'+id).value.trim();
  // status/notes/address aren't editable here but the PUT overwrites them, so send the loaded values back
  const body={loaded_updated_at:p.updated_at||null, status:p.status||'active', notes:p.notes||'', address:p.address||'', edited_by:window._sessionUserId};
  DQ_PE_SECTIONS.forEach(s=>s[2].forEach(([f])=>{ body[f]=DQ_PE_SHOWN.includes(f)?v(f):DQ_PE_LOC.includes(f)?(p[f]||null):(p[f]||(f==='tariff_category'?'rwanda':'')); }));
  const show=(ok,m)=>{al.innerHTML=m;al.style.cssText='display:block;margin-bottom:16px;padding:12px 16px;border-radius:8px;font-size:14px;'+(ok?'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;':'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;');};
  btn.disabled=true;
  try{
    const j=await (await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/patients&id='+p.id),{method:'PUT',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})).json();
    if(j.success){
      show(true,'<i class="fas fa-check-circle"></i> Patient updated successfully!');
      const c=dqCurrentPatient;
      setTimeout(()=>{dqPeClose();dqOpenDetails(c.visitId,c.patientId,c.visitNo,c.patientName,c.queueNo);},800);
    } else show(false,dqEsc(j.message||'Update failed'));
  }catch(err){show(false,'Request failed: '+dqEsc(err.message));}
  btn.disabled=false;
}

async function dqOpenDetails(visitId, patientId, visitNo, patientName, queueNo, rowDept){
  if (deptAll && dqVisitDept[visitId+':'+rowDept]) deptId = dqVisitDept[visitId+':'+rowDept];
  dqCurrentVisitId = visitId;
  dqCurrentPatient = {visitId, patientId, visitNo, patientName, queueNo};
  
  const content = document.getElementById('pd-content');
  content.innerHTML = '<div style="text-align:center;padding:30px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:24px;"></i> Loading...</div>';
  showModal('patientDetails');
  window._extRxItems = [];
  window._extRxPatient = patientName;
  window._extRxVisitId = visitId;
  window._extRxVisitNo = visitNo;
  document.getElementById('btn-print-ext-rx').style.display='none';

  let html = `<div style="margin-bottom:16px;background:var(--gray-50);border-radius:8px;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;">
    <div><span style="font-size:16px;font-weight:700;color:var(--gray-900);">${dqEsc(patientName)}</span>
    <span style="font-size:12px;color:var(--gray-500);margin-left:8px;">${dqEsc(visitNo)}</span></div>
  </div>`;

  // 0a. Load patient personal details & visit insurance
  try{
    const [pr, vr] = await Promise.all([
      fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/patients&id='+patientId)),
      fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&id='+visitId))
    ]);
    const pj = await pr.json();
    const vj = await vr.json();
    const v = (vj && vj.success) ? vj.data : null;
    const isIns = v && (v.payment_type === 'insurance' || v.payment_type === 'mixed' || (v.insurance_id && v.insurance_id != 13)) && v.company_name;
    const copay = isIns ? parseFloat(v.copayment_percentage ?? 15) : 100;
    const coverage = 100 - copay;

    if(pj.success && pj.data){
      const p=pj.data;
      const alg=(p.allergies||'').trim();
      if(alg && !/^(none|no|nil|n\/a|-+|none known|nkda)\b/i.test(alg))
        html = html.replace('</div>\n  </div>', '</div>\n    <span style="padding:3px 10px;border-radius:20px;background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;font-size:12px;font-weight:700;"><i class="fas fa-exclamation-triangle"></i> Allergies: '+dqEsc(alg)+'</span>\n  </div>');
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-user" style="color:var(--primary-color);"></i> Patient & Insurance Information
        </h4>
        <div style="background:var(--gray-50);border-radius:6px;padding:12px 14px;border:1px solid var(--gray-200);font-size:13px;display:grid;grid-template-columns:1fr 1fr;gap:4px 20px;">
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Full Name:</span> ${dqEsc((p.first_name||'')+' '+(p.last_name||''))}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Patient No:</span> ${dqEsc(p.patient_no||'')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Gender:</span> ${dqEsc(p.gender||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">DOB:</span> ${dqEsc(p.date_of_birth||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Age:</span> ${dqEsc(dqAgeFromDob(p.date_of_birth))}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Phone:</span> ${dqEsc(p.phone||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Address:</span> ${dqEsc([p.address,p.village_name,p.cell_name,p.sector_name,p.district_name,p.province_name].filter(Boolean).join(', ')||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Emergency Contact / Next of Kin:</span> ${dqEsc(p.next_of_kin||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Relationship:</span> ${dqEsc(p.kin_relationship||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Emergency Contact Phone:</span> ${dqEsc(p.emergency_contact||'—')}</div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:var(--gray-600);">Blood Group:</span> ${dqEsc(p.blood_group||'—')} <button onclick="dqEditPatient(${p.id})" style="margin-left:8px;padding:2px 8px;background:#2563eb;color:white;border:none;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;"><i class="fas fa-pen"></i> Edit</button></div>
          <div style="padding:4px 0;"><span style="font-weight:600;color:#dc2626;">Allergies:</span> ${dqEsc(p.allergies||'—')} <button onclick="dqEditPatient(${p.id})" style="margin-left:8px;padding:2px 8px;background:#2563eb;color:white;border:none;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;"><i class="fas fa-pen"></i> Edit</button></div>
          <div style="padding:6px 0;grid-column:1/-1;border-top:1px dashed var(--gray-200);margin-top:4px;">
            <span style="font-weight:600;color:var(--gray-700);"><i class="fas fa-shield-alt" style="color:var(--primary-color);"></i> Insurance / Payment:</span>
            ${isIns ? `
              <span style="margin-left:8px;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;padding:3px 10px;border-radius:6px;font-size:12px;font-weight:600;display:inline-flex;align-items:center;gap:6px;">
                <i class="fas fa-shield-alt"></i> <strong>${dqEsc(v.company_name)}</strong> ${v.package_name ? '· ' + dqEsc(v.package_name) : ''}
                <span style="background:#dbeafe;color:#1e40af;padding:2px 7px;border-radius:4px;font-weight:700;">${copay}% Patient Copay</span>
                <span style="color:#059669;font-size:11px;">(${coverage}% Covered)</span>
              </span>
            ` : `
              <span style="margin-left:8px;background:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;padding:3px 10px;border-radius:6px;font-size:12px;font-weight:500;display:inline-flex;align-items:center;gap:4px;">
                <i class="fas fa-user"></i> Self-Pay / Cash (100% Patient Copay)
              </span>
            `}
          </div>
          ${p.chronic_diseases?'<div style="padding:4px 0;grid-column:1/-1;"><span style="font-weight:600;color:#d97706;">Chronic Diseases:</span> '+dqEsc(p.chronic_diseases)+'</div>':''}
        </div>
      </div>`;
    }
  }catch(e){}

  // 0b. Load vital signs from vital_signs_records
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=settings/vital-signs&action=records&visit_id='+visitId));
    const j = await r.json();
    if(j.success){
      // newest value per vital sign
      const by = {};
      j.data.forEach(r => { const k = r.sign_slug || r.sign_name; if(!by[k] || r.recorded_at > by[k].recorded_at) by[k] = r; });
      const find = re => Object.values(by).find(r => re.test((r.sign_slug||'') + ' ' + (r.sign_name||'')));
      const fmt = r => r ? dqEsc(r.value) + (r.unit ? ' ' + dqEsc(r.unit) : '') : '—';
      // BMI is calculated from weight (kg) and height (cm); falls back to a recorded BMI
      const w = parseFloat((find(/weight/i)||{}).value), h = parseFloat((find(/size|height/i)||{}).value);
      const bmi = (w > 0 && h > 0) ? (w / Math.pow(h / 100, 2)).toFixed(1) + ' kg/m²' : (find(/bmi/i) ? fmt(find(/bmi/i)) : '—');
      const latest = Object.values(by).reduce((a, r) => (!a || r.recorded_at > a.recorded_at) ? r : a, null);
      window._dqVitals = {};
      const vr = (l, re) => { const r = find(re); if(r) window._dqVitals[r.id] = r; return [l, fmt(r), r]; };
      const rows = [
        vr('Blood Pressure', /bp|blood pressure/i),
        vr('Pulse / Heart Rate', /hr|heart|pulse/i),
        vr('Respiratory Rate', /resp/i),
        vr('Oxygen Saturation (SpO₂)', /spo2/i),
        vr('Height', /size|height/i),
        ['BMI', bmi],
        vr('Pain Score', /pain/i),
        vr('Blood Glucose', /gluc/i),
        ['Date & Time Taken', latest ? dqEsc(latest.recorded_at) : '—'],
        ['Recorded By (Nurse/Staff)', latest && latest.recorded_by_name ? dqEsc(latest.recorded_by_name) : '—']
      ];
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-heartbeat" style="color:#dc2626;"></i> Vital Signs
          <button onclick="dqEditAllVitals()" style="margin-left:8px;padding:3px 10px;background:${latest ? '#2563eb' : '#dc2626'};color:white;border:none;border-radius:6px;font-size:11px;font-weight:600;cursor:pointer;" title="Saving vital signs here also takes the patient off the nurse queue"><i class="fas ${latest ? 'fa-pen' : 'fa-plus'}"></i> ${latest ? 'Edit all vitals' : 'Record vital signs'}</button>
        </h4>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;">
          ${rows.map(([l, v, rec], ri) => '<div style="background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;padding:8px 12px;"><div style="font-size:11px;color:var(--gray-500);display:flex;justify-content:space-between;">' + l + (rec ? '<i class="fas fa-pen" title="Correct (needs admin approval)" style="cursor:pointer;color:#2563eb;" onclick="dqEditVital(' + rec.id + ')"></i>' : (ri < 8 && l !== 'BMI' ? '<i class="fas fa-plus" title="Fill this vital sign" style="cursor:pointer;color:#059669;" onclick="dqEditAllVitals()"></i>' : '')) + '</div><div style="font-size:14px;font-weight:700;color:var(--gray-900);">' + v + '</div></div>').join('')}
        </div>
      </div>`;
    }
  }catch(e){}

  // 1. Load consultation data (step 1 form)
  try{
    const r = await fetch(getAPIPath(consultAPI+'&action=consultation&visit_id='+visitId));
    const j = await r.json();
    if(j.success && j.data && j.data.length > 0){
      for(const c of j.data){
        html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-stethoscope" style="color:var(--primary-color);"></i> Consultation${c.department_name?' — '+dqEsc(c.department_name):''}
        </h4>
        <div style="background:var(--gray-50);border-radius:6px;padding:12px 14px;border:1px solid var(--gray-200);font-size:13px;">`;
        if(c.chief_complaint) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:var(--gray-600);min-width:140px;display:inline-block;">Chief Complaint:</span> ${dqEsc(c.chief_complaint)}</div>`;
        if(c.history) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:var(--gray-600);min-width:140px;display:inline-block;">History:</span> ${dqEsc(c.history)}</div>`;
        if(c.examination) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:var(--gray-600);min-width:140px;display:inline-block;">Physical Examination:</span> ${dqEsc(c.examination)}</div>`;
        if(c.echographic) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:var(--gray-600);min-width:140px;display:inline-block;">Echographic:</span> ${dqEsc(c.echographic)}</div>`;
        if(c.differential_diagnosis) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:#d97706;min-width:140px;display:inline-block;">Differential Diagnosis:</span> ${dqEsc(c.differential_diagnosis)}</div>`;
        if(c.diagnosis) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:#7c3aed;min-width:140px;display:inline-block;">Final Diagnosis:</span> <strong>${dqEsc(c.diagnosis)}</strong></div>`;
        if(c.treatment_plan) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:#0891b2;min-width:140px;display:inline-block;">Management & Follow Up:</span> ${dqEsc(c.treatment_plan)}</div>`;
        if(c.notes) html += `<div style="padding:5px 0;border-bottom:1px solid var(--gray-100);"><span style="font-weight:600;color:var(--gray-600);min-width:140px;display:inline-block;">Notes:</span> ${dqEsc(c.notes)}</div>`;
        // Show prescription from consultation record (JSON) - External Prescription
        if(c.prescription){
          let rxList=[];
          try{ rxList=JSON.parse(c.prescription); }catch(e){}
          if(rxList.length){
            // Store for printing
            window._extRxItems = rxList.map(rx=>({drug:rx.medication||'',dosage:rx.dosage||'',frequency:rx.frequency||'',duration:rx.duration||'',quantity:''}));
            window._extRxPatient = patientName;
            document.getElementById('btn-print-ext-rx').style.display='inline-block';

            html += `<div style="padding:8px 0;"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
              <span style="font-weight:600;color:#16a34a;"><i class="fas fa-prescription"></i> External Prescription</span>
              <button onclick="printExternalRx()" style="padding:4px 10px;background:#16a34a;color:white;border:none;border-radius:4px;font-size:11px;cursor:pointer;font-weight:500;"><i class="fas fa-print"></i> Print PDF</button>
            </div>
              <table style="width:100%;border-collapse:collapse;font-size:12px;background:white;border-radius:4px;">
                <thead><tr style="background:#f0fdf4;border-bottom:1px solid #bbf7d0;">
                  <th style="padding:5px 8px;text-align:left;color:#166534;">#</th>
                  <th style="padding:5px 8px;text-align:left;color:#166534;">Medication</th>
                  <th style="padding:5px 8px;text-align:left;color:#166534;">Dosage</th>
                  <th style="padding:5px 8px;text-align:left;color:#166534;">Frequency</th>
                  <th style="padding:5px 8px;text-align:left;color:#166534;">Duration</th>
                </tr></thead><tbody>
                ${rxList.map((rx,i)=>`<tr style="border-bottom:1px solid var(--gray-100);">
                  <td style="padding:4px 8px;">${i+1}</td>
                  <td style="padding:4px 8px;font-weight:500;">${dqEsc(rx.medication||'')}</td>
                  <td style="padding:4px 8px;">${dqEsc(rx.dosage||'—')}</td>
                  <td style="padding:4px 8px;">${dqEsc(rx.frequency||'—')}</td>
                  <td style="padding:4px 8px;">${dqEsc(rx.duration||'—')}</td>
                </tr>`).join('')}
              </tbody></table></div>`;
          }
        }
        html += `<div style="font-size:11px;color:var(--gray-400);margin-top:8px;">Date: ${c.created_at||'—'} | Status: <strong>${c.status||'draft'}</strong></div>`;
        html += `</div></div>`;
      }
    } else {
      html += `<div style="margin-bottom:16px;padding:12px;background:#fef3c7;border-radius:6px;font-size:12px;color:#92400e;">
        <i class="fas fa-info-circle"></i> No consultation data recorded yet.
      </div>`;
    }
  } catch(e){}

  // 1b. Final Diagnosis (from consultation data - highlighted)
  try{
    const r2 = await fetch(getAPIPath(consultAPI+'&action=consultation&visit_id='+visitId));
    const j2 = await r2.json();
    if(j2.success && j2.data && j2.data.length > 0){
      const lastC=j2.data[0];
      window._dqDiag = lastC;
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;display:flex;justify-content:space-between;">
          <span><i class="fas fa-diagnoses" style="color:#7c3aed;"></i> Final Diagnosis</span>
          ${lastC.diagnosis ? '<i class="fas fa-pen" title="Correct (needs admin approval)" style="cursor:pointer;color:#2563eb;" onclick="dqEditDiagnosis()"></i>' : ''}
        </h4>
        <div style="background:${lastC.diagnosis?'#f5f3ff':'#fef3c7'};border:1px solid ${lastC.diagnosis?'#ddd6fe':'#fde68a'};border-radius:6px;padding:12px 14px;font-size:14px;font-weight:600;color:${lastC.diagnosis?'#5b21b6':'#92400e'};">
          ${lastC.diagnosis ? dqEsc(lastC.diagnosis) : '<i class="fas fa-clock"></i> Pending — Not yet diagnosed'}
        </div>
      </div>`;
    } else {
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-diagnoses" style="color:#7c3aed;"></i> Final Diagnosis
        </h4>
        <div style="background:#fef3c7;border:1px solid #fde68a;border-radius:6px;padding:12px 14px;font-size:14px;font-weight:600;color:#92400e;">
          <i class="fas fa-clock"></i> Pending — Consultation not started yet
        </div>
      </div>`;
    }
  }catch(e){}

  // 2. Load prescriptions with items (Emergency drugs from internal pharmacy)
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=pharmacy/prescriptions&visit_id='+visitId));
    const j = await r.json();
    if(j.success && j.data && j.data.prescriptions && j.data.prescriptions.length > 0){
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-pills" style="color:#dc2626;"></i> Emergency Drugs
        </h4>`;
      
      for(const rx of j.data.prescriptions){
        html += `<div style="background:var(--gray-50);border-radius:6px;padding:12px 14px;margin-bottom:8px;border:1px solid var(--gray-200);font-size:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
            <span style="font-weight:600;color:var(--primary-color);font-family:monospace;">${dqEsc(rx.prescription_no)}</span>
            <span style="font-size:10px;color:var(--gray-500);">${rx.prescription_date||''}</span>
          </div>`;
        if(rx.diagnosis) html += `<div style="color:var(--gray-600);margin-bottom:8px;"><strong>Diagnosis:</strong> ${dqEsc(rx.diagnosis)}</div>`;
        
        // Load items for this prescription
        try{
          const ir = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=pharmacy/prescriptions&id='+rx.id));
          const ij = await ir.json();
          if(ij.success && ij.data && ij.data.items && ij.data.items.length > 0){
            html += `<table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px;">
              <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
                <th style="padding:5px 8px;text-align:left;font-weight:600;color:var(--gray-600);">Drug</th>
                <th style="padding:5px 8px;text-align:left;font-weight:600;color:var(--gray-600);">Dosage</th>
                <th style="padding:5px 8px;text-align:left;font-weight:600;color:var(--gray-600);">Frequency</th>
                <th style="padding:5px 8px;text-align:left;font-weight:600;color:var(--gray-600);">Duration</th>
                <th style="padding:5px 8px;text-align:left;font-weight:600;color:var(--gray-600);">Qty</th>
                <th style="padding:5px 8px;text-align:center;font-weight:600;color:var(--gray-600);">Dest.</th>
              </tr></thead><tbody>`;
            ij.data.items.forEach(item => {
              const drugName = item.name || item.instructions || item.drug_name || ('Item #'+item.item_id);
              const itemDest = item.destination || 'hospital';
              if(itemDest === 'external') window._extRxItems.push({drug:drugName,dosage:item.dosage||'',frequency:item.frequency||'',duration:item.duration||'',quantity:item.quantity||''});
              const destBadge = itemDest==='external'?'<span style="font-size:9px;padding:1px 5px;background:#fef3c7;border-radius:6px;color:#92400e;">External</span>':'<span style="font-size:9px;padding:1px 5px;background:#dbeafe;border-radius:6px;color:#1e40af;">Hospital</span>';
              html += `<tr style="border-bottom:1px solid var(--gray-100);">
                <td style="padding:5px 8px;font-weight:500;color:var(--gray-900);">${dqEsc(drugName)}</td>
                <td style="padding:5px 8px;color:var(--gray-700);">${dqEsc(item.dosage||'—')}</td>
                <td style="padding:5px 8px;color:var(--gray-700);">${dqEsc(item.frequency||'—')}</td>
                <td style="padding:5px 8px;color:var(--gray-700);">${dqEsc(item.duration||'—')}</td>
                <td style="padding:5px 8px;color:var(--gray-700);">${item.quantity||'—'}</td>
                <td style="padding:5px 8px;text-align:center;">${destBadge}</td>
              </tr>`;
            });
            html += `</tbody></table>`;
          }
        } catch(e){}
        
        html += `</div>`;
      }
      html += `</div>`;
    }
  } catch(e){}

  // 3. Load orders (lab, radiology)
  try{
    const r = await fetch(getAPIPath(consultAPI+'&action=orders&visit_id='+visitId));
    const j = await r.json();
    if(j.success && j.data && j.data.length > 0){
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-flask" style="color:#2563eb;"></i> Medical Orders & Results
        </h4>`;
      window._dqOrders = {};
      j.data.forEach(o => {
        window._dqOrders[o.id] = o;
        const typeIcon = o.order_type === 'radiology' ? 'fa-x-ray' : o.order_type === 'medication' ? 'fa-pills' : 'fa-flask';
        const typeColor = o.order_type === 'radiology' ? '#d97706' : o.order_type === 'medication' ? '#16a34a' : '#2563eb';
        const statusBg = o.status === 'completed' ? '#d1fae5' : '#dbeafe';
        const statusColor = o.status === 'completed' ? '#065f46' : '#1e40af';
        html += `<div style="background:var(--gray-50);border-radius:6px;padding:10px 12px;margin-bottom:6px;border:1px solid var(--gray-200);font-size:12px;">
          <div style="display:flex;gap:10px;align-items:center;">
            <i class="fas ${typeIcon}" style="color:${typeColor};width:16px;"></i>
            <div style="flex:1;">
              <div style="font-weight:600;color:var(--gray-900);">${dqEsc(o.description||o.order_type)}</div>
              ${o.details ? '<div style="color:var(--gray-500);font-size:11px;">'+dqEsc(o.details)+'</div>' : ''}
            </div>
            <span style="font-size:10px;padding:2px 6px;border-radius:8px;background:${statusBg};color:${statusColor};">${dqEsc(o.status||'ordered')}</span>
            ${o.result ? '<i class="fas fa-pen" title="Correct (needs admin approval)" style="cursor:pointer;color:#2563eb;" onclick="dqEditOrder(' + o.id + ')"></i>' : ''}
          </div>`;
        // Parse result - check if structured JSON
        if(o.result){
          let parsed=null;
          try{parsed=JSON.parse(o.result);}catch(e){}
          if(parsed && Array.isArray(parsed) && parsed.length){
            html += `<div style="margin-top:8px;padding:8px 10px;background:white;border:1px solid #bbf7d0;border-radius:6px;">
              <table style="width:100%;border-collapse:collapse;font-size:12px;">
                <thead><tr style="border-bottom:1px solid var(--gray-200);">
                  <th style="padding:4px 8px;text-align:left;font-weight:600;color:#065f46;">Parameter</th>
                  <th style="padding:4px 8px;text-align:center;font-weight:600;color:#065f46;">Result</th>
                  <th style="padding:4px 8px;text-align:center;font-weight:600;color:#065f46;">Unit</th>
                  <th style="padding:4px 8px;text-align:center;font-weight:600;color:#065f46;">Normal Range</th>
                  <th style="padding:4px 8px;text-align:center;font-weight:600;color:#065f46;">Status</th>
                </tr></thead><tbody>`;
            parsed.forEach(r=>{
              const val=parseFloat(r.value);
              const min=r.normal_min!=null?parseFloat(r.normal_min):null;
              const max=r.normal_max!=null?parseFloat(r.normal_max):null;
              let flag='';
              if(!isNaN(val)&&min!=null&&max!=null){
                if(val<min) flag='<span style="color:#dc2626;font-weight:700;">↓ Low</span>';
                else if(val>max) flag='<span style="color:#dc2626;font-weight:700;">↑ High</span>';
                else flag='<span style="color:#059669;font-weight:600;">Normal</span>';
              }
              html+=`<tr style="border-bottom:1px solid var(--gray-100);">
                <td style="padding:4px 8px;font-weight:500;">${dqEsc(r.test_name||'')}</td>
                <td style="padding:4px 8px;text-align:center;font-weight:700;">${dqEsc(r.value||'—')}</td>
                <td style="padding:4px 8px;text-align:center;color:var(--gray-500);">${dqEsc(r.unit||'')}</td>
                <td style="padding:4px 8px;text-align:center;color:var(--gray-500);">${min!=null&&max!=null?min+' - '+max:'—'}</td>
                <td style="padding:4px 8px;text-align:center;">${flag}</td>
              </tr>`;
            });
            html += `</tbody></table></div>`;
          } else if(parsed && typeof parsed === 'object' && !Array.isArray(parsed)){
            html += `<div style="margin-top:8px;padding:8px 10px;background:white;border:1px solid #bbf7d0;border-radius:4px;font-size:12px;color:var(--gray-800);">${dqFmtReport(parsed) || 'No findings recorded'}</div>`;
          } else {
            html += `<div style="margin-top:8px;padding:8px 10px;background:white;border:1px solid #bbf7d0;border-radius:4px;font-size:12px;white-space:pre-wrap;color:var(--gray-800);"><strong style="color:#065f46;">Result:</strong> ${dqEsc(o.result)}</div>`;
          }
        }
        html += `${o.completed_at ? '<div style="font-size:10px;color:var(--gray-400);margin-top:4px;">Completed: '+dqEsc(o.completed_at)+'</div>' : ''}
        </div>`;
      });
      html += `</div>`;
    }
  } catch(e){}

  // 4. Load procedures for this visit
  let dqAllPaid = false;
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/billing&with_items=1&visit_id='+visitId));
    const j = await r.json();
    dqAllPaid = !!(j.success && j.data && j.data.length > 0 && j.data.every(inv => inv.status === 'paid'));
    if(j.success && j.data && j.data.length > 0){
      // This session's invoices
      const money = n => (parseFloat(n)||0).toLocaleString() + ' RWF';
      const stCol = {paid:'#065f46',partial:'#92400e'};
      const stBg2 = {paid:'#d1fae5',partial:'#fef3c7'};
      if(window.canSeeInvoices){
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-file-invoice" style="color:var(--primary-color);"></i> Invoices — this visit (${j.data.length})
        </h4>`;
      j.data.forEach(inv => {
        const s = inv.status || 'unpaid';
        html += `<div style="background:var(--gray-50);border:1px solid var(--gray-200);border-radius:6px;padding:10px 12px;margin-bottom:6px;font-size:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <span style="font-family:monospace;font-weight:600;color:var(--primary-color);">${dqEsc(inv.invoice_no||('#'+inv.id))}</span>
            <span style="font-weight:700;">${money(inv.total)}</span>
            <span style="padding:2px 8px;border-radius:10px;font-size:10px;font-weight:600;background:${stBg2[s]||'#fee2e2'};color:${stCol[s]||'#991b1b'};">${dqEsc(s)}</span>
          </div>
          ${(inv.items||[]).map(it => `<div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--gray-700);"><span>${dqEsc(it.description||'')}${it.quantity>1?' × '+it.quantity:''}</span><span>${money(it.total)}</span></div>`).join('')}
        </div>`;
      });
      html += `</div>`;
      }
      let procedures=[];
      for(const inv of j.data){
        try{
          const ir = {json: async()=>({success:true,data:inv})}; // items came with the list (with_items=1)
          const ij = await ir.json();
          if(ij.success && ij.data && ij.data.items){
            ij.data.items.filter(it=>it.category==='procedure').forEach(it=>{
              procedures.push({description:it.description,total:it.total,quantity:it.quantity});
            });
          }
        }catch(e){}
      }
      if(procedures.length){
        html += `<div style="margin-bottom:16px;">
          <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
            <i class="fas fa-syringe" style="color:#d97706;"></i> Procedures
          </h4>
          <div style="background:var(--gray-50);border-radius:6px;border:1px solid var(--gray-200);overflow:hidden;">
            <table style="width:100%;border-collapse:collapse;font-size:12px;">
              <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
                <th style="padding:8px 10px;text-align:left;font-weight:600;">Procedure</th>
                <th style="padding:8px 10px;text-align:center;font-weight:600;">Qty</th>
              </tr></thead><tbody>`;
        procedures.forEach(p=>{
          html += `<tr style="border-bottom:1px solid var(--gray-100);">
            <td style="padding:6px 10px;font-weight:500;">${dqEsc(p.description||'—')}</td>
            <td style="padding:6px 10px;text-align:center;">${p.quantity||1}</td>
          </tr>`;
        });
        html += `</tbody></table></div></div>`;
      }
    }
  } catch(e){}

  html += dqProcCardHtml(dqAllPaid);

  // If nothing loaded
  if(html.indexOf('Patient Information') === -1 && html.indexOf('Consultation') === -1 && html.indexOf('Prescriptions') === -1 && html.indexOf('Medical Orders') === -1){
    html += `<div style="text-align:center;padding:20px;color:var(--gray-400);font-size:13px;">
      <i class="fas fa-folder-open" style="font-size:32px;display:block;margin-bottom:8px;"></i>
      No details recorded yet for this visit.
    </div>`;
  }

  // Show print external rx button if there are external items
  if(window._extRxItems.length > 0){
    document.getElementById('btn-print-ext-rx').style.display='inline-block';
  }

  // 4b. Documents linked to this visit by URL
  html += '<div id="dq-docs" style="margin-bottom:16px;"></div>';
  setTimeout(()=>dqDocsLoad(visitId, patientId), 0);

  // 5. Load past visits for this patient
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&patient_id='+patientId+'&limit=50'));
    const j = await r.json();
    const allVisits = j.data?.visits || j.data || [];
    const pastVisits = allVisits.filter(v => v.id != visitId);
    if(pastVisits.length){
      html += `<div style="margin-bottom:16px;">
        <h4 style="font-size:13px;font-weight:600;color:var(--gray-700);margin-bottom:8px;border-bottom:1px solid var(--gray-200);padding-bottom:6px;">
          <i class="fas fa-history" style="color:var(--gray-500);"></i> Past Visits (${pastVisits.length})
        </h4>
        <div style="background:var(--gray-50);border-radius:8px;border:1px solid var(--gray-200);overflow:hidden;">
          <table style="width:100%;border-collapse:collapse;font-size:12px;">
            <thead><tr style="background:white;border-bottom:1px solid var(--gray-200);">
              <th style="padding:8px 10px;text-align:left;">Visit No.</th>
              <th style="padding:8px 10px;text-align:left;">Date</th>
              <th style="padding:8px 10px;text-align:center;">Type</th>
              <th style="padding:8px 10px;text-align:center;">Status</th>
              <th style="padding:8px 10px;text-align:center;">Action</th>
            </tr></thead><tbody>`;
      const stColors={open:'#2563eb',in_progress:'#d97706',completed:'#059669',cancelled:'#dc2626'};
      const stBg={open:'#dbeafe',in_progress:'#fef3c7',completed:'#d1fae5',cancelled:'#fee2e2'};
      pastVisits.forEach(v=>{
        const st=v.status||'open';
        html+=`<tr style="border-bottom:1px solid var(--gray-100);">
          <td style="padding:7px 10px;font-family:monospace;color:var(--primary-color);font-weight:600;">${dqEsc(v.visit_no||'')}</td>
          <td style="padding:7px 10px;color:var(--gray-700);">${dqEsc(v.visit_date||'')}</td>
          <td style="padding:7px 10px;text-align:center;">${dqEsc(v.visit_type||'outpatient')}</td>
          <td style="padding:7px 10px;text-align:center;"><span style="padding:2px 8px;border-radius:10px;font-size:10px;font-weight:600;background:${stBg[st]||'#f3f4f6'};color:${stColors[st]||'#555'};">${st}</span></td>
          <td style="padding:7px 10px;text-align:center;">
            <button onclick="dqOpenDetails(${v.id},${patientId},'${dqEsc(v.visit_no||'')}','${dqEsc(patientName)}','')" style="padding:4px 10px;background:var(--primary-color);color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;"><i class="fas fa-eye"></i> View</button>
          </td>
        </tr>`;
      });
      html+=`</tbody></table></div></div>`;
    }
  }catch(e){}

  content.innerHTML = html;
  if(document.getElementById("dq-proc-rows")) dqProcAddRow();
}

// ============ VISIT DOCUMENTS (linked by URL; stored in patient_attachments, type 'document') =====// ============ PREVIOUS VISITS (ported from consultation.php) ============
const vitalsAPI = window.location.origin + _deptBase + '/api.php?endpoint=settings/vital-signs';
let _pvSel = -1;
function pvClose(){ document.getElementById('pv-modal').style.display='none'; }
async function pvOpen(){
  const m=document.getElementById('pv-modal'), cards=document.getElementById('pv-cards'), det=document.getElementById('pv-detail');
  const {patientId, visitId} = dqCurrentPatient || {};
  m.style.display='flex';
  cards.innerHTML='<span style="color:var(--gray-400);font-size:13px;"><i class="fas fa-spinner fa-spin"></i> Loading...</span>'; det.innerHTML='';
  try{
    const j=await (await fetch(consultAPI+'&action=history&patient_id='+patientId)).json();
    const list=(j.data||[]).filter(c=>String(c.visit_id)!==String(visitId));
    window._pvList=list;
    if(!list.length){ cards.innerHTML=''; det.innerHTML='<p style="color:var(--gray-400);text-align:center;">No previous visits for this patient.</p>'; return; }
    cards.innerHTML=list.map((c,i)=>`<div class="pv-card" data-i="${i}" onclick="pvShow(${i})" style="min-width:200px;max-width:240px;padding:10px 14px;border:2px solid var(--gray-200);border-radius:10px;cursor:pointer;background:white;">
      <div style="font-size:12px;font-weight:700;color:var(--primary-color);font-family:monospace;">${dqEsc(c.visit_no||'—')}</div>
      <div style="font-size:12px;color:var(--gray-600);">${dqEsc(String(c.visit_date||c.created_at||'').substring(0,10))} · ${dqEsc(c.department_name||'')}</div>
      <div style="font-size:12px;font-weight:600;color:var(--gray-800);margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${dqEsc(c.diagnosis||'No diagnosis')}</div>
      <div style="font-size:11px;color:var(--gray-500);">${dqEsc(c.doctor_name||'')}</div></div>`).join('');
    pvShow(0);
  }catch(e){ cards.innerHTML=''; det.innerHTML='<p style="color:#dc2626;">Could not load previous visits.</p>'; }
}
// Lab result is plain text or a JSON array of params [{test_name,value,unit,normal_min,normal_max,normal_value}]
function pvLabResult(r){
  let a; try{ a=JSON.parse(r); }catch(e){ a=null; }
  if(!Array.isArray(a)) return '<span style="white-space:pre-wrap;">'+dqEsc(r)+'</span>';
  return a.map(p=>{
    if(!p||typeof p!=='object') return dqEsc(p);
    const ref=p.normal_value||(p.normal_min!==''&&p.normal_min!=null&&p.normal_max!==''&&p.normal_max!=null?p.normal_min+'–'+p.normal_max:'');
    return (p.test_name?'<strong>'+dqEsc(p.test_name)+'</strong>: ':'')+dqEsc(p.value)+(p.unit?' '+dqEsc(p.unit):'')+(ref?' <span style="color:var(--gray-400);">(ref '+dqEsc(ref)+')</span>':'');
  }).join('<br>');
}
async function pvShow(i){
  const c=window._pvList[i], det=document.getElementById('pv-detail');
  _pvSel=i;
  document.querySelectorAll('.pv-card').forEach(el=>el.style.borderColor=el.dataset.i==i?'var(--primary-color)':'var(--gray-200)');
  det.innerHTML='<span style="color:var(--gray-400);"><i class="fas fa-spinner fa-spin"></i> Loading...</span>';
  const vid=c.visit_id, get=u=>fetch(u).then(r=>r.json()).then(r=>r.data||null).catch(()=>null);
  const [cons,vit,ord,lab,img]=await Promise.all([
    get(consultAPI+'&action=consultation&visit_id='+vid), get(vitalsAPI+'&action=records&visit_id='+vid),
    get(consultAPI+'&action=visit_orders_summary&hist=1&visit_id='+vid), get(consultAPI+'&action=lab_results&hist=1&visit_id='+vid),
    get(consultAPI+'&action=imaging_results&hist=1&visit_id='+vid)]);
  if(_pvSel!==i) return; // user switched card meanwhile
  const k=(cons&&cons[0])||{};
  const txt=t=>dqEsc(t).replace(/\n/g,'<br>');
  const sec=(title,body)=>body?`<div style="margin-bottom:16px;"><div style="font-size:12px;font-weight:700;color:var(--gray-500);text-transform:uppercase;margin-bottom:4px;">${title}</div><div style="font-size:13px;color:var(--gray-800);">${body}</div></div>`:'';
  const ul=a=>a.length?'<ul style="margin:0;padding-left:18px;">'+a.map(x=>'<li>'+x+'</li>').join('')+'</ul>':'';
  const strip=t=>String(t||'').replace(/\s*\[[\s\S]*?RWF[\s\S]*?\]/gi,'').replace(/\s*-\s*[\d,]+\s*RWF/gi,'');
  let rx=[]; try{ rx=JSON.parse(k.prescription||'[]'); }catch(e){}
  det.innerHTML=
    `<div style="font-size:13px;color:var(--gray-600);margin-bottom:14px;"><strong>${dqEsc(c.visit_no||'')}</strong> · ${dqEsc(String(c.visit_date||c.created_at||'').substring(0,10))} · ${dqEsc(c.department_name||'')} · Dr. ${dqEsc(c.doctor_name||'—')}</div>`+
    sec('Chief complaints',txt(k.chief_complaint))+sec('Past history',txt(k.history))+sec('Antecedents',txt(k.antecedents))+sec('Complement d’anamnèse',txt(k.complement_anamnese))+sec('Physical examination',txt(k.examination))+sec('Echographic',txt(k.echographic))+
    sec('Vital signs',(Array.isArray(vit)?vit:[]).map(v=>`<span style="display:inline-block;margin:0 14px 4px 0;"><strong>${dqEsc(v.sign_name||'')}</strong>: ${dqEsc(v.value)} ${dqEsc(v.unit||'')}</span>`).join(''))+
    sec('Differential diagnosis',txt(k.differential_diagnosis))+sec('Final diagnosis',txt(k.diagnosis))+
    sec('Lab tests & results',ul((Array.isArray(lab)?lab:[]).map(l=>dqEsc(strip(l.test_name))+(l.result?' — '+pvLabResult(l.result):' <em style="color:var(--gray-400);">(no result)</em>'))))+
    sec('Imaging & results',ul((Array.isArray(img)?img:[]).map(l=>dqEsc(l.imaging_name)+(l.result?' — <span style="white-space:pre-wrap;">'+dqEsc(l.result)+'</span>':' <em style="color:var(--gray-400);">(no result)</em>'))))+
    sec('Procedures',ul(((ord&&ord.procedures)||[]).map(p=>dqEsc(strip(p.procedure_name))+(p.quantity>1?' × '+p.quantity:''))))+
    sec('Medications given in visit',ul(((ord&&ord.pharmacy)||[]).map(p=>dqEsc(p.medication_name)+' — '+dqEsc([p.dosage,p.frequency,p.duration].filter(Boolean).join(', ')))))+
    sec('Discharge prescription',ul((Array.isArray(rx)?rx:[]).map(p=>dqEsc(p.medication)+' — '+dqEsc([p.dosage,p.frequency,p.duration].filter(Boolean).join(', ')))))+
    sec('Management & follow up',txt(k.treatment_plan));
}

async function printExternalRx(){
  let items = window._extRxItems || [];
  let patientName = window._extRxPatient || 'Patient';
  const visitId = window._extRxVisitId || null;
  const visitNo = window._extRxVisitNo || '';

  // 1. Fetch complete rich prescription data if visitId is available
  let rxData = null;
  if(visitId){
    try {
      const rxUrl = window.location.origin + _deptBase + '/api.php?endpoint=patients/visits&action=external_prescription&visit_id=' + encodeURIComponent(visitId);
      const rxRes = await fetch(rxUrl);
      const rxJson = await rxRes.json();
      if(rxJson.success && rxJson.data){
        rxData = rxJson.data;
        if(rxData.items && rxData.items.length) {
          items = rxData.items;
        }
      }
    } catch(e){}
  }

  if(!items.length){ alert('No external prescriptions to print.'); return; }
  
  // 2. Fetch hospital settings for document branding
  let hs = {};
  try{
    const r = await fetch(window.location.origin + _deptBase + '/api.php?endpoint=settings/hospital');
    const j = await r.json();
    if(j.success) hs = j.data || {};
  }catch(e){}
  
  const hospName   = hs.hospital_name || 'BERI CLINIC';
  const docLogo    = hs.doc_logo || hs.logo || '';
  const hLineColor = hs.header_line_color || '#059669';
  const hLineSize  = parseInt(hs.header_line_size) || 2;
  const hTextColor = hs.header_text_color || '#1e293b';
  const hFontSize  = parseInt(hs.header_font_size) || 13;
  const hLeftText  = hs.header_left || hospName;
  const rawDate    = rxData?.prescription_date || rxData?.visit?.visit_date || '';
  const today      = rawDate ? new Date(rawDate).toLocaleDateString() : new Date().toLocaleDateString();
  const hRightText = (hs.header_right || 'Date: {date}').replace('{date}', today).replace('{ref}', rxData?.visit?.visit_no || visitNo || 'RX');
  const fLineColor = hs.footer_line_color || '#059669';
  const fLineSize  = parseInt(hs.footer_line_size) || 2;
  const fTextColor = hs.footer_text_color || '#475569';
  const fFontSize  = parseInt(hs.footer_font_size) || 10;
  const fLeftText  = hs.footer_left || (hs.address || 'Kigali, Rwanda');
  const fRightText = hs.footer_right || ((hs.phone ? 'Tel: ' + hs.phone + ' | ' : '') + 'Email: ' + (hs.email || ''));
  
  // Watermark
  let wmHtml = '';
  if(hs.watermark_enabled === '1'){
    const wmOpacity = (parseInt(hs.watermark_opacity) || 12) / 100;
    const wmRotation = hs.watermark_rotation || '-25';
    if(hs.watermark_type === 'image' && hs.watermark_image){
      wmHtml = `<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(${wmRotation}deg);opacity:${wmOpacity};pointer-events:none;z-index:0;text-align:center;"><img src="${hs.watermark_image}" style="width:280px;max-width:85%;display:block;margin:0 auto;"></div>`;
    } else {
      const wmText = hs.watermark_text || hospName;
      wmHtml = `<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(${wmRotation}deg);opacity:${wmOpacity};pointer-events:none;font-size:${hs.watermark_size||'48'}px;color:${hs.watermark_color||'#94a3b8'};font-weight:700;white-space:nowrap;z-index:0;text-transform:uppercase;letter-spacing:2px;">${dqEsc(wmText)}</div>`;
    }
  }

  // Patient info preparation
  const vInfo = rxData?.visit || {};
  const patName = vInfo.patient_name || rxData?.patient_name || patientName || 'Patient';
  const patNo = (vInfo.patient_no || rxData?.patient_no) ? ` <span style="color:#64748b;font-size:12px;font-weight:normal;">(${dqEsc(vInfo.patient_no || rxData?.patient_no)})</span>` : '';
  let doctorStr = (rxData?.doctor_name || '').trim();
  if(doctorStr.toLowerCase().startsWith('dr.') || doctorStr.toLowerCase().startsWith('dr ')){
    doctorStr = doctorStr.substring(3).trim();
  }
  const deptStr = rxData?.department_name ? dqEsc(rxData.department_name) : '';
  const prescriber = (doctorStr ? 'Dr. ' + dqEsc(doctorStr) : '') + (doctorStr && deptStr ? ' &bull; ' : '') + deptStr;
  const insName = vInfo.insurance_name || rxData?.insurance_name || '';
  const memberNo = vInfo.member_number || rxData?.member_number || '';
  const insHtml = (insName || memberNo) 
    ? `<strong>${dqEsc(insName || 'Covered')}</strong>${memberNo ? ` (Card: <span style="font-family:monospace;">${dqEsc(memberNo)}</span>)` : ''}`
    : `<span>Self-Pay</span>`;

  let ageStr = '';
  const dob = vInfo.date_of_birth || rxData?.date_of_birth || vInfo.dob || rxData?.dob;
  if(dob){
    ageStr = patAge(dob);
  }
  
  // Build items table rows with clean, fixed widths
  const rows = items.map((it, i) => `
    <tr style="border-bottom:1px solid #e2e8f0;background:${i % 2 === 1 ? '#f8fafc' : '#ffffff'};">
      <td style="padding:8px 8px;text-align:center;color:#64748b;border-right:1px solid #e2e8f0;font-size:12px;">${i+1}</td>
      <td style="padding:8px 12px;font-weight:700;color:#0f172a;border-right:1px solid #e2e8f0;font-size:12.5px;">${dqEsc(it.drug || '—')}</td>
      <td style="padding:8px 12px;color:#334155;border-right:1px solid #e2e8f0;font-size:12px;">${dqEsc(it.dosage || '—')}</td>
      <td style="padding:8px 12px;color:#334155;border-right:1px solid #e2e8f0;font-size:12px;">${dqEsc(it.frequency || '—')}</td>
      <td style="padding:8px 12px;color:#334155;border-right:1px solid #e2e8f0;font-size:12px;">${dqEsc(it.duration || '—')}</td>
      <td style="padding:8px 8px;text-align:center;font-weight:600;color:#0f172a;font-size:12px;">${dqEsc(it.quantity || '—')}</td>
    </tr>
  `).join('');
  
  const wrapper = document.createElement('div');
  wrapper.style.position = 'fixed';
  wrapper.style.left = '-9999px';
  wrapper.style.top = '0';
  wrapper.style.width = '750px';
  wrapper.style.background = '#ffffff';
  wrapper.style.zIndex = '-9999';
  
  wrapper.innerHTML = `
    <div id="ext-rx-printable" style="width:750px;min-width:750px;max-width:750px;min-height:1030px;padding:32px 38px;box-sizing:border-box;background:#ffffff;position:relative;overflow:hidden;font-family:'Times New Roman',serif;color:#0f172a;display:flex;flex-direction:column;justify-content:space-between;">
      ${wmHtml}
      <div style="position:relative;z-index:1;display:flex;flex-direction:column;justify-content:space-between;flex:1;min-height:960px;">
        <!-- Top Section -->
        <div>
          <!-- Header -->
          ${letterhead()}
<div style="text-align:right;font-size:${hFontSize}px;color:${hTextColor};margin:4px 0 12px;"><strong>${hRightText}</strong></div>

          <!-- Title -->
          <div style="text-align:center;margin-bottom:18px;">
            <div style="font-size:20px;font-weight:800;letter-spacing:2px;color:#0f172a;text-transform:uppercase;border-bottom:2px solid #0f172a;display:inline-block;padding-bottom:2px;margin-bottom:4px;">EXTERNAL PRESCRIPTION</div>
            <div style="font-size:11.5px;color:#64748b;text-transform:uppercase;letter-spacing:0.8px;font-weight:600;">Dispensing Order for External Pharmacy</div>
          </div>

          <!-- Patient & Visit Meta Table -->
          <table style="width:100%;border-collapse:collapse;margin-bottom:18px;border:1px solid #cbd5e1;background:#f8fafc;font-size:12.5px;">
            <tr>
              <td style="width:52%;padding:10px 14px;vertical-align:top;border-right:1px solid #e2e8f0;line-height:1.7;">
                <div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Patient Name:</span> &nbsp;<strong style="font-size:13.5px;color:#0f172a;">${dqEsc(patName)}</strong>${patNo}</div>
                <div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Visit No:</span> &nbsp;<strong style="font-family:monospace;color:#1e40af;font-size:12px;">${dqEsc(vInfo.visit_no || visitNo || '—')}</strong></div>
                ${(vInfo.gender || rxData?.gender || ageStr) ? `<div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Demographics:</span> &nbsp;${dqEsc(vInfo.gender || rxData?.gender || '—')}${ageStr ? ' &bull; ' + ageStr : ''}</div>` : ''}
                <div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Coverage:</span> &nbsp;${insHtml}</div>
              </td>
              <td style="width:48%;padding:10px 14px;vertical-align:top;line-height:1.7;">
                <div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Prescription Date:</span> &nbsp;<strong>${today}</strong></div>
                ${prescriber ? `<div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Prescribed By:</span> &nbsp;<strong>${prescriber}</strong></div>` : ''}
                ${rxData?.diagnosis ? `<div><span style="color:#64748b;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Diagnosis:</span> &nbsp;${dqEsc(rxData.diagnosis)}</div>` : ''}
              </td>
            </tr>
          </table>

          <!-- Prescription Items Table -->
          <table style="width:100%;border-collapse:collapse;margin-bottom:18px;font-size:12.5px;border:1px solid #cbd5e1;">
            <thead>
              <tr style="background:#f1f5f9;border-bottom:2px solid #94a3b8;">
                <th style="padding:8px 8px;text-align:center;width:35px;font-weight:700;color:#0f172a;border-right:1px solid #cbd5e1;">#</th>
                <th style="padding:8px 12px;text-align:left;width:36%;font-weight:700;color:#0f172a;border-right:1px solid #cbd5e1;">Medication / Drug</th>
                <th style="padding:8px 12px;text-align:left;width:20%;font-weight:700;color:#0f172a;border-right:1px solid #cbd5e1;">Dosage / Strength</th>
                <th style="padding:8px 12px;text-align:left;width:20%;font-weight:700;color:#0f172a;border-right:1px solid #cbd5e1;">Frequency</th>
                <th style="padding:8px 12px;text-align:left;width:15%;font-weight:700;color:#0f172a;border-right:1px solid #cbd5e1;">Duration</th>
                <th style="padding:8px 8px;text-align:center;width:9%;font-weight:700;color:#0f172a;">Qty</th>
              </tr>
            </thead>
            <tbody>${rows}</tbody>
          </table>

          ${rxData?.notes ? `
          <div style="font-size:12px;margin-bottom:18px;padding:8px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:4px;line-height:1.5;">
            <strong style="color:#92400e;">Instructions / Notes:</strong> <span style="color:#78350f;">${dqEsc(rxData.notes)}</span>
          </div>` : ''}
        </div>

        <!-- Bottom Section (Signatures & Footer anchored to bottom) -->
        <div style="page-break-inside:avoid;">
          <!-- Signatures Block -->
          <table style="width:100%;border-collapse:collapse;margin-top:16px;margin-bottom:20px;page-break-inside:avoid;">
            <tr>
              <td style="width:50%;vertical-align:bottom;text-align:left;padding-right:20px;">
                <div style="font-size:11.5px;font-weight:700;color:#334155;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:4px;">Prescribing Physician:</div>
                 ${window._departmentSignature ? '<img src="'+window._departmentSignature+'" style="max-height:30px;max-width:190px;display:block;margin-bottom:2px;">' : '<div style="width:210px;border-bottom:1.5px dashed #475569;height:32px;margin-bottom:4px;"></div>'}
                <div style="font-size:12px;font-weight:700;color:#0f172a;">${doctorStr ? 'Dr. ' + dqEsc(doctorStr) : "Doctor's Signature &amp; Stamp"}</div>
                <div style="font-size:11px;color:#64748b;margin-top:2px;">Date: ${today}</div>
              </td>
              <td style="width:50%;vertical-align:bottom;text-align:right;padding-left:20px;">
                <div style="display:inline-block;text-align:left;">
                  <div style="font-size:11.5px;font-weight:700;color:#334155;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:4px;">Dispensing Pharmacist:</div>
                   ${window._departmentStamp ? '<img src="'+window._departmentStamp+'" style="max-height:42px;max-width:90px;display:block;margin-bottom:2px;">' : '<div style="width:210px;border-bottom:1.5px dashed #475569;height:32px;margin-bottom:4px;"></div>'}
                  <div style="font-size:12px;font-weight:700;color:#0f172a;">Signature &amp; Stamp</div>
                  <div style="font-size:11px;color:#64748b;margin-top:2px;">Dispensed Date: ___________________</div>
                </div>
              </td>
            </tr>
          </table>

          <!-- Footer -->
          <table style="width:100%;border-collapse:collapse;border-top:${fLineSize}px solid ${fLineColor};margin-top:10px;padding-top:8px;font-size:${fFontSize}px;color:${fTextColor};line-height:1.4;page-break-inside:avoid;">
            <tr>
              <td style="text-align:left;vertical-align:middle;width:60%;padding-top:6px;">
                ${fLeftText}
              </td>
              <td style="text-align:right;vertical-align:middle;width:40%;white-space:nowrap;padding-top:6px;">
                ${fRightText}
              </td>
            </tr>
          </table>
        </div>
      </div>
    </div>`;

  document.body.appendChild(wrapper);

  const cleanPatientName = patName.replace(/[^a-zA-Z0-9 ]/g, '').replace(/\s+/g,'_');
  const vNoStr = (vInfo.visit_no || visitNo || '').replace(/[^a-zA-Z0-9\-]/g, '_');
  const filename = 'External_Prescription_' + cleanPatientName + (vNoStr ? '_' + vNoStr : '') + '.pdf';

  const opt = {
    margin: [8, 10, 8, 10], // mm
    filename: filename,
    image: {type:'jpeg',quality:0.98},
    html2canvas: {
      scale: 2,
      useCORS: true,
      logging: false,
      width: 750,
      windowWidth: 750
    },
    jsPDF: {unit:'mm',format:'a4',orientation:'portrait'},
    pagebreak: { mode: ['avoid-all', 'css', 'legacy'] }
  };

  html2pdf().set(opt).from(wrapper.firstElementChild).save().then(()=>{
    if(wrapper.parentNode) wrapper.parentNode.removeChild(wrapper);
  }).catch(err=>{
    console.error('PDF error:', err);
    if(wrapper.parentNode) wrapper.parentNode.removeChild(wrapper);
  });
}

function dqQuickAction(visitId, patientId, visitNo, patientName, queueNo, action){
  dqCurrentVisitId = visitId;
  dqCurrentPatient = {visitId, patientId, visitNo, patientName, queueNo};
  
  if(action === 'prescription'){
    rxOpenModal();
  } else if(action === 'lab'){
    showLabModal('lab');
  } else if(action === 'radiology'){
    showLabModal('radiology');
  } else if(action === 'referral'){
    showModal('referral');
  } else if(action === 'admission'){
    showModal('admission');
  }
}

// ============================================================
// LAB/RADIOLOGY ORDER SYSTEM
// ============================================================
let labServices = [];

async function labLoadServices(){
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/billing&action=services&priced=1&category=lab,radiology&visit_id='+dqCurrentVisitId));
    const j = await r.json();
    if(j.success && j.data) labServices = j.data;
  } catch(e){ console.error('Failed to load lab services:', e); }
}

async function showLabModal(type){
  if(!dqCurrentPatient) return alert('Select a patient first.');
  document.getElementById('mo-lab-type').value = type;
  document.getElementById('modal-labOrder-title').innerHTML = 
    type === 'lab' ? '<i class="fas fa-flask" style="color:#2563eb;"></i> Lab Test Order' : '<i class="fas fa-x-ray" style="color:#d97706;"></i> Radiology Order';
  document.getElementById('lab-patient-info').textContent = dqCurrentPatient.patientName + ' (' + dqCurrentPatient.visitNo + ')';
  
  // Get insurance info from visit
  window._labInsCopay = 100;
  window._labInsId = null;
  try{
    const vr = await fetch(getAPIPath(visitsAPI+'&id='+dqCurrentVisitId));
    const vj = await vr.json();
    if(vj.success && vj.data && (vj.data.company_id || vj.data.insurance_id) && (vj.data.payment_type==='insurance'||vj.data.payment_type==='mixed')){
      window._labInsId = vj.data.company_id || vj.data.insurance_id;
      window._labInsCopay = parseFloat(vj.data.copayment_percentage) || 100;
      document.getElementById('lab-ins-toggle').style.display = 'block';
      document.getElementById('lab-apply-insurance').checked = true;
      // Fetch services with patient's agreed insurance prices
      try{
        const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/billing&action=services&priced=1&category=lab,radiology&visit_id='+dqCurrentVisitId+'&insurance_id='+window._labInsId));
        const j = await r.json();
        if(j.success && j.data) labServices = j.data;
      }catch(e){}
    } else {
      document.getElementById('lab-ins-toggle').style.display = 'none';
      document.getElementById('lab-apply-insurance').checked = false;
      await labLoadServices();
    }
  }catch(e){}
  
  labLoadTests();
  showModal('labOrder');
}

function labLoadTests(){
  const type = document.getElementById('mo-lab-type').value;
  const container = document.getElementById('lab-tests-list');
  const labSpecialities = ['bacteriology','biochemistry','hematology','immuno-serology','parasitology','molecular','anatomical pathology','blood transfusion','laboratory'];
  const filtered = labServices.filter(s => {
    const cat = (s.category||'').toLowerCase();
    if(type === 'lab') return labSpecialities.some(ls => cat.includes(ls));
    if(type === 'radiology') return cat.includes('imaging');
    return cat.includes(type);
  });
  
  if(!filtered.length){
    container.innerHTML = '<div style="padding:20px;text-align:center;color:var(--gray-400);font-size:12px;">No tests available for this category.</div>';
    return;
  }
  
  container.innerHTML = filtered.map(s => `
    <label style="display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid var(--gray-50);cursor:pointer;" onmouseover="this.style.background='var(--gray-50)'" onmouseout="this.style.background='white'">
      <input type="checkbox" class="lab-test-check" value="${s.id}" data-name="${dqEsc(s.name)}" data-price="${s.unit_price||0}" onchange="labUpdateSummary()" style="accent-color:var(--primary-color);cursor:pointer;">
      <div style="flex:1;">
        <div style="font-size:13px;font-weight:500;color:var(--gray-900);">${dqEsc(s.name)}</div>
        <div style="font-size:11px;color:var(--gray-500);">${dqEsc(s.code||'')}</div>
      </div>
      <span class="px" style="font-size:13px;font-weight:600;color:#16a34a;">${parseFloat(s.unit_price||0).toLocaleString()} RWF</span>
    </label>
  `).join('');
}

function labUpdateSummary(){
  const checks = document.querySelectorAll('.lab-test-check:checked');
  const summaryDiv = document.getElementById('lab-selected-summary');
  const listDiv = document.getElementById('lab-selected-list');
  const insCheck = document.getElementById('lab-apply-insurance');
  const insInfo = document.getElementById('lab-ins-info');
  
  if(!checks.length){
    summaryDiv.style.display = 'none';
    insInfo.style.display = 'none';
    return;
  }
  
  let total = 0;
  let items = [];
  checks.forEach(cb => {
    const name = cb.getAttribute('data-name');
    const price = parseFloat(cb.getAttribute('data-price'));
    total += price;
    items.push(name + (window.canSeePrices ? ' (' + price.toLocaleString() + ')' : ''));
  });
  
  listDiv.innerHTML = items.map(i => '• ' + i).join('<br>');
  
  if(insCheck.checked && window._labInsCopay < 100){
    const copay = window._labInsCopay || 15;
    const coverage = 100 - copay;
    const insAmount = Math.round(total * coverage / 100);
    const patientAmount = total - insAmount;
    document.getElementById('lab-total-price').textContent = total.toLocaleString() + ' RWF';
    insInfo.style.display = 'block';
    insInfo.innerHTML = 'Insurance covers '+coverage+'%: <strong>'+insAmount.toLocaleString()+'</strong> | Patient pays '+copay+'%: <strong>'+patientAmount.toLocaleString()+' RWF</strong>';
  } else {
    document.getElementById('lab-total-price').textContent = total.toLocaleString() + ' RWF';
    insInfo.style.display = 'none';
  }
  summaryDiv.style.display = 'block';
}

async function labSubmitOrder(){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('No patient selected.');
  
  const checks = document.querySelectorAll('.lab-test-check:checked');
  if(!checks.length) return alert('Please select at least one test.');
  
  const type = document.getElementById('mo-lab-type').value;
  const notes = document.getElementById('mo-lab-details').value.trim();
  
  const selectedTests = [];
  checks.forEach(cb => {
    selectedTests.push({
      service_id: parseInt(cb.value),
      name: cb.getAttribute('data-name'),
      price: parseFloat(cb.getAttribute('data-price'))
    });
  });
  
  try{
    const applyIns = document.getElementById('lab-apply-insurance')?.checked && window._labInsCopay < 100;
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=patients/billing&action=lab_order'), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        visit_id: dqCurrentVisitId,
        patient_id: dqCurrentPatient.patientId,
        order_type: type,
        notes: notes,
        tests: selectedTests,
        ordered_by: loggedUserId,
        insurance_id: applyIns ? window._labInsId : null,
        copayment_percentage: applyIns ? window._labInsCopay : 100
      })
    });
    const j = await r.json();
    if(j.success){
      hideModal('labOrder');
      alert('✓ '+type.charAt(0).toUpperCase()+type.slice(1)+' order sent! Invoice: '+(j.data?.invoice_no||'Created'));
      loadOrders(dqCurrentVisitId);
      // Reset
      document.querySelectorAll('.lab-test-check:checked').forEach(cb => cb.checked = false);
      labUpdateSummary();
      document.getElementById('mo-lab-details').value = '';
    } else {
      alert('Error: '+j.message);
    }
  } catch(e){ alert('Failed: '+e.message); }
}

// ============================================================
// 1. QUEUE MANAGEMENT
// ============================================================
// View switching. The Patient Board shows Waiting, In Consultation, Completed today and Lab Results one under the other; a tab scrolls to its list.
// Completed, closed-visit results and
// My Referrals open the full history lists below. Old tab names still work: labpending / results = lab.
let dqHistory = '';   // '' = on the board, else the history list shown
function dqSwitchTab(tab){
  tab = {labpending:'lab', results:'lab'}[tab] || tab;
  const onBoard = ['board','waiting','consulting','done','lab'].includes(tab);
  ['board','waiting','consulting','labpending','results','completed','referrals'].forEach(p => {
    const el = document.getElementById('dq-panel-'+p); if(el) el.style.display = 'none';
  });
  const state = document.getElementById('dq-results-state');
  dqHistory = onBoard ? '' : tab;
  document.getElementById('dq-day-bar').style.display = onBoard ? '' : 'none';   // the other lists have their own dates
  if(onBoard){
    document.getElementById('dq-panel-board').style.display = 'block';
    if(state && state.value !== 'open'){ state.value = 'open'; dqLoadResults(); } // the board shows results of open visits
    dqRenderBoard();
    if(tab !== 'board'){ // jump to that list
      dqBoardStage = tab;
      const card = document.getElementById({waiting:'dq-col-waiting', consulting:'dq-col-consult', done:'dq-col-done', lab:'dq-col-lab'}[tab]);
      if(card) card.scrollIntoView({behavior:'smooth', block:'start'});
    }
  } else if(tab === 'closedresults'){
    document.getElementById('dq-panel-results').style.display = 'block';
    if(state) state.value = 'closed';
    dqLoadResults();
  } else if(tab === 'completed'){
    document.getElementById('dq-panel-completed').style.display = 'block';
    dqLoadCompleted();
  } else if(tab === 'referrals'){
    document.getElementById('dq-panel-referrals').style.display = 'block';
    dqLoadReferrals();
  }
  dqMarkTabs();
}
function dqMarkTabs(){
  const cur = dqHistory === 'completed' ? 'done' : (dqHistory || dqBoardStage);
  document.querySelectorAll('#dq-stage button').forEach(b => b.classList.toggle('on', b.dataset.s === cur));
}
// all lists are on the page, one under the other; a tab scrolls to its list
function dqStage(s){ dqSwitchTab(s); }
const dqToday = () => new Date(Date.now() - new Date().getTimezoneOffset()*60000).toISOString().slice(0,10);
const dqDayShown = () => document.getElementById('dq-waiting-date-from')?.value || dqToday();
const dqDayToShown = () => document.getElementById('dq-waiting-date-to')?.value || dqDayShown();
const dqRangeDays = () => Math.round((Date.parse(dqDayToShown()) - Date.parse(dqDayShown())) / 86400000) + 1;
// from / to = YYYY-MM-DD; no from (Today button) = today; no to = that single day
function dqSetDay(from, to){
  from = from || dqToday(); to = to || from;
  ['dq-waiting-date-from', 'dq-day'].forEach(id => document.getElementById(id).value = from);
  ['dq-waiting-date-to', 'dq-day-to'].forEach(id => document.getElementById(id).value = to);
  dqLoad();
}
// From or To was changed: a cleared date takes the other one, and From after To moves the other date along
function dqPickRange(changed){
  let from = document.getElementById('dq-day').value, to = document.getElementById('dq-day-to').value;
  from = from || to; to = to || from;
  if(from > to){ if(changed === 'from') to = from; else from = to; }
  dqSetDay(from, to);
}
// arrows: move by the length of the period shown (1 day, 7 days...)
function dqMoveDay(n){
  const step = n * dqRangeDays();
  const move = s => { const d = new Date(s + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + step); return d.toISOString().slice(0,10); };
  dqSetDay(move(dqDayShown()), move(dqDayToShown()));
}

// ============================================================
// PATIENT BOARD — same data as before: department_queue (waiting, in consultation, done today),
// lab_pending and lab_results (open visits). Rows show only what the doctor needs to pick a patient.
// ============================================================
const dqBoardData = {waiting:[], consult:[], current:null, lab:[], res:[]};
let dqBoardStage = 'waiting', dqBoardShown = {w:[], c:[], d:[], l:[]};
let dqDoneQ = '', _dqSearchT;   // dqDoneQ = search the Completed list was last loaded with (lowercase)
// each card has its own search. Typing filters that card at once; the Completed search is also sent to the
// server (after a pause) so it looks through every date.
function dqBoardSearch(el){
  dqRenderBoard();
  if(el && el.id === 'dq-s-d'){ clearTimeout(_dqSearchT); _dqSearchT = setTimeout(dqLoad, 400); }
}
const dqTerm = id => (document.getElementById(id)?.value || '').toLowerCase().trim();
// Waiting card: '' = all, 'pending' = vital signs not recorded yet, 'done' = vital signs recorded (remembered on this computer)
let dqVitalsFilter = localStorage.getItem('dq_vitals_filter') || '';
function dqSetVitalsFilter(f){ dqVitalsFilter = f; localStorage.setItem('dq_vitals_filter', f); dqRenderBoard(); }
function dqRenderBoard(){
  const tbW = document.getElementById('dq-board-tbody-w'), tbC = document.getElementById('dq-board-tbody');
  if(!tbW || !tbC) return;
  const tw = dqTerm('dq-s-w'), tc = dqTerm('dq-s-c'), td = dqTerm('dq-s-d'), tl = dqTerm('dq-s-l');
  const matcher = term => (...f) => !term || f.join(' ').toLowerCase().includes(term);
  const inDept = v => !dqDept || String(v.department_id || '') === dqDept;   // department filter, as before (lab lists come per department already)
  // By default every list shows the patients of the chosen dates (visit date from From to To, today unless changed).
  // A card's search looks through every date: waiting, in consultation and lab lists hold all active visits,
  // and Completed is searched by the server over all dates (done_q, see dqLoad).
  const day = dqDayShown(), dayTo = dqDayToShown(), isRange = day !== dayTo, isToday = !isRange && day === dqToday();
  const longDate = (s, o) => new Date(s + 'T00:00:00').toLocaleDateString('en-GB', {day:'numeric', month:'long', year:'numeric', ...o}), dmy = s => s.split('-').reverse().join('/');
  const dayText = isRange ? longDate(day) + ' – ' + longDate(dayTo) : longDate(day, {weekday:'long'}), period = isRange ? 'in this period' : 'of this day';
  document.getElementById('dq-day-label').textContent = (isToday ? 'Today, ' : '') + dayText;
  document.getElementById('dq-day-today').style.display = isToday ? 'none' : '';
  const onDay = term => v => { if(term) return true; const d = String(v.visit_date || v.created_at || '').slice(0,10); return d >= day && d <= dayTo; };
  const W = dqBoardData.waiting.filter(v => inDept(v) && onDay(tw)(v)), C = dqBoardData.consult.filter(v => inDept(v) && onDay(tc)(v)), D = (dqDoneToday || []).filter(inDept);
  const L = dqBoardData.res.map(v => ({v, ready:true})).concat(dqBoardData.lab.map(v => ({v, ready:false}))).filter(r => onDay(tl)(r.v));
  const doneLabel = document.getElementById('dq-col-done-label'); if(doneLabel) doneLabel.textContent = td ? 'Completed (all dates)' : isToday ? 'Completed Today' : isRange ? 'Completed ' + dmy(day) + ' – ' + dmy(dayTo) : 'Completed on ' + dmy(day);

  // count cards and tabs
  const set = (id, n) => { const el = document.getElementById(id); if(el) el.textContent = n; };
  set('dq-lab-card', dqBoardData.lab.length);
  set('dq-tab-lab-count', L.length);
  set('dq-today-card', new Set(W.concat(C).map(v => +v.id).concat(D.map(v => +(v.visit_id || v.id)))).size);
  set('dq-bc-total', W.length + C.length);

  const wAll = W.filter(v => matcher(tw)(v.patient_name, v.patient_no, v.visit_no, v.chief_complaint, v.department_name, v.company_name, v.phone));
  // Vital signs: pending (nurse not finished) / done; the filter buttons in the Waiting card choose which to show
  const hasVitals = v => parseInt(v.vitals_count) > 0;
  set('dq-vf-all', wAll.length); set('dq-vf-pending', wAll.filter(v => !hasVitals(v)).length); set('dq-vf-done', wAll.filter(hasVitals).length);
  document.querySelectorAll('#dq-vf button').forEach(b => { const on = b.dataset.vf === dqVitalsFilter; b.style.background = on ? 'white' : 'transparent'; b.style.color = on ? 'var(--gray-900)' : 'white'; });
  const w = wAll.filter(v => !dqVitalsFilter || (dqVitalsFilter === 'done') === hasVitals(v));
  const c = C.filter(v => matcher(tc)(v.patient_name, v.patient_no, v.visit_no, v.doctor_name, v.department_name, v.company_name, v.phone));
  // Completed already searched by the server for this term: keep its hits (it also matches phone, reason...)
  const d = td && dqDoneQ === td ? D : D.filter(v => matcher(td)(v.patient_name, v.patient_no, v.visit_no, v.doctor_name, v.diagnosis, v.department_name, v.patient_phone, v.chief_complaint));
  const l = L.filter(r => matcher(tl)(r.v.patient_name, r.v.patient_no, r.v.visit_no, r.v.tests, r.v.department_name));
  dqBoardShown = {w, c, d, l};
  set('dq-col-waiting-n', w.length); set('dq-col-consult-n', c.length); set('dq-col-done-n', d.length); set('dq-col-lab-n', l.length);
  // tab counts = what each list shows
  set('dq-tab-waiting-count', w.length); set('dq-tab-consult-count', c.length); set('dq-tab-completed-count', d.length); set('dq-tab-lab-count', l.length);

  // the four lists one under the other, every row (scroll down for more)
  document.getElementById('dq-lab-closed-link').style.display = 'block';
  const max = Infinity;

  const q = s => dqEsc(s || '').replace(/'/g, "\\'");
  const empty = (msg, term) => `<tr><td colspan="5" style="padding:34px;text-align:center;color:var(--gray-400);">${term ? 'No patient matches.' : msg}</td></tr>`;
  const no = i => `<td style="color:var(--gray-700);">${i+1}</td>`;
  const name = v => `<td style="font-weight:600;color:var(--gray-900);">${dqEsc(v.patient_name || 'Unknown')}</td>`;

  const vitalsTag = v => hasVitals(v)
    ? '<div><span class="pb-tag" style="background:#d1fae5;color:#065f46;font-size:11px;padding:2px 8px;margin-top:3px;"><i class="fas fa-heartbeat"></i> Vitals done</span></div>'
    : '<div><span class="pb-tag" style="background:#fef3c7;color:#92400e;font-size:11px;padding:2px 8px;margin-top:3px;"><i class="fas fa-hourglass-half"></i> Vitals pending</span></div>';
  tbW.innerHTML = w.length ? w.slice(0, max).map((v, i) => `<tr style="${hasVitals(v) ? '' : 'background:#fffbeb;'}">${no(i)}<td style="font-weight:600;color:var(--gray-900);">${dqEsc(v.patient_name || 'Unknown')}${vitalsTag(v)}</td>
      <td class="vno">${dqEsc(v.visit_no || '')}</td>
      <td style="color:var(--gray-700);">${dqEsc(v.chief_complaint || v.department_name || '—')}</td>
      <td style="text-align:center;"><button class="pb-act" style="background:var(--primary-color);color:white;" onclick="dqStartConsult(${v.id},${v.patient_id},${v.department_id||0})"><i class="fas fa-stethoscope"></i> Consult</button></td>
    </tr>`).join('') : (wAll.length && dqVitalsFilter) // patients there, but hidden by the Vitals pending / done filter (remembered in this browser)
      ? `<tr><td colspan="5" style="padding:34px;text-align:center;color:#92400e;background:#fffbeb;"><i class="fas fa-filter"></i> ${wAll.length} waiting patient${wAll.length>1?'s are':' is'} hidden by the <strong>${dqVitalsFilter==='done'?'Vitals done':'Vitals pending'}</strong> filter. <button type="button" onclick="dqSetVitalsFilter('')" style="margin-left:8px;padding:4px 12px;border:none;border-radius:6px;background:#2563eb;color:white;font-weight:600;cursor:pointer;">Show all</button></td></tr>`
      : empty(isToday ? 'No patients waiting. All clear!' : 'No patient ' + period + ' is waiting.', tw);

  tbC.innerHTML = c.length ? c.slice(0, max).map((v, i) => {
    const cur = (dqBoardData.current && +v.id === +dqBoardData.current.id) || v.consultation_status === 'now_serving';
    const url = dqConsultUrl(v.id, v.patient_id, v.department_id || 0);
    return `<tr style="${cur ? 'background:#f0fdf4;' : ''}">${no(i)}${name(v)}
      <td><a class="vno" href="${url}" title="Continue consultation">${dqEsc(v.visit_no || '')}</a></td>
      <td style="color:var(--gray-700);">${dqEsc(v.doctor_name || '—')}</td>
      <td style="text-align:center;white-space:nowrap;">
        <button class="pb-act" style="background:#6b21a8;color:white;margin-right:4px;" title="View details" onclick="dqOpenDetails(${v.id},${v.patient_id},'${q(v.visit_no)}','${q(v.patient_name)}','${q(v.queue_no)}',${v.department_id||0})"><i class="fas fa-eye"></i></button>
        <button class="pb-act" style="background:#16a34a;color:white;" title="Continue the consultation (services not finished yet)" onclick="window.location.href='${url}'"><i class="fas fa-clipboard-list"></i> Continue</button>${window.DSW ? DSW.btn(v.id, 'dqLoad') : ''}</td>
    </tr>`;
  }).join('') : empty(isToday ? 'No patient in consultation.' : 'No patient ' + period + ' is in consultation.', tc);

  // one row per completed consultation, newest first (server: done_flat) — a patient who came several times has a row per visit
  document.getElementById('dq-board-tbody-d').innerHTML = d.length ? d.slice(0, max).map((v, i) => {
    const vid = v.visit_id || v.id;
    const at = v.done_at ? new Date(String(v.done_at).replace(' ','T')).toLocaleString('en-GB', {day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit'}).replace(',', '') : '—';
    // Close Visit (Visit Closure rules) while the visit is open; Reopen = reopen the consultation, or for a closed
    // visit reopen it / request it (Approvals > Visit Requests), the same buttons as the Completed history list
    const actions = v.closed_at
      ? `<span class="pb-tag" style="background:#f3f4f6;color:#6b7280;" title="Visit closed ${dqEsc(v.closed_at)}"><i class="fas fa-lock"></i> Closed</span> ${dqReopenVisitBtn(v, vid)}`
      : (DQ_CAN_CLOSE ? (parseInt(v.unpaid_count) > 0
          // not paid yet: the button stays disabled until every invoice of the visit is paid
          ? `<button class="pb-act" disabled style="background:#e5e7eb;color:#9ca3af;cursor:not-allowed;" title="Waiting for payment: ${parseInt(v.unpaid_count)} invoice(s) not paid. The visit can be closed once the patient has paid."><i class="fas fa-lock"></i> Close Visit</button> `
          : `<button class="pb-act" style="background:#16a34a;color:white;" onclick="dqCloseVisit(${vid},'${q(v.visit_no)}','${q(v.patient_name)}')" title="Close the visit: nothing more can be added"><i class="fas fa-check"></i> Close Visit</button> `) : '')
        + dqReopenConsultBtn(vid, v.patient_id, v.patient_name, v.department_id, true);
    return `<tr>${no(i)}${name(v)}
      <td class="vno">${dqEsc(v.visit_no || '')}</td>
      <td style="color:var(--gray-700);white-space:nowrap;">${dqEsc(at)}</td>
      <td style="text-align:center;white-space:nowrap;"><button class="pb-act" style="background:var(--gray-100);color:var(--gray-800);" onclick="dqOpenDetails(${vid},${v.patient_id},'${q(v.visit_no)}','${q(v.patient_name)}','',${v.department_id||0})"><i class="fas fa-eye"></i> View</button> ${actions}${window.DSW ? DSW.btn(vid, 'dqLoad') : ''}</td>
    </tr>`;
  }).join('') : empty(isToday ? 'No visit completed today.' : isRange ? 'No visit completed in this period.' : 'No visit completed on this day.', td);

  document.getElementById('dq-board-tbody-l').innerHTML = l.length ? l.slice(0, max).map((r, i) => {
    const v = r.v;
    const open = r.ready ? `consultation.php?visit_id=${v.id}&patient_id=${v.patient_id}` : `consultation.php?visit_id=${v.id}&patient_id=${v.patient_id}&department_id=${v.department_id||0}`;
    return `<tr>${no(i)}${name(v)}
      <td title="${dqEsc(v.tests || '')}" style="color:var(--gray-700);max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${dqEsc(v.tests || '—')}</td>
      <td>${r.ready ? `<span class="pb-tag" style="background:#dcfce7;color:#15803d;">${parseInt(v.result_count)} ready</span>` : `<span class="pb-tag" style="background:#fef3c7;color:#92400e;">${parseInt(v.pending_count)} pending</span>`}</td>
      <td style="text-align:center;"><button class="pb-tag" style="cursor:pointer;background:white;${r.ready ? 'border:1px solid #93c5fd;color:#1d4ed8;' : 'border:1px solid var(--gray-200);color:var(--gray-500);'}" onclick="window.location.href='${open}'" title="Open the consultation">${r.ready ? 'Available' : 'Pending'}</button></td>
    </tr>`;
  }).join('') : empty('No lab results.', tl);

  dqMarkTabs();
}

// "Close Visit" (Completed card): the Visit Closure rules (unpaid bill, patient in a bed, unfinished orders) are checked by the server
async function dqCloseVisit(id, visitNo, patientName, confirmPending){
  if(!confirmPending && !confirm('Close visit ' + visitNo + ' for ' + patientName + '?\n\nThe visit is locked: nobody can add or change anything in it. Only an administrator can reopen it.')) return;
  try{
    const r = await fetch(wfAPI + 'closure_close', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({visit_id:id, confirm_pending:!!confirmPending})});
    const j = await r.json();
    if(!j.success){
      if(j.code === 'confirm_pending'){ if(confirm(j.message)) dqCloseVisit(id, visitNo, patientName, true); return; }
      alert(j.message || 'Could not close the visit'); return;
    }
    dqLoad();
  }catch(e){ alert('Error: ' + e.message); }
}


// Excel: the four lists as shown (search applied), one sheet each
function dqBoardExcel(){
  const s = dqBoardShown;
  if(!s.w.length && !s.c.length && !s.d.length && !s.l.length) return alert('Nothing to export.');
  const pay = v => (v.payment_type === 'insurance' || v.payment_type === 'mixed') && v.company_name ? v.company_name + ' (' + (v.copayment_percentage ?? 15) + '% Copay)' : (v.payment_type ? 'Self-Pay' : '');
  const sheet = (head, rows) => XLSX.utils.aoa_to_sheet([head].concat(rows.map(r => r.map(x => x ?? ''))));
  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, sheet(['#','Patient','Patient No','Visit No','Reason','Payment','Department','Vitals'],
    s.w.map((v,i) => [i+1, v.patient_name, v.patient_no, v.visit_no, v.chief_complaint, pay(v), v.department_name, parseInt(v.vitals_count) ? 'Recorded' : 'None'])), 'Waiting');
  XLSX.utils.book_append_sheet(wb, sheet(['#','Patient','Patient No','Visit No','With','Payment','Department'],
    s.c.map((v,i) => [i+1, v.patient_name, v.patient_no, v.visit_no, v.doctor_name, pay(v), v.department_name])), 'In Consultation');
  XLSX.utils.book_append_sheet(wb, sheet(['#','Patient','Patient No','Visit No','Completed At','Doctor','Diagnosis','Department'],
    s.d.map((v,i) => [i+1, v.patient_name, v.patient_no, v.visit_no, v.done_at, v.doctor_name, v.diagnosis, v.department_name])), 'Completed');
  XLSX.utils.book_append_sheet(wb, sheet(['#','Patient','Patient No','Visit No','Tests','Result','Status'],
    s.l.map((r,i) => [i+1, r.v.patient_name, r.v.patient_no, r.v.visit_no, r.v.tests, r.ready ? r.v.result_count + ' ready' : r.v.pending_count + ' pending', r.ready ? 'Available' : 'Pending'])), 'Lab Results');
  XLSX.writeFile(wb, 'patient_board_' + dqDayShown() + (dqDayToShown() !== dqDayShown() ? '_to_' + dqDayToShown() : '') + '.xlsx');
}

async function dqLoadLabPending(){
  const tb = document.getElementById('dq-labpending-tbody');
  if(!deptId && !deptAll) return;
  try{
    const j = await (await fetch(visitsAPI+'&action=lab_pending&department_id='+((deptAll && (window._isAdminUser || !ownDeptId))?'all':(ownDeptId||deptId)))).json();
    const list = j.success ? (j.data||[]) : [];
    document.getElementById('dq-tab-labpending-count').textContent = list.length;
    dqBoardData.lab = list; dqRenderBoard();
    if(!list.length){
      tb.innerHTML = '<tr><td colspan="7" style="padding:60px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:36px;display:block;margin-bottom:8px;color:var(--success-color);"></i>No pending lab results.</td></tr>';
      return;
    }
    tb.innerHTML = list.map((v,i) => `<tr style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:10px 12px;font-weight:700;color:var(--gray-700);">${i+1}</td>
      <td style="padding:10px 12px;"><div style="font-weight:600;">${dqEsc(v.patient_name||'Unknown')}</div><div style="font-size:12px;color:var(--gray-500);">${dqEsc(v.patient_no||'')}</div></td>
      <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(v.visit_no)}</td>
      <td style="padding:10px 12px;font-size:13px;"><span style="padding:2px 8px;border-radius:12px;font-size:11px;font-weight:600;background:#fef3c7;color:#92400e;">${parseInt(v.pending_count)} pending</span> ${dqEsc(v.tests||'')}</td>
      <td style="padding:10px 12px;font-size:13px;">${dqEsc(v.department_name||'—')}</td>
      <td style="padding:10px 12px;font-size:13px;color:var(--gray-500);">${v.ordered_at ? new Date(v.ordered_at.replace(' ','T')).toLocaleString([],{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}) : '—'}</td>
      <td style="padding:10px 12px;text-align:center;"><button onclick="window.location.href='consultation.php?visit_id=${v.id}&patient_id=${v.patient_id}&department_id=${v.department_id||0}'" style="padding:5px 10px;background:var(--success-color);color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;"><i class="fas fa-clipboard-list"></i> Open</button></td>
    </tr>`).join('');
    dqFilterTab('labpending');
  }catch(e){ tb.innerHTML = '<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);">Failed to load.</td></tr>'; }
}

async function dqLoadResults(){
  const tb = document.getElementById('dq-results-tbody');
  if(!deptId && !deptAll) return;
  try{
    const j = await (await fetch(visitsAPI+'&action=lab_results&state='+(document.getElementById('dq-results-state')?.value||'open')+'&department_id='+((deptAll && (window._isAdminUser || !ownDeptId))?'all':(ownDeptId||deptId)))).json();
    const list = j.success ? (j.data||[]) : [];
    if(!document.getElementById('dq-results-state') || document.getElementById('dq-results-state').value==='open'){
      document.getElementById('dq-tab-results-count').textContent = list.length;
      dqBoardData.res = list; dqRenderBoard(); // the board shows results of open visits only
    }
    if(!list.length){
      tb.innerHTML = '<tr><td colspan="8" style="padding:60px;text-align:center;color:var(--gray-400);">No results found.</td></tr>';
      return;
    }
    tb.innerHTML = list.map((v,i) => `<tr style="border-bottom:1px solid var(--gray-100);">
      <td style="padding:10px 12px;font-weight:700;color:var(--gray-700);">${i+1}</td>
      <td style="padding:10px 12px;"><div style="font-weight:600;">${dqEsc(v.patient_name||'Unknown')}</div><div style="font-size:12px;color:var(--gray-500);">${dqEsc(v.patient_no||'')}</div></td>
      <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(v.visit_no)}</td>
      <td style="padding:10px 12px;font-size:13px;"><span style="padding:2px 8px;border-radius:12px;font-size:11px;font-weight:600;background:#cffafe;color:#155e75;">${parseInt(v.result_count)} ready</span> ${dqEsc(v.tests||'')}</td>
      <td style="padding:10px 12px;font-size:13px;">${dqEsc(v.diagnosis||'—')}</td>
      <td style="padding:10px 12px;font-size:13px;">${dqEsc(v.department_name||'—')}</td>
      <td style="padding:10px 12px;font-size:13px;color:var(--gray-500);">${v.completed_at ? new Date(v.completed_at.replace(' ','T')).toLocaleString([],{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}) : '—'}</td>
      <td style="padding:10px 12px;text-align:center;"><button onclick="window.location.href='consultation.php?visit_id=${v.id}&patient_id=${v.patient_id}'" style="padding:5px 10px;background:var(--success-color);color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;"><i class="fas fa-clipboard-list"></i> Open</button></td>
    </tr>`).join('');
    dqFilterTab('results');
  }catch(e){ tb.innerHTML = '<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);">Failed to load.</td></tr>'; }
}

// queue message (error, no department) in the hidden waiting list and on the Patient Board
function dqQueueMsg(h){
  document.getElementById('dq-tbody').innerHTML = h;
  const w = document.getElementById('dq-board-tbody-w'); if(w) w.innerHTML = h.replace('colspan="7"', 'colspan="5"');
  const b = document.getElementById('dq-board-tbody'); if(b) b.innerHTML = h.replace('colspan="7"', 'colspan="5"');
}
async function dqLoad(){
  dqLoadLabPending();
  dqLoadResults();
  if(!deptId && !deptAll) {
    dqQueueMsg('<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);"><i class="fas fa-exclamation-triangle" style="font-size:36px;display:block;margin-bottom:8px;"></i>No department assigned. Ask an administrator to assign your department.</td></tr>');
    return;
  }
  try{
    // Build URL with date range params
    let queueUrl = visitsAPI+'&action=department_queue&department_id='+(deptAll?'all':deptId)+'&consult_queue=1';   // no Minor Surgery / Nursing patients here
    const wDateFrom = document.getElementById('dq-waiting-date-from')?.value || '';
    const wDateTo = document.getElementById('dq-waiting-date-to')?.value || '';
    if(wDateFrom) queueUrl += '&date_from='+wDateFrom;
    if(wDateTo) queueUrl += '&date_to='+wDateTo;
    // the Completed card's search goes to the server, over ALL dates (done_q), not only the day
    const boardQ = (document.getElementById('dq-s-d')?.value || '').trim();
    if(boardQ) queueUrl += '&done_q='+encodeURIComponent(boardQ);
    else if(wDateFrom !== wDateTo) queueUrl += '&done_per=all';   // a period: every completed patient, not only the newest 300
    queueUrl += '&done_flat=1';   // Completed card: every time a patient came is its own row, newest first
    const r=await fetch(queueUrl);
    const j=await r.json();
    if(wDateFrom !== (document.getElementById('dq-waiting-date-from')?.value || '') || wDateTo !== (document.getElementById('dq-waiting-date-to')?.value || '')) return;   // another day / period was chosen meanwhile: its own answer fills the lists
    dqDoneQ = boardQ.toLowerCase();
    if(!j.success){ dqQueueMsg('<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);">Error: '+dqEsc(j.message)+'</td></tr>'); return; }
    const {waiting, in_consultation, done, current_serving, stats} = j.data;
    [].concat(waiting||[], in_consultation||[]).forEach(v => { if(v.department_id) dqVisitDept[v.id+':'+v.department_id] = parseInt(v.department_id); });

    document.getElementById('dq-waiting').textContent = stats?.waiting || 0;
    document.getElementById('dq-consulting').textContent = stats?.in_consultation || 0;
    dqDoneToday = done || [];
    if(!DQ_CAN_REOPEN && dqDoneToday.length){ // visits / consultations I already asked to reopen (Completed card)
      try{ const rq = await (await fetch(wfAPI+'reopen_requests')).json(); dqMyReopenReq = dqReqMap(rq.success ? rq.data : []); }catch(e){}
    }
    document.getElementById('dq-current').textContent = current_serving ? ('#'+current_serving.queue_no) : '—';

    // Update tab counts
    document.getElementById('dq-tab-waiting-count').textContent = (waiting||[]).length;
    document.getElementById('dq-tab-consult-count').textContent = (in_consultation||[]).length;
    dqFillDeptSelects();
    dqUpdateDoneCard();


    // === WAITING TAB ===
    const tb = document.getElementById('dq-tbody');
    const waitingList = waiting || [];
    dqExportData.waiting = waitingList;
    dqFillDeptSelects();   // fills all 3 selects, keeps the user's choice across polls
    if(!waitingList.length){
      tb.innerHTML = '<tr><td colspan="7" style="padding:60px;text-align:center;color:var(--gray-400);"><i class="fas fa-check-circle" style="font-size:36px;display:block;margin-bottom:8px;color:var(--success-color);"></i>No patients waiting. All clear!</td></tr>';
    } else {
      tb.innerHTML = waitingList.map((v, i) => {
        return `<tr data-did="${v.department_id||''}" style="border-bottom:1px solid var(--gray-100);">
          <td class="dq-no" style="padding:10px 12px;font-weight:700;font-size:16px;color:var(--gray-900);">${i+1}</td>
          <td style="padding:10px 12px;">
            <div style="font-weight:600;">${dqEsc(v.patient_name||'Unknown')}</div>
            <div style="font-size:12px;color:var(--gray-500);">${dqEsc(v.patient_no||'')}</div>
            ${dqRenderInsuranceBadge(v)}
            ${parseInt(v.vitals_count) ? '<span style="font-size:11px;color:#059669;font-weight:600;"><i class="fas fa-heartbeat"></i> Vitals recorded</span>' : '<span style="font-size:11px;color:#dc2626;font-weight:600;"><i class="fas fa-exclamation-circle"></i> No vital signs yet</span>'}
          </td>
          <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(v.visit_no)}<div style="font-size:11px;color:var(--gray-500);font-family:inherit;">${dqEsc(String(v.created_at||v.queued_at||v.visit_date||'').replace('T',' ').substring(0,16))}</div></td>
          <td style="padding:10px 12px;font-size:13px;font-weight:500;">${dqEsc(v.department_name||'—')}</td>
          <td style="padding:10px 12px;"><span style="padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600;background:#fef3c7;color:#92400e;">Waiting</span></td>
          <td style="padding:10px 12px;text-align:center;">
            <button onclick="dqStartConsult(${v.id},${v.patient_id},${v.department_id||0})" style="padding:6px 14px;background:var(--primary-color);color:white;border:none;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;">
              <i class="fas fa-user-md"></i> Consult
            </button>
          </td>
        </tr>`;
      }).join('');
    }
    dqFilterTab('waiting');

    // === IN CONSULTATION TAB ===
    const ctb = document.getElementById('dq-consult-tbody');
    const consultList = in_consultation || [];
    // active consultations always show, whatever the date
    document.getElementById('dq-tab-consult-count').textContent = consultList.length;
    dqExportData.consulting = consultList;
    if(!consultList.length){
      ctb.innerHTML = '<tr><td colspan="7" style="padding:60px;text-align:center;color:var(--gray-400);"><i class="fas fa-inbox" style="font-size:36px;display:block;margin-bottom:8px;"></i>No patients in consultation right now.</td></tr>';
    } else {
      ctb.innerHTML = consultList.map((v, i) => {
        const isCurrent = (current_serving && v.id === current_serving.id) || v.consultation_status === 'now_serving';
        const startedAt = v.consultation_started_at || v.queued_at;
        return `<tr data-did="${v.department_id||''}" style="border-bottom:1px solid var(--gray-100);${isCurrent?'background:#f0fdf4;':''}">
          <td class="dq-no" style="padding:10px 12px;font-weight:700;color:var(--gray-700);">${i+1}</td>
          <td style="padding:10px 12px;">
            <div style="font-weight:600;">${dqEsc(v.patient_name||'Unknown')}</div>
            <div style="font-size:12px;color:var(--gray-500);">${dqEsc(v.patient_no||'')}</div>
            ${dqRenderInsuranceBadge(v)}
            ${parseInt(v.vitals_count) ? '<span style="font-size:11px;color:#059669;font-weight:600;"><i class="fas fa-heartbeat"></i> Vitals recorded</span>' : '<span style="font-size:11px;color:#dc2626;font-weight:600;"><i class="fas fa-exclamation-circle"></i> No vital signs yet</span>'}
          </td>
          <td style="padding:10px 12px;font-family:monospace;font-size:13px;color:var(--primary-color);">${dqEsc(v.visit_no)}<div style="font-size:11px;color:var(--gray-500);font-family:inherit;">${dqEsc(String(v.created_at||v.queued_at||v.visit_date||'').replace('T',' ').substring(0,16))}</div></td>
          <td style="padding:10px 12px;font-size:13px;font-weight:500;">${dqEsc(v.doctor_name||'—')}</td>
          <td style="padding:10px 12px;font-size:13px;">${dqEsc(v.department_name||'—')}</td>
          <td style="padding:10px 12px;font-size:13px;color:var(--gray-500);">${startedAt ? new Date(startedAt).toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}) : '—'}</td>
          <td style="padding:10px 12px;text-align:center;">
            <div style="display:flex;gap:4px;align-items:center;justify-content:center;">
              <button onclick="window.location.href=dqConsultUrl(${v.id},${v.patient_id},${v.department_id||0})" style="padding:5px 10px;background:var(--success-color);color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;" title="Continue Consultation">
                <i class="fas fa-clipboard-list"></i> Continue
              </button>
              <button onclick="dqOpenDetails(${v.id}, ${v.patient_id}, '${dqEsc(v.visit_no)}', '${dqEsc(v.patient_name||'')}', '${dqEsc(v.queue_no||'')}', ${v.department_id||0})" style="padding:5px 10px;background:#6b21a8;color:white;border:none;border-radius:4px;font-size:11px;font-weight:500;cursor:pointer;" title="View Details">
                <i class="fas fa-eye"></i>
              </button>
            </div>
          </td>
        </tr>`;
      }).join('');
    }
    dqFillDeptSelects();
    dqFilterTab('consulting');
    dqBoardData.waiting = waitingList; dqBoardData.consult = consultList; dqBoardData.current = current_serving || null;
    dqRenderBoard();
  } catch(e){ dqQueueMsg('<tr><td colspan="7" style="padding:40px;text-align:center;color:var(--gray-400);">Error: '+e.message+'</td></tr>'); }
}

async function dqCallNext(){
  const callDept = ownDeptId;
  if(!callDept) return alert('No department assigned.');
  const btn = document.getElementById('dqCallNextBtn');
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Calling...';
  try{
    const r = await fetch(getAPIPath(visitsAPI+'&action=call_next&department_id='+callDept), {method:'POST'});
    const j = await r.json();
    if(j.success && j.data){
      // Navigate to consultation page
      window.location.href = 'consultation.php?visit_id=' + j.data.id + '&patient_id=' + j.data.patient_id + '&department_id=' + callDept;
    } else { alert(j.message || 'No waiting patients.'); }
  } catch(e){ alert('Failed: '+e.message); }
  finally{ btn.disabled=false; btn.innerHTML='<i class="fas fa-forward"></i> Call Next'; }
}

// ============================================================
// 2. SELECT PATIENT — Open form modal
// ============================================================
async function dqSelectPatient(visitId, patientId, visitNo, patientName, queueNo, openModal){
  dqCurrentVisitId = visitId;
  dqCurrentPatient = {visitId, patientId, visitNo, patientName, queueNo};

  // Show actions panel
  document.getElementById('dq-actions').style.display = 'block';
  document.getElementById('dq-action-patient').textContent = patientName+' ('+visitNo+')';

  // Only open modal if explicitly requested (Consult button click)
  if(openModal){
    document.getElementById('mf-patient-name').textContent = dqEsc(patientName);
    document.getElementById('mf-patient-id').textContent = '#'+dqEsc(patientId);
    document.getElementById('mf-queue-no').textContent = '#'+dqEsc(queueNo);
    document.getElementById('modal-departmentForm').style.display = 'flex';
    await mfLoadDepartmentForms();
    await mfLoadPreviousFormData();
  }

  // Load existing orders for this visit
  loadOrders(visitId);
}

// ============================================================
// 3. CONSULTATION SAVE
// ============================================================
async function saveConsultation(status){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('No patient selected.');
  const data = {
    visit_id: dqCurrentVisitId,
    patient_id: dqCurrentPatient.patientId,
    department_id: deptId,
    doctor_id: loggedUserId,
    doctor_name: loggedUserName,
    bp_systolic: document.getElementById('c-bp-sys').value || null,
    bp_diastolic: document.getElementById('c-bp-dia').value || null,
    pulse: document.getElementById('c-pulse').value || null,
    temperature: document.getElementById('c-temp').value || null,
    weight: document.getElementById('c-weight').value || null,
    oxygen_sat: document.getElementById('c-o2').value || null,
    chief_complaint: document.getElementById('c-complaint').value,
    history: document.getElementById('c-history').value,
    examination: document.getElementById('c-exam').value,
    diagnosis: document.getElementById('c-diagnosis').value,
    treatment_plan: document.getElementById('c-treatment').value,
    status: status,
    created_by: loggedUserId
  };

  try{
    const r = await fetch(getAPIPath(consultAPI), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify(data)
    });
    const j = await r.json();
    if(j.success){
      dqCurrentConsultId = j.data?.id || dqCurrentConsultId;
      
      // Submit department form if one is selected
      const formPayload = dqCollectFormData();
      if(formPayload && formPayload.template_id){
        try{
          await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms&action=submit'), {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            body:JSON.stringify({
              visit_id: dqCurrentVisitId,
              patient_id: dqCurrentPatient.patientId,
              template_id: formPayload.template_id,
              department_id: deptId,
              filled_by: loggedUserId,
              form_data: formPayload.data,
              status: status === 'completed' ? 'completed' : 'draft'
            })
          });
        } catch(fe){ console.error('Form submission failed:', fe); }
      }
      
      alert('Consultation '+(status === 'completed' ? 'completed' : 'draft saved')+'!');
      if(status === 'completed') {
        // Mark visit as done
        await fetch(getAPIPath(visitsAPI+'&id='+dqCurrentVisitId), {
          method:'PUT',
          headers:{'Content-Type':'application/json'},
          body:JSON.stringify({consultation_status:'done', status:'completed'})
        });
        dqCurrentVisitId = null; dqCurrentPatient = null;
        document.getElementById('dq-consult-panel').innerHTML = `
          <div style="text-align:center;padding:30px 20px;">
            <div style="font-size:48px;color:var(--success-color);margin-bottom:12px;"><i class="fas fa-check-circle"></i></div>
            <h4 style="font-size:16px;font-weight:600;color:var(--gray-600);">Consultation Completed</h4>
            <p style="font-size:13px;color:var(--gray-400);margin-top:4px;">Patient has been marked as done.</p>
          </div>`;
        document.getElementById('dq-actions').style.display = 'none';
        document.getElementById('dq-consult-badge').textContent = 'No patient';
        dqLoad();
      }
    } else { alert('Error: '+j.message); }
  } catch(e){ alert('Failed: '+e.message); }
}

// ============================================================
// 4. MEDICAL ORDERS (Lab, Radiology, Prescription)
// ============================================================
// Auto-save a draft consultation if none exists (for orders to work)
async function ensureConsultation() {
  if (dqCurrentConsultId) return dqCurrentConsultId;
  if (!dqCurrentVisitId || !dqCurrentPatient || !deptId) return null;
  
  // Check again via API
  try {
    const r = await fetch(getAPIPath(consultAPI+'&visit_id='+dqCurrentVisitId+'&department_id='+deptId));
    const j = await r.json();
    if (j.success && j.data && j.data.id) {
      dqCurrentConsultId = j.data.id;
      return dqCurrentConsultId;
    }
  } catch(e) {}

  // Create a minimal draft consultation
  try {
    const data = {
      visit_id: dqCurrentVisitId,
      patient_id: dqCurrentPatient.patientId,
      department_id: deptId,
      doctor_id: loggedUserId,
      doctor_name: loggedUserName,
      status: 'draft',
      created_by: loggedUserId
    };
    const r = await fetch(getAPIPath(consultAPI), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify(data)
    });
    const j = await r.json();
    if (j.success && j.data) {
      dqCurrentConsultId = j.data.id;
      return dqCurrentConsultId;
    }
  } catch(e) {}
  return null;
}

function buildOrderPayload(orderType, description, details){
  return {
    consultation_id: dqCurrentConsultId,
    visit_id: dqCurrentVisitId,
    patient_id: dqCurrentPatient.patientId,
    order_type: orderType,
    description: description,
    details: details,
    ordered_by: loggedUserId
  };
}

async function submitMedicalOrder(){
  const type = document.getElementById('mo-lab-type').value;
  const desc = document.getElementById('mo-lab-desc').value.trim();
  const details = document.getElementById('mo-lab-details').value.trim();
  if(!desc) return alert('Please enter the test name/description.');

  // Ensure consultation exists first
  const cid = await ensureConsultation();
  if (!cid) return alert('Could not create consultation. Please save a draft first.');

  const btn = document.getElementById('btn-mo-lab');
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
  try{
    const r = await fetch(getAPIPath(consultAPI+'&action=order'), {
      method:'PUT',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify(buildOrderPayload(type, desc, details))
    });
    const j = await r.json();
    if(j.success){ alert('Order sent!'); hideModal('labOrder'); document.getElementById('mo-lab-desc').value=''; document.getElementById('mo-lab-details').value=''; loadOrders(dqCurrentVisitId); }
    else { alert('Error: '+j.message); }
  } catch(e){ alert('Failed: '+e.message); }
  finally{ btn.disabled=false; btn.innerHTML='<i class="fas fa-paper-plane"></i> Send Order'; }
}

// --- Prescription: search medications from items table ---
let rxMedications = [];

async function rxLoadMedications(){
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=pharmacy/items&priced=1&is_medication=1&limit=500'));
    const j = await r.json();
    if(j.success && j.data) rxMedications = j.data;
  } catch(e){ console.error('Failed to load medications:', e); }
}

function rxOpenModal(){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('Select a patient first.');
  document.getElementById('rx-patient-info').textContent = dqCurrentPatient.patientName;
  document.getElementById('rx-visit-info').textContent = dqCurrentPatient.visitNo;
  document.getElementById('rx-diagnosis').value = '';
  document.getElementById('rx-notes').value = '';
  document.getElementById('rx-drugs-tbody').innerHTML = '';
  rxAddRow(); // Add first row
  showModal('prescription');
}

function rxAddRow(){
  const tbody = document.getElementById('rx-drugs-tbody');
  const idx = tbody.children.length;
  const row = document.createElement('tr');
  row.style.borderTop = '1px solid var(--gray-100)';
  row.innerHTML = `
    <td style="padding:6px;">
      <input type="text" id="rx-drug-${idx}" placeholder="Search drug..." list="rx-med-list" oninput="rxSearchDrug(this)" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;" data-item-id="">
    </td>
    <td style="padding:6px;">
      <input type="text" id="rx-dosage-${idx}" placeholder="e.g. 500mg" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;">
    </td>
    <td style="padding:6px;">
      <select id="rx-freq-${idx}" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:11px;">
        <option value="OD">OD (Once daily)</option>
        <option value="BD">BD (Twice daily)</option>
        <option value="TDS">TDS (3x daily)</option>
        <option value="QDS">QDS (4x daily)</option>
        <option value="STAT">STAT</option>
        <option value="PRN">PRN (As needed)</option>
        <option value="Nocte">Nocte (At night)</option>
      </select>
    </td>
    <td style="padding:6px;">
      <input type="text" id="rx-dur-${idx}" placeholder="7 days" style="width:100%;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;">
    </td>
    <td style="padding:6px;">
      <input type="number" id="rx-qty-${idx}" placeholder="Qty" min="1" style="width:60px;padding:6px;border:1px solid var(--gray-200);border-radius:4px;font-size:12px;">
    </td>
    <td style="padding:6px;text-align:center;">
      <button onclick="this.closest('tr').remove()" type="button" style="border:none;background:none;color:var(--danger-color);cursor:pointer;font-size:14px;" title="Remove">
        <i class="fas fa-trash"></i>
      </button>
    </td>
  `;
  tbody.appendChild(row);
}

function rxSearchDrug(input){
  const val = input.value.toLowerCase();
  const datalist = document.getElementById('rx-med-list');
  if(!datalist){
    const dl = document.createElement('datalist');
    dl.id = 'rx-med-list';
    document.body.appendChild(dl);
  }
  const dl = document.getElementById('rx-med-list');
  if(val.length < 2){ dl.innerHTML = ''; return; }
  const matches = rxMedications.filter(m => m.name.toLowerCase().includes(val) || (m.generic_name && m.generic_name.toLowerCase().includes(val)));
  dl.innerHTML = matches.slice(0,20).map(m => `<option value="${dqEsc(m.name)}" data-id="${m.id}">${dqEsc(m.generic_name||'')}</option>`).join('');
  // Try to match item_id
  const exact = rxMedications.find(m => m.name.toLowerCase() === val);
  if(exact) input.setAttribute('data-item-id', exact.id);
  else input.setAttribute('data-item-id', '');
}

function rxCollectDrugs(){
  const tbody = document.getElementById('rx-drugs-tbody');
  const rows = tbody.querySelectorAll('tr');
  const drugs = [];
  rows.forEach((row, idx) => {
    const drugInput = document.getElementById('rx-drug-'+idx);
    if(!drugInput) return;
    const name = drugInput.value.trim();
    if(!name) return;
    const itemId = drugInput.getAttribute('data-item-id') || null;
    drugs.push({
      item_id: itemId ? parseInt(itemId) : null,
      drug_name: name,
      dosage: document.getElementById('rx-dosage-'+idx)?.value || '',
      frequency: document.getElementById('rx-freq-'+idx)?.value || '',
      duration: document.getElementById('rx-dur-'+idx)?.value || '',
      quantity: parseFloat(document.getElementById('rx-qty-'+idx)?.value) || 0
    });
  });
  return drugs;
}

async function rxSubmitPrescription(andPrint){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('No patient selected.');
  const drugs = rxCollectDrugs();
  if(!drugs.length) return alert('Please add at least one drug.');
  
  const destination = document.querySelector('input[name="rx-destination"]:checked')?.value || 'hospital';
  const diagnosis = document.getElementById('rx-diagnosis').value.trim();
  const notes = document.getElementById('rx-notes').value.trim();
  
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=pharmacy/prescriptions'), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        patient_id: dqCurrentPatient.patientId,
        visit_id: dqCurrentVisitId,
        doctor_id: loggedUserId,
        diagnosis: diagnosis,
        notes: notes,
        destination: destination,
        items: drugs
      })
    });
    const j = await r.json();
    if(j.success){
      hideModal('prescription');
      if(andPrint && j.data?.id){
        rxPrintPrescription(j.data.id);
      }
      alert('✓ Prescription submitted' + (destination === 'hospital' ? ' to Hospital Pharmacy!' : ' (External). Print ready.'));
      loadOrders(dqCurrentVisitId);
    } else {
      alert('Error: ' + j.message);
    }
  } catch(e){
    alert('Failed: ' + e.message);
  }
}

function rxSubmitAndPrint(){
  rxSubmitPrescription(true);
}

function rxPrintPrescription(prescriptionId){
  const printWin = window.open('', '_blank', 'width=800,height=600');
  printWin.document.write(`<html><head><title>Prescription</title><style>
    body{font-family:Arial,sans-serif;padding:30px;font-size:14px;}
    h2{margin:0;font-size:20px;} .hospital{text-align:center;margin-bottom:20px;border-bottom:2px solid #333;padding-bottom:10px;}
    table{width:100%;border-collapse:collapse;margin-top:15px;} th,td{border:1px solid #ddd;padding:8px;text-align:left;font-size:13px;}
    th{background:#f5f5f5;font-weight:600;} .footer{margin-top:30px;display:flex;justify-content:space-between;}
    @media print{button{display:none;}}
  </style></head><body>
    ${letterhead()}
    <div class="hospital"><h2>Prescription</h2><p>Date: ${new Date().toLocaleDateString()}</p></div>
    <p><strong>Patient:</strong> ${dqEsc(dqCurrentPatient.patientName)} | <strong>Visit:</strong> ${dqEsc(dqCurrentPatient.visitNo)}</p>
    <p><strong>Diagnosis:</strong> ${dqEsc(document.getElementById('rx-diagnosis').value||'—')}</p>
    <table><thead><tr><th>#</th><th>Drug</th><th>Dosage</th><th>Frequency</th><th>Duration</th><th>Qty</th></tr></thead><tbody>`);
  
  const drugs = rxCollectDrugs();
  drugs.forEach((d, i) => {
    printWin.document.write(`<tr><td>${i+1}</td><td>${dqEsc(d.drug_name)}</td><td>${dqEsc(d.dosage)}</td><td>${dqEsc(d.frequency)}</td><td>${dqEsc(d.duration)}</td><td>${d.quantity||'—'}</td></tr>`);
  });
  
  printWin.document.write(`</tbody></table>
    <p style="margin-top:15px;"><strong>Notes:</strong> ${dqEsc(document.getElementById('rx-notes').value||'—')}</p>
    <div class="footer"><div><p>___________________</p><p>Doctor Signature</p></div><div><p>___________________</p><p>Pharmacist</p></div></div>
    <br><button onclick="window.print()">Print</button>
  </body></html>`);
  printWin.document.close();
}

// ============================================================
// 5. REFERRAL
// ============================================================
async function submitReferral(){
  const dept = document.getElementById('mo-ref-dept').value;
  const notes = document.getElementById('mo-ref-notes').value.trim();
  if(!dept) return alert('Please select a department.');

  // Ensure consultation exists first
  const cid = await ensureConsultation();
  if (!cid) return alert('Could not create consultation. Please save a draft first.');

  const btn = document.getElementById('btn-mo-ref');
  btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
  try{
    // First create a medical order of type referral
    const r1 = await fetch(getAPIPath(consultAPI+'&action=order'), {
      method:'PUT',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify(buildOrderPayload('referral', 'Referred to department #'+dept, notes))
    });
    const j1 = await r1.json();

    // Then send to department via visits endpoint
    const r2 = await fetch(getAPIPath(visitsAPI+'&id='+dqCurrentVisitId), {
      method:'PUT',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action:'send_to_department', department_id: parseInt(dept), notes: notes, user_id: loggedUserId})
    });
    const j2 = await r2.json();

    if(j2.success){
      alert('Patient referred successfully!');
      hideModal('referral');
      dqCurrentVisitId = null; dqCurrentPatient = null;
      document.getElementById('dq-consult-panel').innerHTML = `
        <div style="text-align:center;padding:30px 20px;">
          <div style="font-size:48px;color:var(--success-color);margin-bottom:12px;"><i class="fas fa-check-circle"></i></div>
          <h4 style="font-size:16px;font-weight:600;color:var(--gray-600);">Patient Referred</h4>
          <p style="font-size:13px;color:var(--gray-400);margin-top:4px;">Patient has been sent to the selected department.</p>
        </div>`;
      document.getElementById('dq-actions').style.display = 'none';
      dqLoad();
    } else { alert('Error: '+(j2.message||'Failed to send')); }
  } catch(e){ alert('Failed: '+e.message); }
  finally{ btn.disabled=false; btn.innerHTML='<i class="fas fa-share"></i> Send Referral'; }
}

// ============================================================
// 6. ADMISSION
// ============================================================
// --- ADMISSION REQUEST (simple - no bed assignment here) ---
async function admitSubmit(){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('No patient selected.');
  const diagnosis = document.getElementById('admit-diagnosis').value.trim();
  if(!diagnosis) return alert('Please enter admission reason.');
  
  const admitType = document.getElementById('admit-type').value;
  const wardPref = document.getElementById('admit-ward-pref').value;
  
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=ward/ward-management&action=request_admission'), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        patient_id: dqCurrentPatient.patientId,
        visit_id: dqCurrentVisitId,
        diagnosis: diagnosis,
        admission_type: admitType,
        ward_preference: wardPref,
        requested_by: loggedUserId
      })
    });
    const j = await r.json();
    if(j.success){
      alert('✓ Admission request sent! Ward staff will assign a bed.');
      hideModal('admission');
      dqLoad();
    } else {
      alert('Error: '+j.message);
    }
  } catch(e){ alert('Failed: '+e.message); }
}

// ============================================================
// 7. LOAD ORDERS FOR CURRENT VISIT
// ============================================================
async function loadOrders(visitId){
  const container = document.getElementById('dq-order-list');
  container.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading orders...';
  try{
    // Get from consultation API
    const r = await fetch(getAPIPath(consultAPI+'&visit_id='+visitId));
    const j = await r.json();
    if(j.success && j.data && j.data.orders && j.data.orders.length){
      const typeIcons = {lab:'flask', radiology:'x-ray', medication:'prescription', referral:'share', procedure:'procedures'};
      container.innerHTML = j.data.orders.map(o => `
        <div style="padding:8px 10px;border:1px solid var(--gray-100);border-radius:6px;margin-bottom:6px;background:var(--gray-50);">
          <div style="display:flex;align-items:center;gap:6px;">
            <i class="fas fa-${typeIcons[o.order_type]||'file'}" style="color:var(--primary-color);width:16px;"></i>
            <span style="font-weight:600;font-size:13px;">${dqEsc(o.description)}</span>
            <span style="margin-left:auto;font-size:11px;padding:2px 8px;border-radius:12px;background:${o.status==='completed'?'#d1fae5':o.status==='in_progress'?'#dbeafe':'#fef3c7'};color:${o.status==='completed'?'#065f46':o.status==='in_progress'?'#1e40af':'#92400e'};">
              ${o.status||'ordered'}
            </span>
          </div>
          ${o.details ? '<div style="font-size:12px;color:var(--gray-500);margin-top:3px;padding-left:22px;">'+dqEsc(o.details)+'</div>' : ''}
        </div>
      `).join('');
    } else {
      container.innerHTML = '<p style="color:var(--gray-400);font-size:13px;">No orders yet. Use the buttons above to place orders.</p>';
    }
  } catch(e){
    container.innerHTML = '<p style="color:var(--gray-400);font-size:13px;">Could not load orders.</p>';
  }
}

// ============================================================
// 8. MARK DONE (simple discharge without admit)
// ============================================================
async function dqMarkDone(){
  if(!dqCurrentVisitId) return;
  if(!confirm('Mark this patient as done?')) return;
  try{
    const r = await fetch(getAPIPath(visitsAPI+'&id='+dqCurrentVisitId), {
      method:'PUT',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({consultation_status:'done', status:'completed'})
    });
    const j = await r.json();
    if(j.success){
      dqCurrentVisitId = null; dqCurrentPatient = null;
      document.getElementById('dq-consult-panel').innerHTML = `
        <div style="text-align:center;padding:30px 20px;">
          <div style="font-size:48px;color:var(--success-color);margin-bottom:12px;"><i class="fas fa-check-circle"></i></div>
          <h4 style="font-size:16px;font-weight:600;color:var(--gray-600);">Patient Completed</h4>
          <p style="font-size:13px;color:var(--gray-400);">Click Call Next for the next patient.</p>
        </div>`;
      document.getElementById('dq-actions').style.display = 'none';
      document.getElementById('dq-consult-badge').textContent = 'No patient';
      dqLoad();
    } else { alert('Error: '+j.message); }
  } catch(e){ alert('Failed: '+e.message); }
}

// ============================================================
// 9. HIDE FORM MODAL
// ============================================================
function hideFormModal(){
  document.getElementById('modal-departmentForm').style.display = 'none';
  document.getElementById('mf-form-select').value = '';
  document.getElementById('mf-form-fields').innerHTML = '';
  document.getElementById('mf-form-fields').style.display = 'none';
}

// ============================================================
// 10. LOAD DEPARTMENT FORMS FOR MODAL
// ============================================================
async function mfLoadDepartmentForms(){
  if(!deptId) return;
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms&action=templates&department_id='+deptId));
    const j = await r.json();
    if(j.success && j.data && j.data.length > 0){
      const sel = document.getElementById('mf-form-select');
      sel.innerHTML = '<option value="">— Select Form —</option>';
      j.data.forEach(f => {
        const opt = document.createElement('option');
        opt.value = f.id;
        opt.textContent = f.name;
        sel.appendChild(opt);
      });
    }
  } catch(e){
    console.error('Failed to load department forms:', e);
  }
}

// ============================================================
// 11. LOAD FORM FIELDS FOR MODAL
// ============================================================
async function mfLoadFormFields(){
  const templateId = document.getElementById('mf-form-select').value;
  const fieldsDiv = document.getElementById('mf-form-fields');
  
  if(!templateId){
    fieldsDiv.style.display = 'none';
    return;
  }

  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms&action=templates&id='+templateId));
    const j = await r.json();
    
    if(j.success && j.data){
      const fields = j.data.fields || [];
      mfRenderFormFields(fields);
      fieldsDiv.style.display = 'block';
    }
  } catch(e){
    console.error('Failed to load form fields:', e);
    alert('Error loading form fields');
  }
}

// ============================================================
// 12. RENDER FORM FIELDS
// ============================================================
function mfRenderFormFields(fields){
  const fieldsDiv = document.getElementById('mf-form-fields');
  let html = '';
  
  fields.forEach((f, idx) => {
    const fieldId = 'mf-form-field-'+idx;
    const required = f.is_required ? ' <span style="color:var(--danger-color);">*</span>' : '';
    const baseStyle = 'width:100%;padding:8px 10px;border:1px solid var(--gray-200);border-radius:4px;font-size:13px;';
    
    if(f.field_type === 'section_header'){
      html += `<div style="font-weight:600;color:var(--gray-700);margin-top:12px;margin-bottom:8px;border-bottom:2px solid var(--primary-color);padding-bottom:4px;">${dqEsc(f.field_label)}</div>`;
    } else if(f.field_type === 'info_text'){
      html += `<div style="background:var(--blue-50);border-left:4px solid var(--primary-color);padding:8px;border-radius:4px;margin-bottom:8px;font-size:12px;color:var(--gray-600);">${dqEsc(f.field_label)}</div>`;
    } else {
      html += `<div style="margin-bottom:10px;">`;
      if(f.field_type !== 'checkbox' && f.field_type !== 'radio'){
        html += `<label style="display:block;font-size:12px;font-weight:500;color:var(--gray-700);margin-bottom:4px;">${dqEsc(f.field_label)}${required}</label>`;
      }
      
      if(f.field_type === 'text'){
        html += `<input type="text" id="${fieldId}" placeholder="${dqEsc(f.placeholder||'')}" data-key="${dqEsc(f.field_key)}" style="${baseStyle}">`;
      } else if(f.field_type === 'textarea'){
        html += `<textarea id="${fieldId}" placeholder="${dqEsc(f.placeholder||'')}" rows="3" data-key="${dqEsc(f.field_key)}" style="${baseStyle}resize:vertical;"></textarea>`;
      } else if(f.field_type === 'number'){
        html += `<input type="number" id="${fieldId}" placeholder="${dqEsc(f.placeholder||'')}" data-key="${dqEsc(f.field_key)}" step="0.01" style="${baseStyle}">`;
      } else if(f.field_type === 'date'){
        html += `<input type="date" id="${fieldId}" data-key="${dqEsc(f.field_key)}" style="${baseStyle}">`;
      } else if(f.field_type === 'datetime'){
        html += `<input type="datetime-local" id="${fieldId}" data-key="${dqEsc(f.field_key)}" style="${baseStyle}">`;
      } else if(f.field_type === 'select'){
        let opts = '<option value="">Select...</option>';
        if(f.field_options){
          try {
            const optsArr = typeof f.field_options === 'string' ? JSON.parse(f.field_options) : f.field_options;
            optsArr.forEach(o => {
              opts += `<option value="${dqEsc(o)}">${dqEsc(o)}</option>`;
            });
          } catch(e){}
        }
        html += `<select id="${fieldId}" data-key="${dqEsc(f.field_key)}" style="${baseStyle}">${opts}</select>`;
      } else if(f.field_type === 'multi_select'){
        let opts = '';
        if(f.field_options){
          try {
            const optsArr = typeof f.field_options === 'string' ? JSON.parse(f.field_options) : f.field_options;
            optsArr.forEach(o => {
              opts += `<option value="${dqEsc(o)}">${dqEsc(o)}</option>`;
            });
          } catch(e){}
        }
        html += `<select id="${fieldId}" data-key="${dqEsc(f.field_key)}" multiple style="${baseStyle}height:80px;">${opts}</select>`;
      } else if(f.field_type === 'checkbox'){
        html += `<label style="display:flex;align-items:center;font-size:13px;color:var(--gray-700);cursor:pointer;"><input type="checkbox" id="${fieldId}" data-key="${dqEsc(f.field_key)}" style="margin-right:8px;cursor:pointer;"> ${dqEsc(f.field_label)}${required}</label>`;
      } else if(f.field_type === 'radio'){
        html += `<div style="display:flex;flex-direction:column;gap:6px;">`;
        if(f.field_options){
          try {
            const optsArr = typeof f.field_options === 'string' ? JSON.parse(f.field_options) : f.field_options;
            optsArr.forEach((o, i) => {
              const radioId = fieldId + '-' + i;
              html += `<label style="display:flex;align-items:center;font-size:13px;color:var(--gray-700);cursor:pointer;"><input type="radio" id="${radioId}" name="${fieldId}" value="${dqEsc(o)}" data-key="${dqEsc(f.field_key)}" style="margin-right:8px;cursor:pointer;"> ${dqEsc(o)}</label>`;
            });
          } catch(e){}
        }
        html += `</div>`;
      }
      
      html += `</div>`;
    }
  });
  
  fieldsDiv.innerHTML = html;
}

// ============================================================
// 13. COLLECT FORM DATA
// ============================================================
function mfCollectFormData(){
  const templateId = document.getElementById('mf-form-select').value;
  if(!templateId) return null;
  
  const formData = {};
  const inputs = document.getElementById('mf-form-fields').querySelectorAll('[data-key]');
  
  inputs.forEach(inp => {
    const key = inp.getAttribute('data-key');
    let value = null;
    
    if(inp.type === 'checkbox'){
      value = inp.checked;
    } else if(inp.tagName === 'SELECT' && inp.multiple){
      value = Array.from(inp.selectedOptions).map(o => o.value);
    } else if(inp.name && inp.type === 'radio'){
      const checked = document.querySelector('input[name="'+inp.name+'"]:checked');
      if(checked) value = checked.value;
    } else {
      value = inp.value || null;
    }
    
    formData[key] = value;
  });
  
  return {
    template_id: templateId,
    data: formData
  };
}

// ============================================================
// 14. SAVE FORM & MARK AS NOW SERVING
// ============================================================
async function mfSaveForm(){
  if(!dqCurrentVisitId || !dqCurrentPatient) return alert('No patient selected.');
  
  const formPayload = mfCollectFormData();
  if(!formPayload || !formPayload.template_id) return alert('Please select a form.');
  
  try{
    // 1. Save form data
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms&action=submit'), {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        visit_id: dqCurrentVisitId,
        patient_id: dqCurrentPatient.patientId,
        template_id: formPayload.template_id,
        department_id: deptId,
        filled_by: loggedUserId,
        form_data: formPayload.data,
        status: 'completed'
      })
    });
    const j = await r.json();
    if(j.success){
      // 2. Update visit consultation_status to now_serving
      await fetch(getAPIPath(visitsAPI+'&id='+dqCurrentVisitId), {
        method:'PUT',
        headers:{'Content-Type':'application/json'},
        body:JSON.stringify({consultation_status:'now_serving'})
      });
      
      // 3. Close modal
      hideFormModal();
      
      alert('✓ Form saved! Patient is now being served.');
      
      // 5. Reload queue to show updated status in table
      await dqLoad();
    } else {
      alert('Error saving form: ' + j.message);
    }
  } catch(e){
    alert('Failed to save form: ' + e.message);
    console.error('Form save error:', e);
  }
}

// ============================================================
// 15. LOAD PREVIOUSLY FILLED FORM DATA
// ============================================================
// Forms other people filled on this visit: read-only, with their name. Only their author can change them.
function mfShowOthersForms(list){
  let box = document.getElementById('mf-others');
  if(!box){
    box = document.createElement('div');
    box.id = 'mf-others';
    const fields = document.getElementById('mf-form-fields');
    fields.parentNode.insertBefore(box, fields);
  }
  const label = k => String(k).replace(/_/g,' ').replace(/^./, c => c.toUpperCase());
  const val = v => Array.isArray(v) ? v.join(', ') : (v === true ? 'Yes' : v === false ? 'No' : String(v ?? ''));
  box.innerHTML = list.length ? list.map(f => {
    let d = f.form_data; if(typeof d === 'string'){ try{ d = JSON.parse(d); }catch(e){ d = {}; } }
    const rows = Object.entries(d || {}).filter(([k,v]) => val(v).trim() !== '');
    const who = ((f.filled_by_first||'')+' '+(f.filled_by_last||'')).trim() || 'another user';
    return `<div style="background:#f9fafb;border:1px solid var(--gray-200);border-radius:6px;padding:10px 12px;margin-bottom:10px;font-size:12px;">
      <div style="font-weight:600;color:var(--gray-700);margin-bottom:6px;"><i class="fas fa-lock" style="color:var(--gray-400);"></i> ${dqEsc(f.template_name||'Form')} — filled by ${dqEsc(who)} <span style="font-weight:400;color:var(--gray-500);">(read-only)</span></div>
      ${rows.length ? rows.map(([k,v]) => `<div><span style="color:var(--gray-500);">${dqEsc(label(k))}:</span> ${dqEsc(val(v))}</div>`).join('') : '<div style="color:var(--gray-400);">No answers.</div>'}
    </div>`;
  }).join('') + '<div style="font-size:12px;color:#1e40af;margin-bottom:10px;"><i class="fas fa-plus-circle"></i> What you fill below is saved as your own form.</div>' : '';
}

async function mfLoadPreviousFormData(){
  if(!dqCurrentVisitId) return;
  
  try{
    const r = await fetch(getAPIPath(window.location.origin + _deptBase + '/api.php?endpoint=departments/department-forms&action=submitted&visit_id='+dqCurrentVisitId));
    const j = await r.json();

    // Forms filled by others are theirs: shown read-only; what this user fills is saved as their own form ("Add new")
    const all = (j.success && j.data) ? j.data : [];
    const mine = all.find(f => +f.filled_by === +loggedUserId);
    mfShowOthersForms(all.filter(f => f !== mine));
    if(!mine && all.length){
      document.getElementById('mf-form-select').value = all[0].template_id;
      await mfLoadFormFields();
      return;
    }
    if(mine){
      const submittedForm = mine;

      // Pre-select the form
      document.getElementById('mf-form-select').value = submittedForm.template_id;
      
      // Load and render the form fields
      await mfLoadFormFields();
      
      // Populate with saved data
      setTimeout(() => {
        if(submittedForm.form_data && typeof submittedForm.form_data === 'string'){
          try {
            var formData = JSON.parse(submittedForm.form_data);
          } catch(e) {
            formData = submittedForm.form_data;
          }
        } else {
          formData = submittedForm.form_data || {};
        }
        
        // Fill in the saved values
        const inputs = document.getElementById('mf-form-fields').querySelectorAll('[data-key]');
        inputs.forEach(inp => {
          const key = inp.getAttribute('data-key');
          const value = formData[key];
          
          if(value !== undefined && value !== null){
            if(inp.type === 'checkbox'){
              inp.checked = Boolean(value);
            } else if(inp.tagName === 'SELECT' && inp.multiple){
              if(Array.isArray(value)){
                Array.from(inp.options).forEach(opt => {
                  opt.selected = value.includes(opt.value);
                });
              }
            } else if(inp.type === 'radio'){
              const radioInputs = document.querySelectorAll('input[name="'+inp.name+'"]');
              radioInputs.forEach(radio => {
                radio.checked = (radio.value === value);
              });
            } else {
              inp.value = value;
            }
          }
        });
      }, 100);
      
      // Show read-only message
      const fieldsDiv = document.getElementById('mf-form-fields');
      if(fieldsDiv && !fieldsDiv.querySelector('.form-submitted-notice')){
        const notice = document.createElement('div');
        notice.className = 'form-submitted-notice';
        notice.style.cssText = 'background:#dbeafe;border-left:4px solid #2563eb;padding:10px;border-radius:4px;margin-bottom:12px;font-size:12px;color:#1e40af;';
        notice.innerHTML = '<i class="fas fa-info-circle"></i> Your form for this visit. Showing your saved data.';
        fieldsDiv.parentNode.insertBefore(notice, fieldsDiv);
      }
    }
  } catch(e){
    console.error('Failed to load previous form data:', e);
  }
}

// ============================================================
// INIT — boot via API (like patients.php)
// ============================================================
bootDepartment();
</script>
<?php
require_once __DIR__ . '/includes/footer.php';
?>
