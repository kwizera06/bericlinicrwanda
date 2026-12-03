<?php
/**
 * BERI CLINIC — public landing page.
 * All page content lives in the arrays below so it is easy to update.
 * Phone, email, website, social handle, services and partners are taken from
 * the clinic's own signage.
 */

$clinic = [
    'name'      => 'BERI CLINIC',
    'tagline'   => 'Your Life is your wealth',
    'phone1'    => '+250 784 137 272',
    'phone2'    => '+250 789 539 836',
    'email'     => 'bericlinic@gmail.com',
    'website'   => '',   // add later, e.g. www.example.rw (links stay hidden while empty)
    'instagram' => '',   // add later
    'location'  => 'KG 11 Ave 150, Kimironko, Kigali',
    'hours'     => 'Open 24 hours, every day',
];

$specialties = [
    [
        'name'  => 'Pediatrics',
        'image' => 'assets/specialties/pediatrics.jpg',
        'text'  => 'Check-ups, growth monitoring and treatment for babies, children and teenagers.',
    ],
    [
        'name'  => 'Internal Medicine',
        'image' => 'assets/specialties/internal-medicine.jpg',
        'text'  => 'Diagnosis and long-term care for adult conditions, including chronic illness.',
    ],
    [
        'name'  => 'Gynecology',
        'image' => 'assets/specialties/gynecology.jpg',
        'text'  => 'Women’s health, pregnancy care and reproductive health consultations.',
    ],
    [
        'name'  => 'General Medicine',
        'image' => 'assets/specialties/general-medicine.jpg',
        'text'  => 'Everyday consultations for common illnesses, minor injuries and general health.',
    ],
    [
        'name'  => 'Dentistry',
        'image' => 'assets/specialties/dentistry.jpg',
        'text'  => 'Dental check-ups, cleaning, fillings and extractions for healthy teeth and gums.',
    ],
    [
        'name'  => 'Laboratory Services',
        'image' => 'assets/specialties/laboratory-services.jpg',
        'text'  => 'On-site tests and sample analysis that support an accurate diagnosis.',
    ],
    [
        'name'  => 'Family Planning',
        'image' => 'assets/specialties/family-planning.jpg',
        'text'  => 'Confidential counselling and a range of family planning options.',
    ],
    [
        'name'  => 'Vaccination',
        'image' => 'assets/specialties/vaccination.jpg',
        'text'  => 'Routine immunisations for children and adults, given safely by our nurses.',
    ],
    [
        'name'  => 'Ultrasound',
        'image' => 'assets/specialties/ultrasound.jpg',
        'text'  => 'Prenatal and diagnostic ultrasound scans with clear, timely results.',
    ],
    [
        'name'  => 'Hospitalization',
        'image' => 'assets/specialties/hospitalization.jpg',
        'text'  => 'Inpatient care and monitoring in a clean, comfortable ward, 24 hours a day.',
    ],
];

// name => logo file in assets/partners/ (null = no logo yet, name shown as text)
$partners = [
    'RSSB' => 'rssb.png', 'Sanlam' => 'sanlam.png', 'Old Mutual' => 'old-mutual.png',
    'Radiant' => 'radiant.png', 'Prime' => 'prime.png', 'Britam' => 'britam.png',
    'Eden Care' => 'eden-care.png', 'PSF / FSP' => 'psf.png',
    'Rwanda Bar Association' => 'rwanda-bar.png', 'Equity' => 'equity.png',
    'Urwego Finance' => 'urwego.png', 'ITM' => null, 'Magerwa' => 'magerwa.png',
];

$vision  = 'To become a hub of medical services that meet the needs of the patients by delivering quality, compassionate and innovative care that enhances the well-being of our community.';
$mission = 'To provide high-quality, patient-centered healthcare services in a compassionate and efficient manner.';
$values  = ['Professionalism', 'Team work', 'Integrity', 'Patient Satisfaction'];

$nav = [
    ['#home', 'Home'],
    ['#about', 'About'],
    ['#vision', 'Vision'],
    ['#departments', 'Departments'],
    ['#insurance', 'Insurance'],
    ['#contact', 'Contact'],
];

function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function tel_href($phone): string
{
    return 'tel:' . preg_replace('/[^\d+]/', '', (string)$phone);
}

$year = date('Y');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($clinic['name']) ?> — Excellence in Care, Compassion in Action</title>
<meta name="description" content="BERI CLINIC in Kigali, Rwanda. General medicine, pediatrics, gynecology, dentistry, laboratory services, family planning, vaccination, ultrasound and 24-hour inpatient care.">
<meta name="theme-color" content="#142F5E">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($clinic['name']) ?>">
<meta property="og:title" content="<?= e($clinic['name']) ?> — <?= e($clinic['tagline']) ?>">
<meta property="og:description" content="Ten medical departments, on-site laboratory and ultrasound, and inpatient care in Kigali — open 24 hours.">
<meta property="og:image" content="assets/bericlinic-hero.jpg">
<link rel="icon" type="image/png" href="logo.png">
<link rel="apple-touch-icon" href="logo.png">
<link rel="preload" as="image" href="assets/bericlinic-hero.jpg">
<link rel="stylesheet" href="assets/bericlinic.css?v=8">
<script type="application/ld+json">
<?= json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'MedicalClinic',
    'name' => $clinic['name'],
    'slogan' => $clinic['tagline'],
    'url' => $clinic['website'] ? 'https://' . $clinic['website'] : null,
    'telephone' => preg_replace('/\s+/', '', $clinic['phone1']),
    'email' => $clinic['email'],
    'address' => [
        '@type' => 'PostalAddress',
        'addressLocality' => 'Kigali',
        'addressCountry' => 'RW',
    ],
    'openingHoursSpecification' => [[
        '@type' => 'OpeningHoursSpecification',
        'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
        'opens' => '00:00',
        'closes' => '23:59',
    ]],
    'sameAs' => $clinic['instagram'] ? ['https://www.instagram.com/' . $clinic['instagram'] . '/'] : [],
    'medicalSpecialty' => array_map(fn($s) => $s['name'], $specialties),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?>
</script>
</head>
<body>

<a class="skip-link" href="#main">Skip to content</a>

<!-- ===== Icon sprite ===== -->
<svg aria-hidden="true" focusable="false" style="position:absolute;width:0;height:0;overflow:hidden">
  <defs>
    <symbol id="i-phone" viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.79 19.79 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.9.34 1.78.66 2.61a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.47-1.27a2 2 0 0 1 2.11-.45c.83.32 1.71.54 2.61.66A2 2 0 0 1 22 16.92z"/></symbol>
    <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="1.5"/><path d="m3 7 9 6 9-6"/></symbol>
    <symbol id="i-pin" viewBox="0 0 24 24"><path d="M12 21s-7-6.3-7-11a7 7 0 0 1 14 0c0 4.7-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/></symbol>
    <symbol id="i-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
    <symbol id="i-check" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></symbol>
    <symbol id="i-arrow-right" viewBox="0 0 24 24"><path d="M4 12h16"/><path d="m14 6 6 6-6 6"/></symbol>
    <symbol id="i-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="1.5"/><path d="M8 3v4M16 3v4M3 11h18"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 22s8-4.5 8-11.5V5l-8-3-8 3v5.5C4 17.5 12 22 12 22z"/><path d="m9 12 2 2 4-4"/></symbol>
    <symbol id="i-grid" viewBox="0 0 24 24"><rect x="3" y="3" width="7.5" height="7.5" rx="1"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="1"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="1"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="1"/></symbol>
    <symbol id="i-instagram" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="4"/><circle cx="12" cy="12" r="4"/><path d="M17.5 6.5h.01"/></symbol>
    <symbol id="i-globe" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18 14 14 0 0 1 0-18z"/></symbol>
  </defs>
</svg>

<!-- ===== Utility bar ===== -->
<div class="topbar">
  <div class="wrap">
    <div class="topbar-left">
      <span class="topbar-item"><svg class="ico" width="13" height="13"><use href="#i-pin"/></svg> <?= e($clinic['location']) ?></span>
      <span class="topbar-item topbar-hide"><svg class="ico" width="13" height="13"><use href="#i-clock"/></svg> <?= e($clinic['hours']) ?></span>
    </div>
    <div class="topbar-right">
      <a class="topbar-item" href="<?= e(tel_href($clinic['phone1'])) ?>"><svg class="ico" width="13" height="13"><use href="#i-phone"/></svg> <?= e($clinic['phone1']) ?></a>
      <a class="topbar-item topbar-hide" href="mailto:<?= e($clinic['email']) ?>"><svg class="ico" width="13" height="13"><use href="#i-mail"/></svg> <?= e($clinic['email']) ?></a>
    </div>
  </div>
</div>

<!-- ===== Header ===== -->
<header class="site-header" id="siteHeader">
  <nav class="nav wrap" aria-label="Main navigation">
    <a href="#home" class="brand" aria-label="<?= e($clinic['name']) ?> — home">
      <img src="logo.png?v=2" alt="<?= e($clinic['name']) ?>" width="964" height="749">
    </a>

    <div class="nav-links" id="navLinks">
      <?php foreach ($nav as [$href, $label]): ?>
      <a href="<?= e($href) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
      <a href="medlink/login.php" class="btn btn-navy mobile-staff">Staff login</a>
    </div>

    <div class="nav-actions">
      <a href="#contact" class="btn btn-red nav-cta">Book appointment</a>
      <a href="medlink/login.php" class="btn btn-navy nav-staff">Staff login</a>
      <button class="menu-toggle" id="menuToggle" type="button" aria-label="Open menu" aria-controls="navLinks" aria-expanded="false">
        <span></span><span></span><span></span>
      </button>
    </div>
  </nav>
</header>
<div class="nav-backdrop" id="navBackdrop" hidden></div>

<main id="main">

  <!-- ===== Hero ===== -->
  <section class="hero" id="home">
    <div class="hero-copy">
      <span class="kicker">Kigali, Rwanda · Open 24 hours</span>
      <h1>Good care,<br>
      at any hour.</h1>
      <p class="hero-lead">Ten medical departments, an on-site laboratory and ultrasound, and inpatient beds. One clinic in Kigali, open through the night.</p>
      <div class="hero-actions">
        <a href="#contact" class="btn btn-red">Book an appointment</a>
        <a href="<?= e(tel_href($clinic['phone1'])) ?>" class="btn btn-outline">
          <svg class="ico" width="16" height="16"><use href="#i-phone"/></svg> <?= e($clinic['phone1']) ?>
        </a>
      </div>
    </div>
    <div class="hero-media">
      <img src="assets/bericlinic-hero.jpg" alt="A doctor speaking with a patient at BERI CLINIC" width="1600" height="1067" fetchpriority="high">
    </div>
  </section>

  <!-- ===== At a glance ===== -->
  <section class="facts" aria-label="<?= e($clinic['name']) ?> at a glance">
    <div class="wrap">
      <ul class="facts-list">
        <li>
          <svg class="ico" width="22" height="22"><use href="#i-clock"/></svg>
          <div>
            <strong>Open 24 hours</strong>
            <span>Every day of the week, including weekends.</span>
          </div>
        </li>
        <li>
          <svg class="ico" width="22" height="22"><use href="#i-grid"/></svg>
          <div>
            <strong>Ten departments</strong>
            <span>Pediatrics, dentistry, gynecology, laboratory and more.</span>
          </div>
        </li>
        <li>
          <svg class="ico" width="22" height="22"><use href="#i-shield"/></svg>
          <div>
            <strong>Insurance accepted</strong>
            <span>Accepted by 13 Rwandan insurers and employers.</span>
          </div>
        </li>
      </ul>
    </div>
  </section>

  <!-- ===== About ===== -->
  <section class="section about" id="about">
    <div class="wrap about-grid">
      <figure class="about-media">
        <img src="assets/bericlinic-about.jpg" alt="A doctor examining a patient at BERI CLINIC" loading="lazy" width="1600" height="1067">
        <figcaption><?= e($clinic['name']) ?>, <?= e($clinic['location']) ?>.</figcaption>
      </figure>

      <div class="about-copy">
        <span class="kicker">About the clinic</span>
        <h2>A clinic for the whole family.</h2>
        <p>BERI CLINIC is a multidisciplinary clinic in Kigali. General medicine, pediatrics, gynecology, dentistry, laboratory testing, ultrasound and inpatient care are all provided in one building, so most visits are completed on site.</p>
        <p>Appointments and walk-ins are seen around the clock. Our clinicians explain what they find in plain language, and agree the next step with you: a prescription, a test, or a follow-up date.</p>

        <ul class="checklist">
          <li><svg class="ico" width="14" height="14"><use href="#i-check"/></svg> Open 24 hours, every day</li>
          <li><svg class="ico" width="14" height="14"><use href="#i-check"/></svg> Laboratory and ultrasound on site</li>
          <li><svg class="ico" width="14" height="14"><use href="#i-check"/></svg> Inpatient beds for overnight care</li>
          <li><svg class="ico" width="14" height="14"><use href="#i-check"/></svg> Accepted by major insurers</li>
        </ul>

        <a href="#contact" class="btn btn-navy">Book an appointment</a>
      </div>
    </div>
  </section>

  <!-- ===== Vision, mission, values ===== -->
  <section class="section section--paper" id="vision">
    <div class="wrap">
      <header class="sec-head sec-head--center">
        <span class="kicker">Who we are</span>
        <h2>Our vision, mission and values.</h2>
      </header>

      <div class="vmv-grid">
        <article class="vmv-card">
          <h3>Our Mission</h3>
          <p><?= e($mission) ?></p>
        </article>

        <article class="vmv-card vmv-card--main">
          <h3>Our Vision</h3>
          <p><?= e($vision) ?></p>
        </article>

        <article class="vmv-card">
          <h3>Our Values</h3>
          <p><?= e($clinic['name']) ?> strives to be a center of excellence by:</p>
          <ul class="vmv-list">
            <?php foreach ($values as $v): ?>
            <li><?= e($v) ?></li>
            <?php endforeach; ?>
          </ul>
        </article>
      </div>
    </div>
  </section>

  <!-- ===== Callout ===== -->
  <section class="callout">
    <div class="wrap callout-inner">
      <div>
        <span class="callout-kicker">Open every hour of every day</span>
        <p class="callout-text">Walk in at any time, or call ahead and the front desk will keep a slot for you.</p>
      </div>
      <a class="btn btn-white" href="<?= e(tel_href($clinic['phone1'])) ?>">Call <?= e($clinic['phone1']) ?></a>
    </div>
  </section>

  <!-- ===== Departments ===== -->
  <section class="section departments" id="departments">
    <div class="wrap">
      <header class="sec-head">
        <span class="kicker">Departments</span>
        <h2>Ten departments, one building.</h2>
        <p class="lead">Each department works with the others on the same site, so a consultation, a test and a prescription can happen in a single visit.</p>
      </header>

      <div class="dept-grid">
        <?php foreach ($specialties as $s): ?>
        <a class="dept" href="#contact" data-specialty="<?= e($s['name']) ?>">
          <span class="dept-media">
            <img src="<?= e($s['image']) ?>" alt="" loading="lazy">
          </span>
          <span class="dept-body">
            <span class="dept-name"><?= e($s['name']) ?></span>
            <span class="dept-text"><?= e($s['text']) ?></span>
          </span>
          <svg class="ico dept-arrow" width="18" height="18" aria-hidden="true"><use href="#i-arrow-right"/></svg>
        </a>
        <?php endforeach; ?>
      </div>

      <p class="dept-note">Not sure which department you need? <a href="<?= e(tel_href($clinic['phone1'])) ?>">Call <?= e($clinic['phone1']) ?></a> and the front desk will help you choose.</p>
    </div>
  </section>

  <!-- ===== Visit ===== -->
  <section class="section steps">
    <div class="wrap">
      <header class="sec-head">
        <span class="kicker">Your visit</span>
        <h2>What to expect.</h2>
      </header>

      <div class="steps-grid">
        <article class="step">
          <span class="step-num">01</span>
          <h3>Book or walk in</h3>
          <p>Request a time online, call the front desk, or come in. We are open around the clock.</p>
        </article>
        <article class="step">
          <span class="step-num">02</span>
          <h3>See a clinician</h3>
          <p>You are examined, your questions answered, and any tests arranged on site.</p>
        </article>
        <article class="step">
          <span class="step-num">03</span>
          <h3>Leave with a plan</h3>
          <p>You leave with clear next steps: treatment, a prescription, test results or a follow-up.</p>
        </article>
      </div>
    </div>
  </section>

  <!-- ===== Insurance ===== -->
  <section class="section partners" id="insurance">
    <div class="wrap">
      <header class="sec-head sec-head--center">
        <span class="kicker">Insurance</span>
        <h2>Insurers we work with.</h2>
        <p class="lead">We work with the following insurers and employers across Rwanda, and will help you confirm your cover before your visit.</p>
      </header>

      <ul class="partner-list">
        <?php foreach ($partners as $partner => $logo): ?>
        <li class="partner"><?php if ($logo): ?><img src="assets/partners/<?= e($logo) ?>" alt="<?= e($partner) ?>" loading="lazy"><?php else: ?><?= e($partner) ?><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>

      <p class="partner-note">Coverage depends on your individual plan. Call the front desk to confirm what your plan includes before your visit.</p>
    </div>
  </section>

  <!-- ===== Contact / appointment ===== -->
  <section class="section contact" id="contact">
    <div class="wrap contact-grid">
      <div class="contact-copy">
        <span class="kicker">Appointments</span>
        <h2>Request a visit.</h2>
        <p class="lead">Send a request and the front desk will call you back to confirm a time. For urgent care, call us directly.</p>

        <dl class="info-list">
          <div class="info-row">
            <dt><svg class="ico" width="17" height="17"><use href="#i-phone"/></svg> Phone</dt>
            <dd>
              <a href="<?= e(tel_href($clinic['phone1'])) ?>"><?= e($clinic['phone1']) ?></a>
              <a href="<?= e(tel_href($clinic['phone2'])) ?>"><?= e($clinic['phone2']) ?></a>
            </dd>
          </div>
          <div class="info-row">
            <dt><svg class="ico" width="17" height="17"><use href="#i-mail"/></svg> Email</dt>
            <dd><a href="mailto:<?= e($clinic['email']) ?>"><?= e($clinic['email']) ?></a></dd>
          </div>
          <div class="info-row">
            <dt><svg class="ico" width="17" height="17"><use href="#i-clock"/></svg> Hours</dt>
            <dd>Open 24 hours, Monday to Sunday</dd>
          </div>
          <div class="info-row">
            <dt><svg class="ico" width="17" height="17"><use href="#i-pin"/></svg> Location</dt>
            <dd><?= e($clinic['location']) ?></dd>
          </div>
        </dl>

        <div class="social-row">
<?php if ($clinic['instagram']): ?>
          <a class="social-link" href="https://www.instagram.com/<?= e($clinic['instagram']) ?>/" target="_blank" rel="noopener">
            <svg class="ico" width="16" height="16"><use href="#i-instagram"/></svg> @<?= e($clinic['instagram']) ?>
          </a>
<?php endif; ?>
<?php if ($clinic['website']): ?>
          <a class="social-link" href="https://<?= e($clinic['website']) ?>" target="_blank" rel="noopener">
            <svg class="ico" width="16" height="16"><use href="#i-globe"/></svg> <?= e($clinic['website']) ?>
          </a>
<?php endif; ?>
        </div>
      </div>

      <form class="appt-form" id="apptForm" action="#contact" method="post">
        <div id="formFields">
          <div class="form-head">
            <h3>Appointment request</h3>
            <p>We will call you back to confirm. Fields marked <span class="req">*</span> are required.</p>
          </div>

          <div class="form-grid">
            <div class="field">
              <label for="name">Full name <span class="req">*</span></label>
              <input id="name" name="name" type="text" autocomplete="name" placeholder="Your full name" required>
            </div>
            <div class="field">
              <label for="phone">Phone number <span class="req">*</span></label>
              <input id="phone" name="phone" type="tel" autocomplete="tel" inputmode="tel" placeholder="+250 7xx xxx xxx" required>
            </div>
            <div class="field">
              <label for="email">Email <span class="req">*</span></label>
              <input id="email" name="email" type="email" autocomplete="email" placeholder="you@example.com" required>
            </div>
            <div class="field">
              <label for="specialty">Department <span class="req">*</span></label>
              <select id="specialty" name="specialty" required>
                <option value="" selected disabled>Choose a department</option>
                <?php foreach ($specialties as $s): ?>
                <option value="<?= e($s['name']) ?>"><?= e($s['name']) ?></option>
                <?php endforeach; ?>
                <option value="General enquiry">General enquiry</option>
                <option value="Not sure">Not sure — help me choose</option>
              </select>
            </div>
            <div class="field">
              <label for="date">Preferred date</label>
              <input id="date" name="date" type="date">
            </div>
            <div class="field">
              <label for="time">Preferred time</label>
              <select id="time" name="time">
                <option value="Any time" selected>Any time</option>
                <option value="Morning (8:00–12:00)">Morning (8:00–12:00)</option>
                <option value="Afternoon (12:00–17:00)">Afternoon (12:00–17:00)</option>
                <option value="Evening (17:00–20:00)">Evening (17:00–20:00)</option>
                <option value="Night (20:00–8:00)">Night (20:00–8:00)</option>
              </select>
            </div>
            <div class="field field--full">
              <label for="message">Message</label>
              <textarea id="message" name="message" placeholder="Tell us briefly what you need"></textarea>
            </div>
          </div>

          <button type="submit" class="btn btn-red form-btn">Request appointment <svg class="ico" width="16" height="16"><use href="#i-calendar"/></svg></button>
          <p class="form-note">This is a request, not a confirmed booking. Please do not include sensitive medical details.</p>
        </div>

        <div class="form-success" id="formSuccess" role="status" aria-live="polite">
          <span class="success-mark"><svg class="ico" width="26" height="26"><use href="#i-check"/></svg></span>
          <h3>Request received</h3>
          <p>Thank you, <strong id="successName">there</strong>. Our team will call you on <strong id="successPhone">your number</strong> to confirm your appointment.</p>
          <button type="button" class="btn btn-outline" id="anotherRequest">Send another request</button>
        </div>
      </form>
    </div>
  </section>

</main>

<!-- ===== Footer ===== -->
<footer class="footer">
  <div class="wrap">
    <div class="footer-top">
      <div class="footer-brand">
        <img src="logo.png?v=2" alt="<?= e($clinic['name']) ?>" width="964" height="749">
        <p>A multidisciplinary clinic in <?= e($clinic['location']) ?>, open 24 hours. Ten departments, an on-site laboratory and inpatient care.</p>
        <div class="footer-social">
<?php if ($clinic['instagram']): ?>
          <a href="https://www.instagram.com/<?= e($clinic['instagram']) ?>/" target="_blank" rel="noopener" aria-label="Instagram"><svg class="ico" width="16" height="16"><use href="#i-instagram"/></svg></a>
<?php endif; ?>
<?php if ($clinic['website']): ?>
          <a href="https://<?= e($clinic['website']) ?>" target="_blank" rel="noopener" aria-label="Website"><svg class="ico" width="16" height="16"><use href="#i-globe"/></svg></a>
<?php endif; ?>
          <a href="mailto:<?= e($clinic['email']) ?>" aria-label="Email"><svg class="ico" width="16" height="16"><use href="#i-mail"/></svg></a>
        </div>
      </div>

      <div>
        <h4>Explore</h4>
        <ul>
          <?php foreach ($nav as [$href, $label]): ?>
          <li><a href="<?= e($href) ?>"><?= e($label) ?></a></li>
          <?php endforeach; ?>
          <li><a href="medlink/login.php">Staff login</a></li>
        </ul>
      </div>

      <div>
        <h4>Departments</h4>
        <ul>
          <?php foreach ($specialties as $s): ?>
          <li><a href="#contact" data-specialty="<?= e($s['name']) ?>"><?= e($s['name']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div>
        <h4>Contact</h4>
        <ul class="footer-contact">
          <li><a href="<?= e(tel_href($clinic['phone1'])) ?>"><?= e($clinic['phone1']) ?></a></li>
          <li><a href="<?= e(tel_href($clinic['phone2'])) ?>"><?= e($clinic['phone2']) ?></a></li>
          <li><a href="mailto:<?= e($clinic['email']) ?>"><?= e($clinic['email']) ?></a></li>
          <li><?= e($clinic['location']) ?></li>
          <li>Open 24 hours, every day</li>
        </ul>
      </div>
    </div>

    <div class="footer-bottom">
      <span>&copy; <?= e($year) ?> <?= e($clinic['name']) ?>. All rights reserved.</span>
      <span><?= e($clinic['tagline']) ?>.</span>
    </div>
  </div>
</footer>

<script>
(function () {
  'use strict';

  var header = document.getElementById('siteHeader');
  var menuToggle = document.getElementById('menuToggle');
  var navLinks = document.getElementById('navLinks');
  var navBackdrop = document.getElementById('navBackdrop');
  var pageRegions = [document.getElementById('main'), document.querySelector('.footer')];
  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* Sticky header border */
  function onScroll() {
    if (header) header.classList.toggle('scrolled', window.scrollY > 4);
  }
  onScroll();
  window.addEventListener('scroll', onScroll, { passive: true });

  /* Mobile menu */
  function setMenu(open) {
    if (!navLinks || !menuToggle) return;
    navLinks.classList.toggle('open', open);
    menuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    menuToggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    document.body.classList.toggle('nav-open', open);
    pageRegions.forEach(function (el) { if (el) el.inert = open; });
    if (navBackdrop) {
      navBackdrop.hidden = !open;
      navBackdrop.classList.toggle('open', open);
    }
  }
  if (menuToggle) {
    menuToggle.addEventListener('click', function () {
      setMenu(menuToggle.getAttribute('aria-expanded') !== 'true');
    });
  }
  if (navBackdrop) navBackdrop.addEventListener('click', function () { setMenu(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setMenu(false); });
  window.addEventListener('resize', function () { if (window.innerWidth > 1080) setMenu(false); });
  if (navLinks) {
    navLinks.querySelectorAll('a').forEach(function (a) {
      a.addEventListener('click', function () { setMenu(false); });
    });
  }

  /* Active nav link */
  var sections = Array.prototype.slice.call(document.querySelectorAll('main section[id]'));
  var navAnchors = Array.prototype.slice.call(document.querySelectorAll('.nav-links a[href^="#"]'));
  function markActive(id) {
    navAnchors.forEach(function (a) {
      var on = a.getAttribute('href') === '#' + id;
      a.classList.toggle('active', on);
      if (on) a.setAttribute('aria-current', 'location');
      else a.removeAttribute('aria-current');
    });
  }
  if ('IntersectionObserver' in window && sections.length) {
    var navObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) markActive(entry.target.id);
      });
    }, { rootMargin: '-45% 0px -50% 0px', threshold: 0 });
    sections.forEach(function (s) { navObserver.observe(s); });
  }

  /* Pre-select department from a department row */
  var specialtySelect = document.getElementById('specialty');
  document.querySelectorAll('[data-specialty]').forEach(function (el) {
    el.addEventListener('click', function () {
      if (!specialtySelect) return;
      specialtySelect.value = el.getAttribute('data-specialty');
    });
  });

  /* Appointment form (posts to book-appointment.php) */
  var form = document.getElementById('apptForm');
  var formFields = document.getElementById('formFields');
  var formSuccess = document.getElementById('formSuccess');
  var successName = document.getElementById('successName');
  var successPhone = document.getElementById('successPhone');
  var another = document.getElementById('anotherRequest');

  if (form && formFields && formSuccess) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (!form.checkValidity()) {
        form.reportValidity();
        return;
      }
      var data = new FormData(form);
      var name = (data.get('name') || '').toString().trim();
      var phone = (data.get('phone') || '').toString().trim();
      var btn = form.querySelector('button[type=submit]');
      btn.disabled = true;
      fetch('book-appointment.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.fromEntries(data)) })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.success) { alert(j.message || 'Could not send your request.'); return; }
          if (successName) successName.textContent = name.split(/\s+/)[0] || 'there';
          if (successPhone) successPhone.textContent = phone || 'your number';
          formFields.classList.add('form-hidden');
          formSuccess.classList.add('show');
          form.reset();
          formSuccess.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' });
        })
        .catch(function () { alert('Could not send your request. Please call us.'); })
        .then(function () { btn.disabled = false; });
    });
  }

  if (another) {
    another.addEventListener('click', function () {
      if (formSuccess) formSuccess.classList.remove('show');
      if (formFields) formFields.classList.remove('form-hidden');
      var firstField = form && form.querySelector('input');
      if (firstField) firstField.focus();
    });
  }

  /* Do not allow a date in the past */
  var dateInput = document.getElementById('date');
  if (dateInput) {
    var today = new Date();
    var mm = String(today.getMonth() + 1).padStart(2, '0');
    var dd = String(today.getDate()).padStart(2, '0');
    dateInput.min = today.getFullYear() + '-' + mm + '-' + dd;
  }
})();
</script>

</body>
</html>
