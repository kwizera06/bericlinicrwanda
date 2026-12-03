<?php
require_once __DIR__ . '/includes/session.php';
app_session_start();
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/public_chrome.php';
require_once __DIR__ . '/includes/portal_booking.php';

portal_ensure_schema($pdo);
$depts = pb_departments($pdo);
$doctors = pb_doctors($pdo);
$insurances = pb_insurance_companies($pdo);
$countries = pb_countries();

// Dynamic matrix of consultation prices by Insurance ID => Department ID
$insPriceMap = [0 => []]; // 0 = Self-pay / Private
foreach ($depts as $d) {
    $insPriceMap[0][(int)$d['id']] = pb_consultation_fee($pdo, (int)$d['id'], null);
}
foreach ($insurances as $ic) {
    $insPriceMap[(int)$ic['id']] = [];
    foreach ($depts as $d) {
        $insPriceMap[(int)$ic['id']][(int)$d['id']] = pb_consultation_fee($pdo, (int)$d['id'], (int)$ic['id']);
    }
}

$row = null;
$patientIns = null;
if (!empty($_SESSION['portal_patient_id'])) {
    $pid = (int)$_SESSION['portal_patient_id'];
    $p = $pdo->prepare('SELECT id, first_name, last_name, phone, email, patient_no, gender, date_of_birth, national_id, country FROM patients WHERE id = ?');
    $p->execute([$pid]);
    $row = $p->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($row) {
        $insSt = $pdo->prepare("SELECT company_id, policy_number FROM patient_insurance WHERE patient_id = ? AND status = 'active' ORDER BY is_primary DESC, id DESC LIMIT 1");
        $insSt->execute([$pid]);
        $patientIns = $insSt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

public_head('Book Doctor Appointment · MedLink');
public_nav('book');
$h = public_hospital();
?>

<!-- HERO SECTION -->
<section class="hero-section">
  <div class="container">
    <div class="hero-pill">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
        <line x1="16" y1="2" x2="16" y2="6"></line>
        <line x1="8" y1="2" x2="8" y2="6"></line>
        <line x1="3" y1="10" x2="21" y2="10"></line>
      </svg>
      Module 5 · Outpatient Scheduling
    </div>
    <h1 class="hero-title">Book an In-Person Doctor Appointment</h1>
    <p class="hero-subtitle">
      Select your preferred department, doctor, and live available time slot at <?= htmlspecialchars($h['name']) ?>. Instant booking reference and automatic reminders.
    </p>
  </div>
</section>

<!-- MAIN CONTENT -->
<main class="main-content hero-overlap">
  <div class="container">
    
    <!-- Success Confirmation View -->
    <div class="card" id="bk-success" style="display:none; max-width:820px; margin:0 auto; padding:36px;">
      <div class="alert alert-ok">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
        <span>Your appointment request has been successfully recorded!</span>
      </div>

      <h2 style="font-family:var(--font-heading); font-size:26px; font-weight:800; color:var(--navy); margin-bottom:12px;">Booking Confirmation</h2>

      <!-- Patient Portal Credentials Box -->
      <div style="background:#F0FDF4; border:1.5px solid #86EFAC; border-radius:var(--radius-md); padding:24px; margin:22px 0;">
        <div style="display:flex; align-items:center; gap:12px; margin-bottom:8px;">
          <div style="width:38px; height:38px; border-radius:10px; background:#DCFCE7; color:#15803D; display:flex; align-items:center; justify-content:center;">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"></rect><circle cx="9" cy="10" r="2"></circle><line x1="15" y1="8" x2="17" y2="8"></line><line x1="15" y1="12" x2="17" y2="12"></line><line x1="7" y1="16" x2="17" y2="16"></line></svg>
          </div>
          <div>
            <h3 style="font-family:var(--font-heading); margin:0; font-size:17px; font-weight:700; color:#14532D;">Your Patient Portal Login Credentials</h3>
            <div style="font-size:12.5px; color:#15803D;">Keep this handy to check appointment status and doctor notes</div>
          </div>
        </div>
        <p style="font-size:13.5px; color:#166534; margin-bottom:16px;">
          Use your <strong>Patient Number</strong> and registered phone number to sign in to the Patient Portal at any time.
        </p>
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:14px;">
          <div style="background:#FFFFFF; border:1px solid #BBF7D0; border-radius:10px; padding:14px 16px;">
            <div style="font-size:11.5px; font-weight:700; color:#15803D; text-transform:uppercase; letter-spacing:0.04em;">Patient Number (Login ID)</div>
            <div id="res-pno" style="font-family:var(--font-heading); font-size:24px; font-weight:800; color:#14532D; margin-top:4px;"></div>
          </div>
          <div style="background:#FFFFFF; border:1px solid #BBF7D0; border-radius:10px; padding:14px 16px;">
            <div style="font-size:11.5px; font-weight:700; color:#15803D; text-transform:uppercase; letter-spacing:0.04em;">Registered Phone</div>
            <div id="res-phone" style="font-family:var(--font-heading); font-size:18px; font-weight:700; color:#14532D; margin-top:8px;"></div>
          </div>
        </div>
      </div>

      <!-- Booking Reference Box -->
      <div style="background:var(--tint-2); border:1.5px dashed var(--primary); border-radius:var(--radius-md); padding:22px; margin:22px 0;">
        <div style="font-size:12px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:0.04em;">Appointment Reference</div>
        <div id="res-ref" style="font-family:var(--font-heading); font-size:28px; font-weight:800; color:var(--primary); letter-spacing:0.02em; margin-top:2px;"></div>
        <div id="res-details" style="margin-top:14px; font-size:14px; color:var(--navy); line-height:1.65;"></div>
      </div>

      <div style="display:flex; gap:12px; flex-wrap:wrap; margin-top:24px;">
        <a id="res-portal" class="btn btn-primary" href="patient-portal.php">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
          Open Patient Portal
        </a>
        <a id="res-gcal" class="btn btn-secondary" target="_blank" rel="noopener">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          Add to Google Calendar
        </a>
      </div>
    </div>

    <!-- Two-Column Layout (Form on Left, Live Summary on Right) -->
    <div class="two-col-layout" id="booking-card">
      
      <!-- FORM COLUMN (4 Step Cards) -->
      <div>
        <div id="bk-alert" class="alert alert-error" style="display:none;">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
          <span></span>
        </div>

        <form id="bk-form">

          <!-- STEP 1: Choose Doctor -->
          <div class="step-card">
            <div class="step-card-header">
              <div class="step-num">1</div>
              <div>
                <h2 class="step-title">Choose your doctor</h2>
                <div class="step-sub">Select the medical specialty and doctor you wish to consult.</div>
              </div>
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label for="bk-dept">Department / Specialty</label>
                <?php $selDept = isset($_GET['dept']) ? (int)$_GET['dept'] : 0; ?>
                <select class="form-control" id="bk-dept">
                  <option value="">All Departments</option>
                  <?php foreach ($depts as $d): ?>
                    <option value="<?= (int)$d['id'] ?>" <?= $selDept === (int)$d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label for="bk-doctor">Doctor *</label>
                <?php $selDoc = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0; ?>
                <select class="form-control" id="bk-doctor" required>
                  <option value="">Select a doctor...</option>
                  <?php foreach ($doctors as $doc): ?>
                    <option value="<?= (int)$doc['id'] ?>" 
                            data-dept="<?= (int)$doc['department_id'] ?>" 
                            data-fee="<?= (float)$doc['consultation_fee'] ?>" 
                            data-docname="Dr. <?= htmlspecialchars($doc['name']) ?> (<?= htmlspecialchars($doc['department_name']) ?>)"
                            <?= $selDoc === (int)$doc['id'] ? 'selected' : '' ?>>
                      Dr. <?= htmlspecialchars($doc['name']) ?> (<?= htmlspecialchars($doc['department_name']) ?>) — <?= number_format((float)$doc['consultation_fee']) ?> RWF
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>

          <!-- STEP 2: Choose Date & Time -->
          <div class="step-card">
            <div class="step-card-header">
              <div class="step-num">2</div>
              <div>
                <h2 class="step-title">Choose date &amp; time</h2>
                <div class="step-sub">View only live open slots based on doctor schedules, leave, and existing bookings.</div>
              </div>
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label for="bk-date">Appointment Date *</label>
                <input class="form-control" id="bk-date" type="date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
              </div>

              <div class="form-group">
                <label for="bk-duration">Consultation Duration</label>
                <select class="form-control" id="bk-duration">
                  <option value="30" selected>30 minutes (Standard)</option>
                  <option value="15">15 minutes (Follow-up)</option>
                  <option value="45">45 minutes (Comprehensive)</option>
                </select>
              </div>
            </div>

            <div class="form-group" style="margin-top:10px;">
              <label>Available Time Slots *</label>
              <div id="bk-slots" class="slot-grid">
                <div style="grid-column:1/-1; color:var(--muted); font-size:13.5px; padding:8px 0;">Select a doctor and date to view available time slots.</div>
              </div>
              <input type="hidden" id="bk-time" required>
            </div>
          </div>

          <!-- STEP 3: Your Details -->
          <div class="step-card">
            <div class="step-card-header">
              <div class="step-num">3</div>
              <div>
                <h2 class="step-title">Your personal details</h2>
                <div class="step-sub">Used to link your medical records and dispatch booking reminders.</div>
              </div>
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label for="bk-first">First Name *</label>
                <input class="form-control" id="bk-first" required value="<?= htmlspecialchars($row['first_name'] ?? '') ?>" placeholder="e.g. Jean">
              </div>

              <div class="form-group">
                <label for="bk-last">Last Name *</label>
                <input class="form-control" id="bk-last" required value="<?= htmlspecialchars($row['last_name'] ?? '') ?>" placeholder="e.g. Mugisha">
              </div>

              <div class="form-group">
                <label for="bk-dob">Date of Birth *</label>
                <input class="form-control" id="bk-dob" type="date" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($row['date_of_birth'] ?? '') ?>">
              </div>

              <div class="form-group">
                <label for="bk-gender">Gender *</label>
                <select class="form-control" id="bk-gender" required>
                  <option value="male" <?= ($row && ($row['gender'] ?? '') === 'male') ? 'selected' : '' ?>>Male</option>
                  <option value="female" <?= ($row && ($row['gender'] ?? '') === 'female') ? 'selected' : '' ?>>Female</option>
                  <option value="other" <?= ($row && ($row['gender'] ?? '') === 'other') ? 'selected' : '' ?>>Other</option>
                </select>
              </div>

              <div class="form-group">
                <label for="bk-nid">National ID or Passport Number</label>
                <input class="form-control" id="bk-nid" value="<?= htmlspecialchars($row['national_id'] ?? '') ?>" placeholder="16-digit ID or Passport">
              </div>

              <div class="form-group">
                <label for="bk-country">Country of Residence *</label>
                <select class="form-control" id="bk-country" required>
                  <?php foreach ($countries as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>" <?= (($row['country'] ?? 'Rwanda') === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label for="bk-phone">Phone Number (WhatsApp / SMS) *</label>
                <input class="form-control" id="bk-phone" type="tel" required value="<?= htmlspecialchars($row['phone'] ?? '') ?>" placeholder="0788 123 456">
              </div>

              <div class="form-group">
                <label for="bk-email">Email Address (Optional)</label>
                <input class="form-control" id="bk-email" type="email" value="<?= htmlspecialchars($row['email'] ?? '') ?>" placeholder="name@example.com">
              </div>

              <div class="form-group">
                <label for="bk-pno">Patient Number (If previously registered)</label>
                <input class="form-control" id="bk-pno" value="<?= htmlspecialchars($row['patient_no'] ?? '') ?>" placeholder="Leave blank if new patient">
              </div>

              <div class="form-group">
                <label for="bk-ins">Insurance Provider (Optional)</label>
                <select class="form-control" id="bk-ins">
                  <option value="">Self-Pay / Private</option>
                  <?php foreach ($insurances as $ic): ?>
                    <option value="<?= (int)$ic['id'] ?>" <?= ($patientIns && (int)$patientIns['company_id'] === (int)$ic['id']) ? 'selected' : '' ?>>
                      <?= htmlspecialchars($ic['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group col-span-2" id="bk-policy-wrap" style="<?= $patientIns ? '' : 'display:none;' ?>">
                <label for="bk-policy">Insurance Policy / Card Number</label>
                <input class="form-control" id="bk-policy" value="<?= htmlspecialchars($patientIns['policy_number'] ?? '') ?>" placeholder="Enter insurance member / policy ID">
              </div>
            </div>
          </div>

          <!-- STEP 4: Reason for Consultation -->
          <div class="step-card">
            <div class="step-card-header">
              <div class="step-num">4</div>
              <div>
                <h2 class="step-title">Reason for consultation</h2>
                <div class="step-sub">Help the clinician prepare for your appointment.</div>
              </div>
            </div>

            <div class="form-group">
              <label for="bk-reason">Describe your symptoms or reason for visit *</label>
              <textarea class="form-control" id="bk-reason" required placeholder="Please describe what you are feeling, duration of symptoms, or medical service requested..."></textarea>
            </div>

            <div style="margin-top:20px;">
              <button class="btn btn-primary btn-block" type="submit" id="bk-submit" style="height:52px; font-size:15px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                  <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                Confirm Online Appointment Booking
              </button>
            </div>
          </div>

        </form>
      </div>

      <!-- SIDEBAR SUMMARY COLUMN -->
      <aside class="summary-card">
        <!-- Live Booking Summary Card -->
        <div class="card">
          <h3 class="card-title">Booking Summary</h3>
          <div class="card-subtitle">In-person Outpatient Consultation</div>

          <!-- Doctor Preview Box -->
          <div class="doctor-preview-box">
            <div class="doctor-avatar-circle" id="sum-doc-avatar">MD</div>
            <div>
              <div style="font-weight:700; color:var(--navy); font-size:15px;" id="sum-doc-name">Select Doctor</div>
              <div style="font-size:13px; color:var(--muted);" id="sum-doc-dept">All Departments</div>
            </div>
          </div>

          <!-- Summary Rows -->
          <div class="summary-rows" style="margin-top:16px;">
            <div class="summary-row">
              <span class="label">Date</span>
              <span class="val" id="sum-date"><?= date('M j, Y') ?></span>
            </div>
            <div class="summary-row">
              <span class="label">Time</span>
              <span class="val" id="sum-time">Select a slot</span>
            </div>
            <div class="summary-row">
              <span class="label">Mode</span>
              <span class="val">In-Person (Outpatient)</span>
            </div>
            <div class="summary-row">
              <span class="label">Duration</span>
              <span class="val" id="sum-duration">30 minutes</span>
            </div>
          </div>

          <!-- Fee Box -->
          <div class="summary-fee-box">
            <div style="font-size:12px; color:var(--muted); font-weight:600; text-transform:uppercase; letter-spacing:0.04em;">Consultation Fee</div>
            <div class="summary-fee-amt" id="sum-fee">10,000 RWF</div>
            <div style="font-size:12px; color:var(--muted); margin-top:4px;" id="sum-fee-note">Payable at clinic reception or covered by insurance</div>
          </div>

          <div style="margin-top:16px; font-size:12.5px; color:var(--muted); line-height:1.5;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline; vertical-align:-2px; margin-right:4px; color:var(--primary);"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
            A WhatsApp / SMS reminder will be sent 24h and 2h before your scheduled time.
          </div>
        </div>

        <!-- What to Expect Card -->
        <div class="card">
          <h3 class="card-title" style="font-size:17px; margin-bottom:14px;">Clinic Outpatient Standards</h3>
          <ul class="feature-list">
            <li class="feature-item">
              <div class="feature-icon">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
              </div>
              <div>
                <strong style="color:var(--navy); font-size:13.5px;">Fast Reception Check-In</strong>
                <p style="font-size:12.5px; color:var(--muted); margin:2px 0 0;">Show your booking reference at the front desk to immediately begin your visit triage.</p>
              </div>
            </li>
            <li class="feature-item">
              <div class="feature-icon">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
              </div>
              <div>
                <strong style="color:var(--navy); font-size:13.5px;">Google Calendar Sync</strong>
                <p style="font-size:12.5px; color:var(--muted); margin:2px 0 0;">Add confirmed appointments straight to your personal Google Calendar with one click.</p>
              </div>
            </li>
            <li class="feature-item">
              <div class="feature-icon">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
              </div>
              <div>
                <strong style="color:var(--navy); font-size:13.5px;">Registered File Continuity</strong>
                <p style="font-size:12.5px; color:var(--muted); margin:2px 0 0;">Your visit connects to your permanent patient file number for full medical continuity.</p>
              </div>
            </li>
          </ul>
        </div>
      </aside>

    </div>
  </div>
</main>

<script>
const INS_PRICES = <?= json_encode($insPriceMap) ?>;
const deptEl = document.getElementById('bk-dept');
const docEl = document.getElementById('bk-doctor');
const dateEl = document.getElementById('bk-date');
const durEl = document.getElementById('bk-duration');
const slotsEl = document.getElementById('bk-slots');
const timeEl = document.getElementById('bk-time');
const insEl = document.getElementById('bk-ins');
const polWrap = document.getElementById('bk-policy-wrap');
const allDocs = [...docEl.options].slice(1);

function refreshDocDropdown(){
  const curIns = insEl && insEl.value ? parseInt(insEl.value) : 0;
  const d = deptEl.value;
  const prevVal = docEl.value;
  docEl.innerHTML = '<option value="">Select a doctor...</option>';
  allDocs.filter(o => !d || o.dataset.dept === d).forEach(o => {
    const clone = o.cloneNode(true);
    const deptId = parseInt(clone.dataset.dept || 0);
    const baseName = clone.dataset.docname || clone.text.split('—')[0].trim();
    clone.dataset.docname = baseName;
    const fee = (INS_PRICES[curIns] && INS_PRICES[curIns][deptId]) ? INS_PRICES[curIns][deptId] : (clone.dataset.fee ? Number(clone.dataset.fee) : 6855);
    clone.dataset.curfee = fee;
    clone.textContent = baseName + ' — ' + fee.toLocaleString() + ' RWF';
    if(clone.value === prevVal) clone.selected = true;
    docEl.appendChild(clone);
  });
}

function updateLiveSummary(){
  const selDoc = docEl.options[docEl.selectedIndex];
  const curIns = insEl && insEl.value ? parseInt(insEl.value) : 0;

  if(selDoc && selDoc.value){
    const rawText = selDoc.dataset.docname || selDoc.text.split('—')[0].trim();
    const nameText = rawText.replace(/Dr\.\s*/,'').replace(/\s*\(.*\)/,'').trim();
    document.getElementById('sum-doc-name').textContent = 'Dr. ' + nameText;
    const initials = nameText.split(' ').map(n=>n[0]).slice(0,2).join('').toUpperCase();
    document.getElementById('sum-doc-avatar').textContent = initials || 'MD';
    const deptMatch = rawText.match(/\((.*?)\)/);
    document.getElementById('sum-doc-dept').textContent = deptMatch ? deptMatch[1] : 'Specialist';
    
    const curDept = selDoc.dataset.dept ? parseInt(selDoc.dataset.dept) : (deptEl && deptEl.value ? parseInt(deptEl.value) : 0);
    let fee = 6855;
    if (INS_PRICES[curIns] && INS_PRICES[curIns][curDept]) {
      fee = INS_PRICES[curIns][curDept];
    } else if (selDoc.dataset.curfee) {
      fee = Number(selDoc.dataset.curfee);
    } else if (selDoc.dataset.fee) {
      fee = Number(selDoc.dataset.fee);
    }
    document.getElementById('sum-fee').textContent = fee.toLocaleString() + ' RWF';

    const feeNoteEl = document.getElementById('sum-fee-note');
    if (feeNoteEl) {
      if (curIns > 0) {
        const insName = insEl.options[insEl.selectedIndex]?.text || 'Insurance';
        feeNoteEl.textContent = 'Negotiated ' + insName.trim() + ' rate (copay applies per policy)';
      } else {
        feeNoteEl.textContent = 'Payable at clinic reception or covered by insurance';
      }
    }
  } else {
    document.getElementById('sum-doc-name').textContent = 'Select Doctor';
    document.getElementById('sum-doc-avatar').textContent = 'MD';
    document.getElementById('sum-doc-dept').textContent = 'All Departments';
    document.getElementById('sum-fee').textContent = curIns > 0 ? 'Insurance Tariff' : '10,000 RWF';
  }

  if(dateEl.value){
    const parts = dateEl.value.split('-');
    if(parts.length === 3){
      const d = new Date(parts[0], parts[1]-1, parts[2]);
      document.getElementById('sum-date').textContent = d.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'});
    }
  }

  document.getElementById('sum-time').textContent = timeEl.value || 'Select a slot';
  document.getElementById('sum-duration').textContent = (durEl.value || 30) + ' minutes';
}

deptEl.addEventListener('change', () => {
  refreshDocDropdown();
  slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--muted);font-size:13.5px;padding:8px 0;">Select a doctor and date to view available time slots.</div>';
  timeEl.value = '';
  updateLiveSummary();
});

insEl.addEventListener('change', () => {
  polWrap.style.display = insEl.value ? 'flex' : 'none';
  refreshDocDropdown();
  updateLiveSummary();
});

async function loadSlots() {
  const docId = docEl.value, dt = dateEl.value, dur = durEl.value;
  timeEl.value = '';
  updateLiveSummary();
  if (!docId || !dt) return;
  slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--muted);font-size:13.5px;padding:8px 0;">Checking live doctor schedules...</div>';
  try {
    const r = await fetch(`portal-api.php?action=slots&doctor_id=${encodeURIComponent(docId)}&date=${encodeURIComponent(dt)}&duration=${encodeURIComponent(dur)}`);
    const j = await r.json();
    const list = j.data?.slots || [];
    if (!list.length) {
      slotsEl.innerHTML = `<div style="grid-column:1/-1;color:var(--danger);font-size:13.5px;padding:8px 0;">${j.data?.reason || 'No slots available on this date. Please pick another date.'}</div>`;
      return;
    }
    slotsEl.innerHTML = '';
    list.forEach(t => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'slot-btn';
      b.textContent = t;
      b.onclick = () => {
        slotsEl.querySelectorAll('.slot-btn').forEach(x => x.classList.remove('active'));
        b.classList.add('active');
        timeEl.value = t;
        updateLiveSummary();
      };
      slotsEl.appendChild(b);
    });
  } catch (e) {
    slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--danger);font-size:13.5px;">Could not load slots. Please check your connection.</div>';
  }
}

docEl.addEventListener('change', loadSlots);
dateEl.addEventListener('change', loadSlots);
durEl.addEventListener('change', loadSlots);

document.getElementById('bk-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = document.getElementById('bk-alert');
  alertEl.style.display = 'none';
  if (!timeEl.value) {
    alertEl.querySelector('span').textContent = 'Please select an available time slot above.';
    alertEl.style.display = 'flex';
    alertEl.scrollIntoView({behavior:'smooth', block:'center'});
    return;
  }
  const btn = document.getElementById('bk-submit');
  btn.disabled = true;
  btn.innerHTML = '<svg class="spinner" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="animation:spin 1s linear infinite;"><path d="M21 12a9 9 0 1 1-6.219-8.56"></path></svg> Recording booking...';
  try {
    const payload = {
      mode: 'in_person',
      source: 'portal',
      department_id: deptEl.value || null,
      doctor_id: docEl.value,
      appointment_date: dateEl.value,
      appointment_time: timeEl.value,
      duration_min: durEl.value,
      first_name: document.getElementById('bk-first').value.trim(),
      last_name: document.getElementById('bk-last').value.trim(),
      date_of_birth: document.getElementById('bk-dob').value,
      gender: document.getElementById('bk-gender').value,
      national_id: document.getElementById('bk-nid').value.trim(),
      country: document.getElementById('bk-country').value,
      phone: document.getElementById('bk-phone').value.trim(),
      email: document.getElementById('bk-email').value.trim(),
      patient_no: document.getElementById('bk-pno').value.trim(),
      insurance_company_id: insEl.value || null,
      insurance_policy_no: document.getElementById('bk-policy').value.trim(),
      reason: document.getElementById('bk-reason').value.trim()
    };
    const r = await fetch('portal-api.php?action=book', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const j = await r.json();
    if (!j.success) {
      alertEl.querySelector('span').textContent = j.message || 'Could not complete booking.';
      alertEl.style.display = 'flex';
      loadSlots();
      return;
    }
    const d = j.data;
    document.getElementById('booking-card').style.display = 'none';
    document.getElementById('bk-success').style.display = 'block';
    document.getElementById('res-pno').textContent = d.patient_no || 'Registered';
    document.getElementById('res-phone').textContent = d.patient_phone || document.getElementById('bk-phone').value;
    document.getElementById('res-ref').textContent = d.booking_ref;
    document.getElementById('res-details').innerHTML = `
      <strong>Doctor:</strong> Dr. ${d.doctor_name}<br>
      <strong>Date &amp; Time:</strong> ${d.appointment_date} at ${d.appointment_time}<br>
      <strong>Status:</strong> ${d.workflow_status.replace(/_/g, ' ')} (Reception is notified)
    `;
    const gStart = d.appointment_date.replaceAll('-', '') + 'T' + d.appointment_time.replace(':', '') + '00';
    document.getElementById('res-gcal').href = `https://calendar.google.com/calendar/render?action=TEMPLATE&text=${encodeURIComponent('MedLink Appointment ' + d.booking_ref)}&dates=${gStart}/${gStart}`;
    if (d.patient_no) {
      document.getElementById('res-portal').href = `patient-portal.php?patient_no=${encodeURIComponent(d.patient_no)}&phone=${encodeURIComponent(d.patient_phone || document.getElementById('bk-phone').value)}`;
    }
    window.scrollTo({top: 0, behavior: 'smooth'});
  } catch (err) {
    alertEl.querySelector('span').textContent = 'Network error. Please try again.';
    alertEl.style.display = 'flex';
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg> Confirm Online Appointment Booking';
  }
});

updateLiveSummary();
if (deptEl.value) {
  deptEl.dispatchEvent(new Event('change'));
}
if (docEl.value) {
  docEl.dispatchEvent(new Event('change'));
}
</script>

<style>
@keyframes spin { 100% { transform: rotate(360deg); } }
</style>

<?php public_footer(); ?>
