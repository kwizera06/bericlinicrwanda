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

public_head('Virtual Consultation');
public_nav('virtual');
$h = public_hospital();
?>

<!-- Hero Section -->
<section class="hero-section">
  <div class="container">
    <div class="hero-pill">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 10l5 5-5 5"></path><path d="M4 4v7a4 4 0 0 0 4 4h12"></path></svg>
      <span>Telemedicine &amp; E-Prescription</span>
    </div>
    <h1 class="hero-title">Virtual Consultation</h1>
    <p class="hero-subtitle">Consult authorized doctors at <?= htmlspecialchars($h['name']) ?> remotely through video, audio, or secure chat, with instant electronic prescriptions and follow-up care.</p>
  </div>
</section>

<!-- Main Container with Overlap -->
<main class="main-content hero-overlap">
  <div class="container">

    <!-- Booking Form Container -->
    <div id="vc-card">
      <div id="vc-alert" class="alert alert-error" style="display:none;">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span></span>
      </div>

      <form id="vc-form" class="two-col-layout">
        <!-- Left Column: The 4 Step Cards -->
        <div class="form-steps-col">
          
          <!-- Step 1: Doctor -->
          <div class="step-card">
            <div class="step-card-header">
              <span class="step-num">1</span>
              <div>
                <h2 class="step-title">Choose your doctor</h2>
                <p class="step-sub">Select medical specialty and your preferred clinician.</p>
              </div>
            </div>
            <div class="form-grid">
              <div class="form-group">
                <label for="vc-dept">Specialty / Department</label>
                <?php $selDept = isset($_GET['dept']) ? (int)$_GET['dept'] : 0; ?>
                <select id="vc-dept" class="form-control">
                  <option value="">All Specialties</option>
                  <?php foreach ($depts as $d): ?>
                    <option value="<?= (int)$d['id'] ?>" <?= $selDept === (int)$d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group">
                <label for="vc-doctor">Doctor *</label>
                <?php $selDoc = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0; ?>
                <select id="vc-doctor" class="form-control" required>
                  <option value="">Select a doctor...</option>
                  <?php foreach ($doctors as $doc): ?>
                    <option value="<?= (int)$doc['id'] ?>"
                            data-dept="<?= (int)$doc['department_id'] ?>"
                            data-deptname="<?= htmlspecialchars($doc['department_name']) ?>"
                            data-docname="Dr. <?= htmlspecialchars($doc['name']) ?>"
                            data-fee="<?= (float)$doc['consultation_fee'] ?>"
                            data-insfee="<?= (float)$doc['insurance_fee'] ?>"
                            <?= $selDoc === (int)$doc['id'] ? 'selected' : '' ?>>
                      Dr. <?= htmlspecialchars($doc['name']) ?> (<?= htmlspecialchars($doc['department_name']) ?>) — <?= number_format((float)$doc['consultation_fee']) ?> RWF
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>

          <!-- Step 2: How & When -->
          <div class="step-card">
            <div class="step-card-header">
              <span class="step-num">2</span>
              <div>
                <h2 class="step-title">Choose how and when</h2>
                <p class="step-sub">Pick your consultation format, date, and an open time slot.</p>
              </div>
            </div>

            <!-- Mode Radio Cards -->
            <label style="font-size:12.5px;font-weight:600;color:#36506F;margin-bottom:8px;display:block;">Consultation Mode *</label>
            <div class="mode-cards-grid">
              <div class="mode-card active" onclick="pickMode('video', this)">
                <div class="mode-icon">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
                </div>
                <div class="mode-title">Video Call</div>
                <div class="mode-desc">HD video, audio &amp; chat</div>
              </div>
              <div class="mode-card" onclick="pickMode('audio', this)">
                <div class="mode-icon">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
                </div>
                <div class="mode-title">Audio Call</div>
                <div class="mode-desc">Voice visit &amp; live chat</div>
              </div>
              <div class="mode-card" onclick="pickMode('text', this)">
                <div class="mode-icon">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
                </div>
                <div class="mode-title">Secure Chat</div>
                <div class="mode-desc">Text &amp; medical file share</div>
              </div>
            </div>
            <!-- Hidden channel select keeping original JS synced -->
            <select id="vc-channel" style="display:none;">
              <option value="video" selected>video</option>
              <option value="audio">audio</option>
              <option value="text">text</option>
            </select>

            <div class="form-group" style="margin-top:14px;">
              <label for="vc-date">Consultation Date *</label>
              <input id="vc-date" type="date" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
            </div>

            <div class="form-group" style="margin-top:10px;">
              <label>Available Time Slots *</label>
              <div id="vc-slots" class="slot-grid">
                <div style="grid-column:1/-1;color:var(--muted);font-size:13.5px;padding:8px 0;">Select a doctor and date to view open time slots.</div>
              </div>
              <input type="hidden" id="vc-time" required>
            </div>
          </div>

          <!-- Step 3: Your Details -->
          <div class="step-card">
            <div class="step-card-header">
              <span class="step-num">3</span>
              <div>
                <h2 class="step-title">Your details</h2>
                <p class="step-sub">Enter personal and identification details for your electronic file.</p>
              </div>
            </div>
            <div class="form-grid">
              <div class="form-group">
                <label for="vc-first">First Name *</label>
                <input id="vc-first" class="form-control" required value="<?= htmlspecialchars($row['first_name'] ?? '') ?>" placeholder="e.g. Jean">
              </div>
              <div class="form-group">
                <label for="vc-last">Last Name *</label>
                <input id="vc-last" class="form-control" required value="<?= htmlspecialchars($row['last_name'] ?? '') ?>" placeholder="e.g. Mugisha">
              </div>

              <div class="form-group">
                <label for="vc-dob">Date of Birth *</label>
                <input id="vc-dob" class="form-control" type="date" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($row['date_of_birth'] ?? '') ?>">
              </div>
              <div class="form-group">
                <label for="vc-gender">Gender *</label>
                <select id="vc-gender" class="form-control" required>
                  <option value="male" <?= ($row && ($row['gender'] ?? '') === 'male') ? 'selected' : '' ?>>Male</option>
                  <option value="female" <?= ($row && ($row['gender'] ?? '') === 'female') ? 'selected' : '' ?>>Female</option>
                  <option value="other" <?= ($row && ($row['gender'] ?? '') === 'other') ? 'selected' : '' ?>>Other</option>
                </select>
              </div>

              <div class="form-group">
                <label for="vc-nid">National ID / Passport Number</label>
                <input id="vc-nid" class="form-control" value="<?= htmlspecialchars($row['national_id'] ?? '') ?>" placeholder="16 digits or passport no.">
              </div>
              <div class="form-group">
                <label for="vc-country">Country of Origin / Residence *</label>
                <select id="vc-country" class="form-control" required>
                  <?php foreach ($countries as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>" <?= (($row['country'] ?? 'Rwanda') === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label for="vc-phone">Phone Number (WhatsApp/SMS) *</label>
                <input id="vc-phone" class="form-control" type="tel" required value="<?= htmlspecialchars($row['phone'] ?? '') ?>" placeholder="078x xxx xxx">
              </div>
              <div class="form-group">
                <label for="vc-email">Email Address</label>
                <input id="vc-email" class="form-control" type="email" value="<?= htmlspecialchars($row['email'] ?? '') ?>" placeholder="name@example.com">
              </div>

              <div class="form-group">
                <label for="vc-pno">Patient Number (if registered)</label>
                <input id="vc-pno" class="form-control" value="<?= htmlspecialchars($row['patient_no'] ?? '') ?>" placeholder="Leave blank if new patient">
              </div>
              <div class="form-group">
                <label for="vc-ins">Insurance Provider (optional)</label>
                <select id="vc-ins" class="form-control">
                  <option value="">Self-Pay</option>
                  <?php foreach ($insurances as $ic): ?>
                    <option value="<?= (int)$ic['id'] ?>" <?= ($patientIns && (int)$patientIns['company_id'] === (int)$ic['id']) ? 'selected' : '' ?>>
                      <?= htmlspecialchars($ic['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group col-span-2" id="vc-pol-wrap" style="<?= $patientIns ? '' : 'display:none;' ?>">
                <label for="vc-policy">Insurance Policy / Member Number</label>
                <input id="vc-policy" class="form-control" value="<?= htmlspecialchars($patientIns['policy_number'] ?? '') ?>" placeholder="Enter policy number">
              </div>
            </div>
          </div>

          <!-- Step 4: Payment & Symptoms -->
          <div class="step-card">
            <div class="step-card-header">
              <span class="step-num">4</span>
              <div>
                <h2 class="step-title">Payment and symptoms</h2>
                <p class="step-sub">Select preferred payment method and describe your consultation need.</p>
              </div>
            </div>
            <div class="form-group">
              <label for="vc-pay">Payment Method</label>
              <select id="vc-pay" class="form-control">
                <option value="mobile_money">Mobile Money (MTN / Airtel)</option>
                <option value="card">Debit / Credit Card</option>
                <option value="bank_transfer">Bank Transfer</option>
                <option value="pay_later">Pay Later / Clinic Exception</option>
              </select>
            </div>
            <div class="form-group">
              <label for="vc-reason">Symptoms / What would you like to discuss? *</label>
              <textarea id="vc-reason" class="form-control" required placeholder="Describe your symptoms, questions, or medical concern in detail..."></textarea>
            </div>
            <button class="btn btn-primary btn-block" type="submit" id="vc-submit" style="margin-top:10px;height:52px;font-size:15.5px;">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
              <span>Book Virtual Consultation</span>
            </button>
          </div>

        </div>

        <!-- Right Column: Sidebar (Summary & What to Expect) -->
        <div class="sidebar-col summary-card">
          
          <!-- Booking Summary Card -->
          <div class="card">
            <h3 class="card-title" style="font-size:17px;margin-bottom:16px;">Booking Summary</h3>

            <div class="doctor-preview-box">
              <div class="doctor-avatar-circle" id="sum-doc-avatar">DR</div>
              <div>
                <div id="sum-doc-name" style="font-weight:700;color:var(--navy);font-size:15px;">Select a Doctor</div>
                <div id="sum-doc-spec" style="font-size:13px;color:var(--muted);">Specialty</div>
              </div>
            </div>

            <div class="summary-rows" style="margin-top:16px;">
              <div class="summary-row">
                <span class="label">Date:</span>
                <span class="val" id="sum-date"><?= date('D, d M Y') ?></span>
              </div>
              <div class="summary-row">
                <span class="label">Time:</span>
                <span class="val" id="sum-time">Choose slot</span>
              </div>
              <div class="summary-row">
                <span class="label">Format:</span>
                <span class="val" id="sum-mode">Video Call</span>
              </div>
              <div class="summary-row">
                <span class="label">Payment:</span>
                <span class="val" id="sum-pay">Mobile Money</span>
              </div>
            </div>

            <!-- Fee display (integrated with existing vc-fee-box / vc-fee-amt / vc-fee-note) -->
            <div class="summary-fee-box" id="vc-fee-box" style="margin-top:18px;">
              <div style="font-size:12px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:0.03em;">Applicable Fee</div>
              <div class="summary-fee-amt" id="vc-fee-amt">10,000 RWF</div>
              <div id="vc-fee-note" style="font-size:12.5px;color:var(--muted);margin-top:3px;">Standard self-pay tariff</div>
            </div>

            <div style="margin-top:16px;padding:12px 14px;background:var(--tint);border-radius:10px;font-size:12.5px;color:var(--navy);display:flex;align-items:flex-start;gap:10px;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--primary);flex-shrink:0;margin-top:2px;"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
              <span>A WhatsApp or SMS confirmation with your secure room link will be sent automatically.</span>
            </div>
          </div>

          <!-- What to Expect Card -->
          <div class="card">
            <h3 class="card-title" style="font-size:16px;margin-bottom:14px;">What to expect</h3>
            <ul class="feature-list">
              <li class="feature-item">
                <div class="feature-icon">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                </div>
                <div>
                  <div style="font-weight:700;font-size:13.5px;color:var(--navy);">Private &amp; Secure</div>
                  <div style="font-size:12.5px;color:var(--muted);">End-to-end encrypted direct video &amp; chat session.</div>
                </div>
              </li>
              <li class="feature-item">
                <div class="feature-icon">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                </div>
                <div>
                  <div style="font-weight:700;font-size:13.5px;color:var(--navy);">Digital Prescription</div>
                  <div style="font-size:12.5px;color:var(--muted);">Signed E-Prescription with pharmacy QR verification.</div>
                </div>
              </li>
              <li class="feature-item">
                <div class="feature-icon">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
                </div>
                <div>
                  <div style="font-weight:700;font-size:13.5px;color:var(--navy);">Timely Reminders</div>
                  <div style="font-size:12.5px;color:var(--muted);">Automated 24h &amp; 2h consultation reminders.</div>
                </div>
              </li>
            </ul>
          </div>

        </div>
      </form>
    </div>

    <!-- Success Screen (Keeps all original IDs intact) -->
    <div class="card" id="vc-success" style="display:none;max-width:820px;margin:0 auto;">
      <div class="alert alert-ok">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
        <span>Virtual consultation successfully booked!</span>
      </div>

      <h2 style="font-family:var(--font-heading);font-size:24px;font-weight:800;color:var(--navy);margin-bottom:6px;">Virtual Consultation Confirmed</h2>
      <p style="color:var(--muted);font-size:14.5px;margin-bottom:20px;">Your appointment has been registered on the clinic schedule. Please keep your patient credentials safe.</p>

      <!-- Patient Portal Credentials Box -->
      <div style="background:#F0FDF4;border:2px solid #86EFAC;border-radius:14px;padding:22px;margin:20px 0;">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#16A34A" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>
          <h3 style="margin:0;font-size:17px;color:#14532D;font-weight:700;">Your Patient Portal Login Details</h3>
        </div>
        <p style="font-size:13.5px;color:#166534;margin-bottom:14px;">
          Save this number! You will use your <strong>Patient Number</strong> and registered phone number to log in to your Patient Portal at any time.
        </p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
          <div style="background:#FFFFFF;border:1px solid #BBF7D0;border-radius:10px;padding:12px;">
            <div style="font-size:11px;font-weight:700;color:#15803D;text-transform:uppercase;">Patient Number (Login ID)</div>
            <div id="vc-res-pno" style="font-family:var(--font-heading);font-size:22px;font-weight:800;color:#14532D;margin-top:4px;"></div>
          </div>
          <div style="background:#FFFFFF;border:1px solid #BBF7D0;border-radius:10px;padding:12px;">
            <div style="font-size:11px;font-weight:700;color:#15803D;text-transform:uppercase;">Registered Phone</div>
            <div id="vc-res-phone" style="font-size:16px;font-weight:600;color:#14532D;margin-top:4px;"></div>
          </div>
        </div>
      </div>

      <div id="vc-res-box" style="background:var(--tint-2);border:1px dashed var(--primary);border-radius:14px;padding:20px;margin:20px 0;font-size:14.5px;line-height:1.7;"></div>

      <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:20px;">
        <a id="vc-res-portal" class="btn btn-primary" style="width:auto;" href="patient-portal.php">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path><polyline points="10 17 15 12 10 7"></polyline><line x1="15" y1="12" x2="3" y2="12"></line></svg>
          <span>Open Patient Portal &amp; Consultation Room</span>
        </a>
      </div>
    </div>

  </div>
</main>

<script>
const deptEl = document.getElementById('vc-dept');
const docEl = document.getElementById('vc-doctor');
const dateEl = document.getElementById('vc-date');
const slotsEl = document.getElementById('vc-slots');
const timeEl = document.getElementById('vc-time');
const insEl = document.getElementById('vc-ins');
const polWrap = document.getElementById('vc-pol-wrap');
const feeBox = document.getElementById('vc-fee-box');
const feeAmt = document.getElementById('vc-fee-amt');
const feeNote = document.getElementById('vc-fee-note');
const payEl = document.getElementById('vc-pay');
const allDocs = [...docEl.options].slice(1);

// Sidebar elements
const INS_PRICES = <?= json_encode($insPriceMap) ?>;
const sumDocAvatar = document.getElementById('sum-doc-avatar');
const sumDocName = document.getElementById('sum-doc-name');
const sumDocSpec = document.getElementById('sum-doc-spec');
const sumDate = document.getElementById('sum-date');
const sumTime = document.getElementById('sum-time');
const sumMode = document.getElementById('sum-mode');
const sumPay = document.getElementById('sum-pay');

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

function updateSummary() {
  // Doctor
  const opt = docEl.selectedOptions[0];
  if (opt && opt.value) {
    const docName = opt.dataset.docname || opt.textContent.split('(')[0].trim();
    const deptName = opt.dataset.deptname || 'Specialist';
    sumDocName.textContent = docName;
    sumDocSpec.textContent = deptName;
    // Initials
    const parts = docName.replace(/^Dr\.\s*/i, '').split(' ');
    sumDocAvatar.textContent = (parts[0]?.[0] || 'D') + (parts[1]?.[0] || 'R');
  } else {
    sumDocName.textContent = 'Select a Doctor';
    sumDocSpec.textContent = 'Specialty';
    sumDocAvatar.textContent = 'DR';
  }

  // Date
  if (dateEl.value) {
    const dObj = new Date(dateEl.value + 'T00:00:00');
    sumDate.textContent = isNaN(dObj.getTime()) ? dateEl.value : dObj.toLocaleDateString('en-US', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
  }

  // Time
  sumTime.textContent = timeEl.value ? timeEl.value : 'Choose slot';

  // Mode
  const channel = document.getElementById('vc-channel').value;
  sumMode.textContent = channel === 'video' ? 'Video Call' : (channel === 'audio' ? 'Audio Call' : 'Secure Chat');

  // Payment
  const payMap = {
    mobile_money: 'Mobile Money',
    card: 'Credit / Debit Card',
    bank_transfer: 'Bank Transfer',
    pay_later: 'Pay Later (Exception)'
  };
  sumPay.textContent = payMap[payEl.value] || payEl.value;
}

function updateFee() {
  const opt = docEl.selectedOptions[0];
  const curIns = insEl && insEl.value ? parseInt(insEl.value) : 0;
  if (!opt || !opt.value) {
    feeAmt.textContent = curIns > 0 ? 'Insurance Tariff' : '6,855 RWF';
    feeNote.textContent = curIns > 0 ? 'Selected insurance negotiated rate' : 'Standard private consultation fee';
    updateSummary();
    return;
  }
  const curDept = opt.dataset.dept ? parseInt(opt.dataset.dept) : (deptEl && deptEl.value ? parseInt(deptEl.value) : 0);
  let f = 6855;
  if (INS_PRICES[curIns] && INS_PRICES[curIns][curDept]) {
    f = INS_PRICES[curIns][curDept];
  } else if (opt.dataset.curfee) {
    f = Number(opt.dataset.curfee);
  } else if (opt.dataset.fee) {
    f = Number(opt.dataset.fee);
  }
  feeAmt.textContent = f.toLocaleString() + ' RWF';
  if (curIns > 0) {
    const insName = insEl.options[insEl.selectedIndex]?.text || 'Insurance';
    feeNote.textContent = 'Negotiated ' + insName.trim() + ' rate (copay applies per policy)';
  } else {
    feeNote.textContent = 'Standard private consultation fee';
  }
  updateSummary();
}

function pickMode(mode, card) {
  document.querySelectorAll('.mode-card').forEach(c => c.classList.remove('active'));
  card.classList.add('active');
  document.getElementById('vc-channel').value = mode;
  updateSummary();
}

deptEl.addEventListener('change', () => {
  refreshDocDropdown();
  updateFee();
});

insEl.addEventListener('change', () => {
  polWrap.style.display = insEl.value ? 'flex' : 'none';
  refreshDocDropdown();
  updateFee();
});

payEl.addEventListener('change', updateSummary);

async function loadSlots() {
  updateFee();
  const docId = docEl.value, dt = dateEl.value;
  timeEl.value = '';
  sumTime.textContent = 'Choose slot';
  if (!docId || !dt) {
    slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--muted);font-size:13.5px;padding:8px 0;">Select a doctor and date to view open time slots.</div>';
    return;
  }
  slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--muted);font-size:13.5px;padding:8px 0;">Checking doctor availability...</div>';
  try {
    const r = await fetch(`portal-api.php?action=slots&doctor_id=${encodeURIComponent(docId)}&date=${encodeURIComponent(dt)}&duration=30`);
    const j = await r.json();
    const list = j.data?.slots || [];
    if (!list.length) {
      slotsEl.innerHTML = `<div style="grid-column:1/-1;color:var(--danger);font-size:13.5px;padding:8px 0;">${j.data?.reason || 'No available slots on this date.'}</div>`;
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
        updateSummary();
      };
      slotsEl.appendChild(b);
    });
  } catch (e) {
    slotsEl.innerHTML = '<div style="grid-column:1/-1;color:var(--danger);font-size:13.5px;">Could not connect to availability service.</div>';
  }
}

docEl.addEventListener('change', loadSlots);
dateEl.addEventListener('change', () => {
  updateSummary();
  loadSlots();
});

document.getElementById('vc-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const alertEl = document.getElementById('vc-alert');
  alertEl.style.display = 'none';
  if (!timeEl.value) {
    alertEl.querySelector('span').textContent = 'Please select an available consultation time slot in Step 2.';
    alertEl.style.display = 'flex';
    document.getElementById('vc-slots').scrollIntoView({ behavior: 'smooth', block: 'center' });
    return;
  }
  const btn = document.getElementById('vc-submit');
  btn.disabled = true;
  btn.innerHTML = '<span>Processing booking...</span>';
  try {
    const payVal = document.getElementById('vc-pay').value;
    const payload = {
      mode: 'virtual',
      source: 'portal',
      channel: document.getElementById('vc-channel').value,
      department_id: deptEl.value || null,
      doctor_id: docEl.value,
      appointment_date: dateEl.value,
      appointment_time: timeEl.value,
      duration_min: 30,
      first_name: document.getElementById('vc-first').value.trim(),
      last_name: document.getElementById('vc-last').value.trim(),
      date_of_birth: document.getElementById('vc-dob').value,
      gender: document.getElementById('vc-gender').value,
      national_id: document.getElementById('vc-nid').value.trim(),
      country: document.getElementById('vc-country').value,
      phone: document.getElementById('vc-phone').value.trim(),
      email: document.getElementById('vc-email').value.trim(),
      patient_no: document.getElementById('vc-pno').value.trim(),
      insurance_company_id: insEl.value || null,
      insurance_policy_no: document.getElementById('vc-policy').value.trim(),
      payment_method: payVal === 'pay_later' ? null : payVal,
      pay_now: payVal !== 'pay_later',
      reason: document.getElementById('vc-reason').value.trim()
    };
    const r = await fetch('portal-api.php?action=book', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const j = await r.json();
    if (!j.success) {
      alertEl.querySelector('span').textContent = j.message || 'Booking failed.';
      alertEl.style.display = 'flex';
      loadSlots();
      return;
    }
    const d = j.data;
    document.getElementById('vc-card').style.display = 'none';
    document.getElementById('vc-success').style.display = 'block';
    document.getElementById('vc-res-pno').textContent = d.patient_no || 'Registered on file';
    document.getElementById('vc-res-phone').textContent = d.patient_phone || document.getElementById('vc-phone').value;
    document.getElementById('vc-res-box').innerHTML = `
      <div style="margin-bottom:8px;"><strong>Booking Reference:</strong> <span style="font-family:monospace;font-weight:700;background:#E3EFFC;color:#1A6FCB;padding:2px 8px;border-radius:6px;">${d.booking_ref}</span></div>
      <div style="margin-bottom:8px;"><strong>Doctor:</strong> Dr. ${d.doctor_name}</div>
      <div style="margin-bottom:8px;"><strong>Date &amp; Time:</strong> ${d.appointment_date} at ${d.appointment_time}</div>
      <div style="margin-bottom:8px;"><strong>Consultation Fee:</strong> ${Number(d.consultation_fee).toLocaleString()} RWF <span class="pill pill-success" style="margin-left:6px;">${d.payment_status.toUpperCase()}</span></div>
      <div style="margin-top:12px;padding-top:12px;border-top:1px dashed var(--border);"><strong>Video Meeting Room:</strong> <a href="${d.meeting_url}" target="_blank" rel="noopener" style="color:var(--primary);font-weight:600;text-decoration:underline;">${d.meeting_url}</a></div>
    `;
    if (d.patient_no) {
      document.getElementById('vc-res-portal').href = `patient-portal.php?patient_no=${encodeURIComponent(d.patient_no)}&phone=${encodeURIComponent(d.patient_phone || document.getElementById('vc-phone').value)}`;
    }
    window.scrollTo({ top: 120, behavior: 'smooth' });
  } catch (err) {
    alertEl.querySelector('span').textContent = 'Network error while booking. Please try again.';
    alertEl.style.display = 'flex';
  } finally {
    btn.disabled = false;
    btn.innerHTML = `
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
      <span>Book Virtual Consultation</span>
    `;
  }
});

// Initial summary populate
updateSummary();
if (deptEl.value) {
  deptEl.dispatchEvent(new Event('change'));
}
if (docEl.value) {
  docEl.dispatchEvent(new Event('change'));
}
</script>
<?php public_footer(); ?>
