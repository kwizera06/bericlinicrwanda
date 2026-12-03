<?php
require_once __DIR__ . '/includes/session.php';
app_session_start();
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/public_chrome.php';
require_once __DIR__ . '/includes/portal_schema.php';

portal_ensure_schema($pdo);
$error = '';
$patient = null;

if (isset($_GET['logout'])) {
    unset($_SESSION['portal_patient_id']);
    header('Location: patient-portal.php');
    exit;
}

function portal_norm_phone(string $p): string {
    return preg_replace('/\D+/', '', $p) ?? '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $no = strtoupper(trim((string)($_POST['patient_no'] ?? '')));
    $phone = portal_norm_phone((string)($_POST['phone'] ?? ''));
    if ($no === '' || strlen($phone) < 7) {
        $error = 'Enter your patient number and the phone number on your file.';
    } else {
        $st = $pdo->prepare("SELECT id, patient_no, first_name, last_name, phone, date_of_birth, gender, email FROM patients WHERE UPPER(patient_no) = ? LIMIT 1");
        $st->execute([$no]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $stored = $row ? portal_norm_phone((string)$row['phone']) : '';
        $match = $row && $stored !== '' && (str_ends_with($stored, $phone) || str_ends_with($phone, $stored) || $stored === $phone);
        if (!$match) {
            $error = 'Those details did not match a registered patient. Check the number on your card or visit reception.';
        } else {
            $_SESSION['portal_patient_id'] = (int)$row['id'];
            header('Location: patient-portal.php');
            exit;
        }
    }
}

if (!empty($_SESSION['portal_patient_id'])) {
    $st = $pdo->prepare("SELECT id, patient_no, first_name, last_name, phone, date_of_birth, gender, email FROM patients WHERE id = ?");
    $st->execute([(int)$_SESSION['portal_patient_id']]);
    $patient = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$patient) unset($_SESSION['portal_patient_id']);
}

public_head('Patient Portal');
public_nav('portal');
$h = public_hospital();
?>

<?php if (!$patient): ?>
<!-- LOGGED OUT: SIGN IN VIEW -->
<section class="hero-section">
  <div class="container text-center" style="text-align:center;">
    <div class="hero-pill">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
      Secure Patient Portal
    </div>
    <h1 class="hero-title" style="margin-left:auto;margin-right:auto;">Sign in to your patient account</h1>
    <p class="hero-subtitle" style="margin-left:auto;margin-right:auto;">
      Access your appointments, enter virtual consultation rooms, view certified e-prescriptions, and manage your WhatsApp reminders.
    </p>
  </div>
</section>

<main class="main-content hero-overlap">
  <div class="container" style="max-width: 520px;">
    <div class="card" style="padding: 36px 32px;">
      <div style="display:flex; justify-content:center; margin-bottom: 20px;">
        <div class="brand-icon-box" style="width: 52px; height: 52px; border-radius: 14px;">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="12" y1="4" x2="12" y2="20"></line>
            <line x1="4" y1="12" x2="20" y2="12"></line>
          </svg>
        </div>
      </div>
      <h2 style="font-family:var(--font-heading); font-size:24px; font-weight:800; color:var(--navy); text-align:center; margin-bottom:6px;">Patient Sign In</h2>
      <p style="font-size:14px; color:var(--muted); text-align:center; margin-bottom:24px;">Enter your assigned patient number and phone number.</p>

      <?php if ($error): ?>
      <div class="alert alert-error">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?= htmlspecialchars($error) ?></span>
      </div>
      <?php endif; ?>

      <form method="post" action="patient-portal.php" autocomplete="on">
        <div class="form-group" style="margin-bottom: 16px;">
          <label for="patient_no">Patient Number</label>
          <input class="form-control" id="patient_no" name="patient_no" required placeholder="e.g. PAT-2026-0001" value="<?= htmlspecialchars($_POST['patient_no'] ?? ($_GET['patient_no'] ?? '')) ?>" autofocus>
        </div>

        <div class="form-group" style="margin-bottom: 22px;">
          <label for="phone">Registered Phone Number</label>
          <input class="form-control" id="phone" name="phone" type="tel" required placeholder="e.g. 0788 123 456" inputmode="tel" value="<?= htmlspecialchars($_POST['phone'] ?? ($_GET['phone'] ?? '')) ?>">
        </div>

        <button class="btn btn-primary btn-block" type="submit" style="height: 50px; font-size: 15px;">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path><polyline points="10 17 15 12 10 7"></polyline><line x1="15" y1="12" x2="3" y2="12"></line></svg>
          Open my portal
        </button>
      </form>

      <div style="margin-top:24px; padding-top:20px; border-top:1px solid var(--border); font-size:13.5px; color:var(--muted); text-align:center;">
        New to MedLink?
        <a href="book.php" style="color:var(--primary); font-weight:700;">Book an appointment</a>
        ·
        <a href="virtual-consultation.php" style="color:var(--primary); font-weight:700;">Virtual consultation</a>
      </div>
    </div>
  </div>
</main>

<?php else: ?>
<!-- LOGGED IN PATIENT VIEW -->
<section class="hero-section">
  <div class="container">
    <div class="hero-portal-head">
      <div class="patient-avatar-badge">
        <div class="avatar-circle">
          <?= strtoupper(substr($patient['first_name'], 0, 1) . substr($patient['last_name'], 0, 1)) ?>
        </div>
        <div>
          <div class="hero-pill" style="margin-bottom: 6px;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
            Patient Portal
          </div>
          <h1 class="hero-title" style="margin-bottom: 4px;">Welcome, <?= htmlspecialchars($patient['first_name']) ?></h1>
          <div class="hero-subtitle">
            Patient File #<strong><?= htmlspecialchars($patient['patient_no']) ?></strong> · <?= htmlspecialchars($patient['phone'] ?: 'No phone recorded') ?>
          </div>
        </div>
      </div>

      <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
        <a class="btn btn-primary" href="book.php">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><line x1="12" y1="14" x2="12" y2="18"></line><line x1="10" y1="16" x2="14" y2="16"></line></svg>
          Book appointment
        </a>
        <a class="btn btn-secondary" href="virtual-consultation.php">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
          Virtual consult
        </a>
        <a class="btn btn-ghost" href="patient-portal.php?logout=1" style="font-weight:600; color:var(--muted);">
          Sign out
        </a>
      </div>
    </div>
  </div>
</section>

<main class="main-content hero-overlap">
  <div class="container">
    <div class="two-col-layout" style="grid-template-columns: 1.9fr 1.1fr;">
      
      <!-- MAIN COLUMN: TABS & CONTENT -->
      <div>
        <div class="card" style="padding: 24px;">
          <!-- Tabs Bar -->
          <div class="portal-tabs">
            <button class="portal-tab-btn active" onclick="ppTab('appts', this)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><polyline points="9 16 12 19 16 14"></polyline></svg>
              Appointments
            </button>
            <button class="portal-tab-btn" onclick="ppTab('rx', this)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
              E-Prescriptions
            </button>
            <button class="portal-tab-btn" onclick="ppTab('notif', this)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
              Notifications
            </button>
          </div>

          <!-- Appointments Tab -->
          <div id="tab-appts">
            <div style="padding: 40px; text-align: center; color: var(--muted);">Loading appointments...</div>
          </div>

          <!-- E-Prescriptions Tab -->
          <div id="tab-rx" style="display:none;">
            <div style="padding: 40px; text-align: center; color: var(--muted);">Loading electronic prescriptions...</div>
          </div>

          <!-- Notifications Tab -->
          <div id="tab-notif" style="display:none;">
            <div style="padding: 40px; text-align: center; color: var(--muted);">Loading notifications...</div>
          </div>
        </div>
      </div>

      <!-- SIDEBAR: WHATSAPP REMINDERS & NOTIFICATIONS -->
      <aside>
        <!-- WhatsApp Reminders Card -->
        <div class="card" style="margin-bottom: 24px;">
          <div style="display:flex; align-items:center; gap:12px; margin-bottom: 12px;">
            <div style="width:40px; height:40px; border-radius:10px; background:var(--success-bg); color:var(--success); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path>
              </svg>
            </div>
            <div>
              <h3 class="card-title" style="font-size:17px; margin-bottom:1px;">Reminders by WhatsApp</h3>
              <p style="font-size:12.5px; color:var(--muted); margin:0;">Real-time updates delivered to your phone</p>
            </div>
          </div>

          <div style="margin-top: 16px;">
            <div class="pref-row">
              <div>
                <div style="font-weight:600; font-size:13.5px; color:var(--navy);">Appointment reminders</div>
                <div style="font-size:12px; color:var(--muted);">24h and 2h before consultation</div>
              </div>
              <label class="switch">
                <input type="checkbox" id="pref-appt" checked onchange="ppSavePref('reminder_appointment', this.checked)">
                <span class="slider"></span>
              </label>
            </div>

            <div class="pref-row">
              <div>
                <div style="font-weight:600; font-size:13.5px; color:var(--navy);">Results ready</div>
                <div style="font-size:12px; color:var(--muted);">Lab tests & imaging availability</div>
              </div>
              <label class="switch">
                <input type="checkbox" id="pref-results" checked onchange="ppSavePref('reminder_results', this.checked)">
                <span class="slider"></span>
              </label>
            </div>

            <div class="pref-row">
              <div>
                <div style="font-weight:600; font-size:13.5px; color:var(--navy);">Prescription ready</div>
                <div style="font-size:12px; color:var(--muted);">Doctor e-prescriptions & refills</div>
              </div>
              <label class="switch">
                <input type="checkbox" id="pref-rx" checked onchange="ppSavePref('reminder_prescription', this.checked)">
                <span class="slider"></span>
              </label>
            </div>

            <div class="pref-row">
              <div>
                <div style="font-weight:600; font-size:13.5px; color:var(--navy);">Payment receipts</div>
                <div style="font-size:12px; color:var(--muted);">MoMo & consultation payment receipts</div>
              </div>
              <label class="switch">
                <input type="checkbox" id="pref-pay" checked onchange="ppSavePref('reminder_payments', this.checked)">
                <span class="slider"></span>
              </label>
            </div>
          </div>
        </div>

        <!-- Recent Notifications Quick List -->
        <div class="card">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 14px;">
            <h3 class="card-title" style="font-size: 17px; margin-bottom: 0;">Recent Notifications</h3>
            <span style="font-size: 12.5px; font-weight: 700; color: var(--primary); cursor: pointer;" onclick="ppTab('notif', document.querySelectorAll('.portal-tab-btn')[2])">View all</span>
          </div>
          <div id="side-notif-list" style="display:flex; flex-direction:column; gap:12px;">
            <div style="font-size:13px; color:var(--muted); padding:10px 0;">Loading alerts...</div>
          </div>
        </div>
      </aside>

    </div>
  </div>
</main>
<?php endif; ?>

<!-- Reschedule Modal -->
<div id="resched-modal" class="modal-overlay">
  <div class="modal-dialog" style="max-width: 480px;">
    <div class="modal-header">
      <h3 class="modal-title">Reschedule Appointment</h3>
      <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('resched-modal').style.display='none'">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
      </button>
    </div>
    <input type="hidden" id="rs-appt-id">
    <input type="hidden" id="rs-doc-id">
    <div class="form-group" style="margin-bottom:14px;">
      <label for="rs-date">Select New Date</label>
      <input class="form-control" id="rs-date" type="date" min="<?= date('Y-m-d') ?>" onchange="rsLoadSlots()">
    </div>
    <div class="form-group" style="margin-bottom:20px;">
      <label for="rs-time">Available Doctor Time Slots</label>
      <select class="form-control" id="rs-time"><option value="">Select date first...</option></select>
    </div>
    <div style="display:flex; gap:10px; justify-content:flex-end;">
      <button class="btn btn-secondary btn-sm" onclick="document.getElementById('resched-modal').style.display='none'">Close</button>
      <button class="btn btn-primary btn-sm" onclick="rsSubmit()">Confirm Reschedule</button>
    </div>
  </div>
</div>

<!-- Virtual Consultation Room Modal -->
<div id="vc-modal" class="modal-overlay">
  <div class="modal-dialog" style="max-width: 780px;">
    <div class="modal-header">
      <div>
        <h3 class="modal-title" id="vc-m-title" style="margin:0;">Virtual Consultation Room</h3>
        <div id="vc-m-sub" style="font-size:13px; color:var(--muted); margin-top:2px;"></div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('vc-modal').style.display='none'">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
      </button>
    </div>
    <div id="vc-m-body">Loading consultation session...</div>
  </div>
</div>

<?php if ($patient): ?>
<script>
function ppEsc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}

function ppTab(name, btn){
  document.querySelectorAll('.portal-tab-btn').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  ['appts','rx','notif'].forEach(t => {
    const el = document.getElementById('tab-' + t);
    if(el) el.style.display = (t === name ? 'block' : 'none');
  });
}

async function ppLoadAppts(){
  const el = document.getElementById('tab-appts');
  try {
    const r = await fetch('portal-api.php?action=my_appointments');
    const j = await r.json();
    const rows = j.data || [];
    if(!rows.length){
      el.innerHTML = `
        <div style="padding: 48px 20px; text-align: center;">
          <div style="width: 54px; height: 54px; border-radius: 50%; background: var(--tint); color: var(--primary); display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          </div>
          <h3 style="font-family:var(--font-heading); font-size:18px; font-weight:700; color:var(--navy); margin-bottom:6px;">No appointments yet</h3>
          <p style="font-size:14px; color:var(--muted); max-width:380px; margin:0 auto 20px;">You have no scheduled physical or virtual consultations at MedLink.</p>
          <a href="book.php" class="btn btn-primary btn-sm">Book an appointment online</a>
        </div>`;
      return;
    }

    el.innerHTML = rows.map(a => {
      const wf = a.workflow_status || a.status;
      let statusClass = 'pill-warn';
      if(['confirmed', 'completed', 'checked_in'].includes(wf)) statusClass = 'pill-success';
      if(['cancelled', 'no_show'].includes(wf)) statusClass = 'pill-danger';

      const docInitials = (a.doctor_name || 'MD').split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase();

      let acts = '';
      if(a.status === 'scheduled'){
        acts += `
          <button class="btn btn-secondary btn-sm" onclick="rsOpen(${a.id},${a.doctor_id},'${a.appointment_date}')">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
            Reschedule
          </button>
          <button class="btn btn-danger btn-sm" onclick="ppCancel(${a.id})">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            Cancel
          </button>`;
      }
      if(a.google_calendar_url){
        acts += `
          <a class="btn btn-secondary btn-sm" href="${a.google_calendar_url}" target="_blank" rel="noopener">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            Google Calendar
          </a>`;
      }
      if(a.mode === 'virtual' && a.virtual_consultation_id){
        if(a.payment_status !== 'paid'){
          acts += `
            <button class="btn btn-secondary btn-sm" onclick="ppPay(${a.id})">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect><line x1="1" y1="10" x2="23" y2="10"></line></svg>
              Pay Fee (${Number(a.consultation_fee).toLocaleString()} RWF)
            </button>`;
        }
        acts += `
          <button class="btn btn-primary btn-sm push-right" onclick="vcOpen(${a.virtual_consultation_id})">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
            Open consultation room
          </button>`;
      }

      return `
        <div class="appt-card">
          <div class="appt-card-header">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
              <span style="font-weight:700; color:var(--navy); font-size:14px; letter-spacing:0.02em;">${ppEsc(a.booking_ref || 'APT-'+a.id)}</span>
              <span class="pill ${statusClass}">${ppEsc(wf.replace(/_/g,' '))}</span>
              ${a.mode === 'virtual' ? '<span class="pill pill-blue"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg> Virtual</span>' : ''}
            </div>
            <div style="display:flex; align-items:center; gap:6px; font-size:13px; color:var(--muted);">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
              <span>${ppEsc(a.appointment_date)} at <strong>${ppEsc((a.appointment_time||'').slice(0,5))}</strong></span>
            </div>
          </div>

          <div class="appt-card-body">
            <div class="appt-doctor-info">
              <div class="doctor-avatar-circle" style="width:44px; height:44px; font-size:14px;">${ppEsc(docInitials)}</div>
              <div>
                <div style="font-weight:700; color:var(--navy); font-size:15px;">Dr. ${ppEsc(a.doctor_name || 'Clinician')}</div>
                <div style="font-size:13px; color:var(--muted);">${ppEsc(a.department_name || 'General Medicine')}</div>
              </div>
            </div>

            <div style="flex:1; min-width:200px;">
              <div style="font-size:12px; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:0.04em; margin-bottom:2px;">Reason / Symptoms</div>
              <div style="font-size:13.5px; color:var(--navy);">${ppEsc(a.reason || 'General consultation')}</div>
            </div>

            ${a.consultation_fee > 0 ? `
              <div style="text-align:right;">
                <div style="font-size:12px; color:var(--muted);">Consultation Fee</div>
                <div style="font-size:15px; font-weight:700; color:var(--navy);">${Number(a.consultation_fee).toLocaleString()} RWF</div>
                <div style="margin-top:2px;">
                  <span class="pill ${a.payment_status === 'paid' ? 'pill-success' : 'pill-warn'}">${ppEsc(a.payment_status)}</span>
                </div>
              </div>` : ''}
          </div>

          ${acts ? `<div class="appt-card-footer">${acts}</div>` : ''}
        </div>`;
    }).join('');
  } catch(e) {
    el.innerHTML = '<div class="alert alert-error">Unable to load appointments. Please check connection.</div>';
  }
}

async function ppCancel(id){
  const reason = prompt('Reason for cancelling (optional):');
  if(reason === null) return;
  const r = await fetch('portal-api.php?action=cancel_appointment', {
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({appointment_id:id, reason})
  });
  const j = await r.json();
  alert(j.message);
  if(j.success) { ppLoadAppts(); ppLoadNotif(); }
}

async function ppPay(id){
  const method = prompt('Enter payment method (mobile_money, card, or bank_transfer):', 'mobile_money');
  if(!method) return;
  const r = await fetch('portal-api.php?action=pay_virtual', {
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({appointment_id:id, payment_method:method})
  });
  const j = await r.json();
  alert(j.message);
  if(j.success){ ppLoadAppts(); ppLoadNotif(); }
}

function rsOpen(apptId, docId, curDate){
  document.getElementById('rs-appt-id').value = apptId;
  document.getElementById('rs-doc-id').value = docId;
  document.getElementById('rs-date').value = curDate;
  document.getElementById('resched-modal').style.display = 'flex';
  rsLoadSlots();
}

async function rsLoadSlots(){
  const docId = document.getElementById('rs-doc-id').value, dt = document.getElementById('rs-date').value;
  const r = await fetch(`portal-api.php?action=slots&doctor_id=${docId}&date=${dt}`);
  const j = await r.json();
  const sel = document.getElementById('rs-time');
  const slots = j.data?.slots || [];
  sel.innerHTML = slots.length ? slots.map(t => `<option value="${t}">${t}</option>`).join('') : '<option value="">No slots available</option>';
}

async function rsSubmit(){
  const apptId = document.getElementById('rs-appt-id').value, dt = document.getElementById('rs-date').value, tm = document.getElementById('rs-time').value;
  if(!tm) return alert('Select a valid time slot.');
  const r = await fetch('portal-api.php?action=reschedule_appointment', {
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({appointment_id:apptId, appointment_date:dt, appointment_time:tm})
  });
  const j = await r.json();
  alert(j.message);
  if(j.success){
    document.getElementById('resched-modal').style.display='none';
    ppLoadAppts();
    ppLoadNotif();
  }
}

async function vcOpen(vcId){
  document.getElementById('vc-modal').style.display = 'flex';
  const r = await fetch('portal-api.php?action=virtual_room&id=' + vcId);
  const j = await r.json();
  if(!j.success) return document.getElementById('vc-m-body').innerHTML = '<div class="alert alert-error">Could not load virtual room.</div>';
  const v = j.data, msgs = v.messages || [];
  document.getElementById('vc-m-title').textContent = 'Virtual Room · ' + (v.booking_ref || '');
  document.getElementById('vc-m-sub').textContent = `Dr. ${v.doctor_name} · ${v.appointment_date} ${(v.appointment_time||'').slice(0,5)} · Status: ${v.status}`;
  
  document.getElementById('vc-m-body').innerHTML = `
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:18px; padding:14px; background:var(--tint-2); border-radius:var(--radius-md); border:1px solid var(--border);">
      <div style="display:flex; align-items:center; gap:8px;">
        <span class="pill pill-blue">${ppEsc(v.channel)} mode</span>
        <span class="pill pill-success">${ppEsc(v.status)}</span>
      </div>
      <a href="${ppEsc(v.meeting_url)}" target="_blank" class="btn btn-primary btn-sm">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
        Join Video / Audio Room
      </a>
    </div>

    ${v.diagnosis || v.treatment_plan || v.follow_up_instructions ? `
      <div class="card" style="background:#F0FDF4; border-color:#BBF7D0; padding:16px; margin-bottom:16px;">
        <div style="font-weight:700; color:#14532D; font-size:14px; margin-bottom:8px;">Doctor's Consultation Assessment</div>
        ${v.diagnosis ? `<div style="font-size:13.5px; margin-bottom:4px;"><strong>Diagnosis:</strong> ${ppEsc(v.diagnosis)}</div>` : ''}
        ${v.treatment_plan ? `<div style="font-size:13.5px; margin-bottom:4px;"><strong>Treatment Plan:</strong> ${ppEsc(v.treatment_plan)}</div>` : ''}
        ${v.recommendation && v.recommendation !== 'none' ? `<div style="font-size:13.5px; margin-bottom:4px;"><strong>Recommendation:</strong> ${ppEsc(v.recommendation.replace(/_/g,' '))}</div>` : ''}
        ${v.follow_up_date ? `<div style="font-size:13.5px;"><strong>Follow-up Date:</strong> ${ppEsc(v.follow_up_date)}</div>` : ''}
      </div>` : ''}

    <div style="font-weight:700; font-size:14px; color:var(--navy); margin-bottom:6px;">Encrypted Clinical Chat</div>
    <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:14px; max-height:260px; overflow-y:auto; margin-bottom:14px;" id="vc-chat-box">
      ${msgs.length ? msgs.map(m => `
        <div style="margin-bottom:10px; font-size:13.5px;">
          <div style="display:flex; justify-content:space-between; margin-bottom:2px;">
            <strong style="color:var(--navy);">${ppEsc(m.sender_name)}</strong>
            <span style="font-size:11.5px; color:var(--muted);">${ppEsc(m.created_at || '')}</span>
          </div>
          <div style="color:var(--navy);">${ppEsc(m.message || '')}</div>
          ${m.attachment_path ? `<div style="margin-top:4px;"><a href="${ppEsc(m.attachment_path)}" target="_blank" style="color:var(--primary); font-weight:600; font-size:12.5px; display:inline-flex; align-items:center; gap:4px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"></path></svg> ${ppEsc(m.attachment_name || 'Attachment')}</a></div>` : ''}
        </div>
      `).join('') : '<div style="color:var(--muted); font-size:13px; text-align:center; padding:12px 0;">No messages yet. Send a question or attach your test report below.</div>'}
    </div>

    <form id="vc-chat-form" style="display:flex; gap:8px; flex-wrap:wrap;" onsubmit="return vcSendMsg(event, ${v.id})">
      <input class="form-control" id="vc-msg-text" placeholder="Type a message or clinical question..." style="flex:1; min-width:200px;">
      <input id="vc-msg-file" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" style="display:none;" onchange="document.getElementById('vc-file-label').textContent = this.files[0] ? this.files[0].name.slice(0,14)+'...' : 'Attach'">
      <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('vc-msg-file').click()" id="vc-file-label">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"></path></svg>
        Attach
      </button>
      <button class="btn btn-primary btn-sm" type="submit">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>
        Send
      </button>
    </form>`;
}

async function vcSendMsg(e, vcId){
  e.preventDefault();
  const textEl = document.getElementById('vc-msg-text');
  const fileEl = document.getElementById('vc-msg-file');
  if(!textEl.value && (!fileEl || !fileEl.files.length)) return;

  const fd = new FormData();
  fd.append('action', 'send_chat');
  fd.append('virtual_consultation_id', vcId);
  fd.append('message', textEl.value);
  if(fileEl && fileEl.files[0]) fd.append('attachment', fileEl.files[0]);

  const r = await fetch('portal-api.php?action=send_chat', {method:'POST', body:fd});
  const j = await r.json();
  if(!j.success) return alert(j.message);
  vcOpen(vcId);
}

async function ppLoadRx(){
  const el = document.getElementById('tab-rx');
  try {
    const r = await fetch('portal-api.php?action=my_prescriptions');
    const j = await r.json();
    const rows = j.data || [];
    if(!rows.length){
      el.innerHTML = `
        <div style="padding: 48px 20px; text-align: center;">
          <div style="width: 54px; height: 54px; border-radius: 50%; background: var(--tint); color: var(--primary); display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
          </div>
          <h3 style="font-family:var(--font-heading); font-size:18px; font-weight:700; color:var(--navy); margin-bottom:6px;">No electronic prescriptions</h3>
          <p style="font-size:14px; color:var(--muted); max-width:380px; margin:0 auto;">When your doctor completes a consultation, your verified digital prescriptions with pharmacy QR tokens will appear here.</p>
        </div>`;
      return;
    }

    el.innerHTML = rows.map(rx => {
      const items = (rx.items || []).map(i => `
        <li style="margin-bottom:4px;">
          <strong style="color:var(--navy);">${ppEsc(i.medicine_name)}</strong> —
          ${ppEsc(i.dosage)}, ${ppEsc(i.frequency)}, ${ppEsc(i.duration)}
          <span style="color:var(--muted); font-size:12.5px;">(Qty: ${i.quantity} ${ppEsc(i.unit)})</span>
        </li>
      `).join('');
      const qrData = encodeURIComponent(`MEDLINK-RX:${rx.prescription_no}:${rx.qr_token || ''}`);

      return `
        <div class="appt-card">
          <div class="appt-card-header">
            <div style="display:flex; align-items:center; gap:8px;">
              <span style="font-weight:700; color:var(--navy); font-size:14px;">${ppEsc(rx.prescription_no)}</span>
              <span class="pill pill-success">${ppEsc(rx.status)}</span>
              ${rx.signed_by_name ? '<span class="pill pill-blue"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg> Digitally Signed</span>' : ''}
            </div>
            <div style="font-size:13px; color:var(--muted);">Date: <strong>${ppEsc(rx.prescription_date)}</strong></div>
          </div>

          <div class="appt-card-body" style="align-items:flex-start;">
            <div style="flex:1;">
              <div style="font-size:14px; color:var(--navy); margin-bottom:6px;">
                Prescribed by <strong>Dr. ${ppEsc(rx.doctor_name)}</strong>
              </div>
              ${rx.diagnosis ? `<div style="font-size:13px; color:var(--muted); margin-bottom:10px;">Diagnosis: <strong style="color:var(--navy);">${ppEsc(rx.diagnosis)}</strong></div>` : ''}
              
              <div style="font-size:12.5px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:0.04em; margin-bottom:6px;">Prescribed Medications</div>
              <ul style="margin:0 0 0 18px; font-size:13.5px; line-height:1.6;">${items}</ul>

              ${rx.shared_with_pharmacy ? `
                <div style="font-size:13px; color:var(--success); margin-top:10px; display:flex; align-items:center; gap:6px; font-weight:600;">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                  Dispatched to pharmacy: <strong>${ppEsc(rx.shared_with_pharmacy)}</strong>
                </div>` : ''}
            </div>

            ${rx.qr_token ? `
              <div style="text-align:center; padding-left:14px;">
                <img alt="Rx Verification QR" width="90" height="90" style="border:1px solid var(--border); border-radius:10px; background:#fff; padding:5px; box-shadow:var(--shadow-sm);" src="https://api.qrserver.com/v1/create-qr-code/?size=100x100&data=${qrData}">
                <div style="font-size:11px; color:var(--muted); margin-top:4px; font-weight:600;">Pharmacy QR</div>
              </div>` : ''}
          </div>

          <div class="appt-card-footer">
            <button class="btn btn-secondary btn-sm" onclick="ppShareRx(${rx.id})">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"></circle><circle cx="6" cy="12" r="3"></circle><circle cx="18" cy="19" r="3"></circle><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line></svg>
              Share with Pharmacy
            </button>
          </div>
        </div>`;
    }).join('');
  } catch(e) {
    el.innerHTML = '<div class="alert alert-error">Unable to load prescriptions.</div>';
  }
}

async function ppShareRx(rxId){
  const ph = prompt('Enter authorized pharmacy name (e.g. Kipharma, MedPlus, Vine Pharmacy):');
  if(!ph) return;
  const r = await fetch('portal-api.php?action=share_prescription', {
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({prescription_id:rxId, pharmacy_name:ph})
  });
  const j = await r.json();
  alert(j.message);
  if(j.success) ppLoadRx();
}

async function ppLoadNotif(){
  const el = document.getElementById('tab-notif');
  const sideEl = document.getElementById('side-notif-list');
  try {
    const r = await fetch('portal-api.php?action=my_notifications');
    const j = await r.json();
    const rows = j.data || [];

    if(!rows.length){
      el.innerHTML = `
        <div style="padding: 48px 20px; text-align: center;">
          <div style="width: 54px; height: 54px; border-radius: 50%; background: var(--tint); color: var(--primary); display: flex; align-items: center; justify-content: center; margin: 0 auto 16px;">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
          </div>
          <h3 style="font-family:var(--font-heading); font-size:18px; font-weight:700; color:var(--navy); margin-bottom:6px;">No notifications yet</h3>
          <p style="font-size:14px; color:var(--muted); max-width:380px; margin:0 auto;">Reminders and clinical alerts will be listed here.</p>
        </div>`;
      if(sideEl) sideEl.innerHTML = '<div style="font-size:13px; color:var(--muted); padding:6px 0;">No new alerts.</div>';
      return;
    }

    el.innerHTML = rows.map(n => `
      <div class="appt-card" style="padding:16px 20px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
          <span class="pill pill-blue">${ppEsc(n.channel)}</span>
          <span style="font-size:12px; color:var(--muted);">${ppEsc(n.created_at)}</span>
        </div>
        <strong style="display:block; font-size:14.5px; color:var(--navy);">${ppEsc(n.subject)}</strong>
        <div style="font-size:13.5px; color:var(--muted); margin-top:4px; line-height:1.5;">${ppEsc(n.body)}</div>
      </div>
    `).join('');

    if(sideEl){
      sideEl.innerHTML = rows.slice(0, 4).map(n => `
        <div style="padding-bottom:10px; border-bottom:1px solid var(--border);">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:2px;">
            <span style="font-size:11px; font-weight:700; text-transform:uppercase; color:var(--primary);">${ppEsc(n.channel)}</span>
            <span style="font-size:11px; color:var(--muted);">${ppEsc((n.created_at||'').slice(5, 16))}</span>
          </div>
          <div style="font-size:13px; font-weight:600; color:var(--navy); line-height:1.3;">${ppEsc(n.subject)}</div>
        </div>
      `).join('');
    }
  } catch(e) {
    el.innerHTML = '<div class="alert alert-error">Unable to load notifications.</div>';
  }
}

async function ppLoadPrefs(){
  try {
    const r = await fetch('portal-api.php?action=get_preferences');
    const j = await r.json();
    if(j.success && j.data){
      const p = j.data;
      if(document.getElementById('pref-appt')) document.getElementById('pref-appt').checked = (p.reminder_appointment != 0);
      if(document.getElementById('pref-results')) document.getElementById('pref-results').checked = (p.reminder_results != 0);
      if(document.getElementById('pref-rx')) document.getElementById('pref-rx').checked = (p.reminder_prescription != 0);
      if(document.getElementById('pref-pay')) document.getElementById('pref-pay').checked = (p.reminder_payments != 0);
    }
  } catch(e){}
}

async function ppSavePref(key, val){
  try {
    await fetch('portal-api.php?action=save_preferences', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({[key]: val ? 1 : 0})
    });
  } catch(e){}
}

// Initial portal data load
ppLoadAppts();
ppLoadRx();
ppLoadNotif();
ppLoadPrefs();
</script>
<?php endif; ?>

<?php public_footer(); ?>
