<?php
require_once __DIR__ . '/includes/session.php';
app_session_start();
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/public_chrome.php';
require_once __DIR__ . '/includes/portal_booking.php';

portal_ensure_schema($pdo);
$h = public_hospital();

public_head('MedLink · Healthcare That Puts You First');
public_nav('home');
?>

<style>
  .ml-hero {
    position: relative;
    background: linear-gradient(105deg, #f8fbff 0%, #eef5fc 48%, #e4effb 100%);
    overflow: hidden;
    padding: 54px 0 88px;
  }
  .ml-hero-grid {
    display: grid;
    grid-template-columns: 1.05fr 0.95fr;
    align-items: center;
    gap: 36px;
    position: relative;
    z-index: 2;
  }
  .ml-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #ffffff;
    border: 1px solid #dbe7f5;
    border-radius: 999px;
    padding: 7px 14px;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.04em;
    color: #164e87;
    text-transform: uppercase;
    box-shadow: 0 2px 10px rgba(15, 41, 66, 0.05);
    margin-bottom: 20px;
  }
  .ml-hero-title {
    font-family: var(--font-heading);
    font-size: clamp(36px, 4.6vw, 56px);
    font-weight: 800;
    line-height: 1.08;
    letter-spacing: -0.03em;
    color: #0b2447;
    margin-bottom: 18px;
  }
  .ml-hero-sub {
    font-size: 16px;
    line-height: 1.65;
    color: #475569;
    max-width: 490px;
    margin-bottom: 28px;
  }
  .ml-hero-ctas {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
  }
  .ml-btn-primary {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: #1b64d8;
    color: #ffffff !important;
    font-weight: 600;
    font-size: 14.5px;
    padding: 13px 24px;
    border-radius: 999px;
    box-shadow: 0 8px 20px rgba(27, 100, 216, 0.25);
    transition: all 0.2s ease;
  }
  .ml-btn-primary:hover {
    background: #1552b5;
    transform: translateY(-1px);
  }
  .ml-btn-outline {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    background: #ffffff;
    color: #0f2942 !important;
    border: 1.5px solid #cbd9ea;
    font-weight: 600;
    font-size: 14.5px;
    padding: 12px 24px;
    border-radius: 999px;
    transition: all 0.2s ease;
  }
  .ml-btn-outline:hover {
    border-color: #1b64d8;
    color: #1b64d8 !important;
    background: #f8fbff;
  }
  .ml-hero-media {
    position: relative;
    border-radius: 22px;
    overflow: hidden;
    box-shadow: 0 20px 48px rgba(11, 36, 71, 0.12);
    background: #dbeafe;
  }
  .ml-hero-media img {
    width: 100%;
    height: 410px;
    object-fit: cover;
    object-position: center top;
    display: block;
  }
  .ml-trust-card {
    position: absolute;
    right: 18px;
    bottom: 18px;
    background: rgba(255, 255, 255, 0.96);
    backdrop-filter: blur(8px);
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 12px 18px;
    display: flex;
    align-items: center;
    gap: 12px;
    box-shadow: 0 12px 28px rgba(15, 41, 66, 0.14);
  }
  .ml-trust-icon {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: #dcfce7;
    color: #16a34a;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  /* Trust Strip */
  .ml-strip-wrap {
    margin-top: -36px;
    position: relative;
    z-index: 5;
  }
  .ml-strip {
    background: #ffffff;
    border: 1px solid #e5edf7;
    border-radius: 16px;
    box-shadow: 0 10px 30px rgba(15, 41, 66, 0.07);
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    padding: 18px 12px;
  }
  .ml-strip-item {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    padding: 6px 14px;
    font-size: 14px;
    font-weight: 600;
    color: #1e293b;
    border-right: 1px solid #eef2f7;
  }
  .ml-strip-item:last-child { border-right: none; }
  .ml-strip-item svg { color: #1b64d8; flex-shrink: 0; }

  /* Services Section */
  .ml-services {
    padding: 58px 0 46px;
  }
  .ml-services-head {
    text-align: center;
    margin-bottom: 34px;
  }
  .ml-services-head h2 {
    font-family: var(--font-heading);
    font-size: clamp(26px, 3.2vw, 34px);
    font-weight: 800;
    color: #0b2447;
    letter-spacing: -0.02em;
  }
  .ml-services-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 24px;
  }
  .ml-svc-card {
    background: #ffffff;
    border: 1px solid #e6edf6;
    border-radius: 18px;
    overflow: hidden;
    box-shadow: 0 6px 22px rgba(15, 41, 66, 0.05);
    display: flex;
    flex-direction: column;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
  }
  .ml-svc-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 14px 32px rgba(15, 41, 66, 0.1);
  }
  .ml-svc-img {
    width: 100%;
    height: 185px;
    object-fit: cover;
    display: block;
  }
  .ml-svc-body {
    padding: 20px 22px 22px;
    display: flex;
    gap: 14px;
    align-items: flex-start;
    flex: 1;
  }
  .ml-svc-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: #eff6ff;
    color: #1b64d8;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .ml-svc-body h3 {
    font-family: var(--font-heading);
    font-size: 17px;
    font-weight: 700;
    color: #0b2447;
    margin-bottom: 6px;
  }
  .ml-svc-body p {
    font-size: 13.5px;
    color: #64748b;
    line-height: 1.55;
    margin-bottom: 12px;
  }
  .ml-svc-link {
    font-size: 13.5px;
    font-weight: 700;
    color: #1b64d8;
    display: inline-flex;
    align-items: center;
    gap: 5px;
  }
  .ml-svc-link:hover { text-decoration: underline; }

  /* Bottom Banner */
  .ml-banner-wrap {
    padding: 8px 0 56px;
  }
  .ml-banner {
    position: relative;
    background: linear-gradient(90deg, #1b64d8 0%, #1e54b5 60%, #143f8f 100%);
    border-radius: 18px;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 28px 36px;
    gap: 24px;
    color: #ffffff;
    box-shadow: 0 14px 34px rgba(27, 100, 216, 0.22);
  }
  .ml-banner-bg {
    position: absolute;
    right: 0;
    top: 0;
    bottom: 0;
    width: 32%;
    object-fit: cover;
    opacity: 0.28;
    mask-image: linear-gradient(to left, rgba(0,0,0,1), rgba(0,0,0,0));
    -webkit-mask-image: linear-gradient(to left, rgba(0,0,0,1), rgba(0,0,0,0));
    pointer-events: none;
  }
  .ml-banner-left {
    display: flex;
    align-items: center;
    gap: 18px;
    position: relative;
    z-index: 2;
  }
  .ml-banner h2 {
    font-family: var(--font-heading);
    font-size: clamp(20px, 2.5vw, 27px);
    font-weight: 700;
    color: #ffffff;
    margin: 0;
  }
  .ml-banner-btn {
    position: relative;
    z-index: 2;
    background: #ffffff;
    color: #0b2447 !important;
    font-weight: 700;
    font-size: 14px;
    padding: 12px 24px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.14);
    transition: transform 0.2s ease;
  }
  .ml-banner-btn:hover { transform: translateY(-1px); }

  @media (max-width: 960px) {
    .ml-hero-grid { grid-template-columns: 1fr; }
    .ml-hero-media img { height: 320px; }
    .ml-strip { grid-template-columns: repeat(2, 1fr); gap: 10px; }
    .ml-strip-item { border-right: none; justify-content: flex-start; }
    .ml-services-grid { grid-template-columns: 1fr; }
    .ml-banner { flex-direction: column; align-items: flex-start; padding: 26px 24px; }
    .ml-banner-bg { display: none; }
  }
</style>

<!-- HERO SECTION -->
<section class="ml-hero">
  <div class="container">
    <div class="ml-hero-grid">
      <div>
        <div class="ml-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
          </svg>
          Compassionate Care &bull; Advanced Medical Technology
        </div>

        <h1 class="ml-hero-title">Healthcare that<br>puts you first.</h1>

        <p class="ml-hero-sub">
          From family care, specialist outpatient services, virtual consultations and digital prescriptions across Rwanda.
        </p>

        <div class="ml-hero-ctas">
          <a href="book-appointment.php" class="ml-btn-primary">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
              <line x1="16" y1="2" x2="16" y2="6"></line>
              <line x1="8" y1="2" x2="8" y2="6"></line>
              <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg>
            Book an Appointment &rarr;
          </a>
          <a href="virtual-consultation.php" class="ml-btn-outline">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polygon points="23 7 16 12 23 17 23 7"></polygon>
              <rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect>
            </svg>
            Explore Virtual Care &rarr;
          </a>
        </div>
      </div>

      <div class="ml-hero-media">
        <img src="assets/img/landing/hero-doctor.jpg" alt="MedLink doctor consulting with a patient">
        <div class="ml-trust-card">
          <div class="ml-trust-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
              <polyline points="9 12 11 14 15 10"></polyline>
            </svg>
          </div>
          <div>
            <div style="font-weight:700;font-size:14px;color:#0b2447;">Care you can trust</div>
            <div style="font-size:12px;color:#64748b;">Experienced medical team</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- TRUST STRIP -->
<div class="container ml-strip-wrap">
  <div class="ml-strip">
    <div class="ml-strip-item">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
        <circle cx="9" cy="7" r="4"></circle>
        <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
      </svg>
      <span>Patient-centred care</span>
    </div>
    <div class="ml-strip-item">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
        <path d="M4.8 2.3A.3.3 0 1 0 5 2H4a2 2 0 0 0-2 2v5a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6V4a2 2 0 0 0-2-2h-1a.2.2 0 1 0 .3.3"></path>
        <path d="M8 15v1a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6v-4"></path>
        <circle cx="20" cy="10" r="2"></circle>
      </svg>
      <span>Qualified clinicians</span>
    </div>
    <div class="ml-strip-item">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="3" width="18" height="18" rx="2"></rect>
        <path d="M12 8v8"></path>
        <path d="M8 12h8"></path>
      </svg>
      <span>Modern facilities</span>
    </div>
    <div class="ml-strip-item">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
      </svg>
      <span>Secure patient portal</span>
    </div>
  </div>
</div>

<!-- SERVICES SECTION -->
<section class="ml-services">
  <div class="container">
    <div class="ml-services-head">
      <h2>Healthcare services, made simple</h2>
    </div>

    <div class="ml-services-grid">
      <div class="ml-svc-card">
        <img class="ml-svc-img" src="assets/img/landing/service-inperson.jpg" alt="In-Person Appointments at MedLink">
        <div class="ml-svc-body">
          <div class="ml-svc-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
              <circle cx="9" cy="7" r="4"></circle>
              <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
              <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
            </svg>
          </div>
          <div>
            <h3>In-Person Appointments</h3>
            <p>Visit our clinic for quality care from experienced medical professionals.</p>
            <a href="book-appointment.php" class="ml-svc-link">Learn More &rarr;</a>
          </div>
        </div>
      </div>

      <div class="ml-svc-card">
        <img class="ml-svc-img" src="assets/img/landing/service-virtual.jpg" alt="Virtual Consultations at MedLink">
        <div class="ml-svc-body">
          <div class="ml-svc-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polygon points="23 7 16 12 23 17 23 7"></polygon>
              <rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect>
            </svg>
          </div>
          <div>
            <h3>Virtual Consultations</h3>
            <p>Get expert medical advice from anywhere in Rwanda.</p>
            <a href="virtual-consultation.php" class="ml-svc-link">Learn More &rarr;</a>
          </div>
        </div>
      </div>

      <div class="ml-svc-card">
        <img class="ml-svc-img" src="assets/img/landing/service-rx.jpg" alt="Digital Prescriptions at MedLink">
        <div class="ml-svc-body">
          <div class="ml-svc-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
              <polyline points="14 2 14 8 20 8"></polyline>
              <line x1="16" y1="13" x2="8" y2="13"></line>
              <line x1="16" y1="17" x2="8" y2="17"></line>
            </svg>
          </div>
          <div>
            <h3>Digital Prescriptions</h3>
            <p>Receive and manage your prescriptions digitally and securely.</p>
            <a href="patient-portal.php" class="ml-svc-link">Learn More &rarr;</a>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- BOTTOM CTA BANNER -->
<div class="container ml-banner-wrap">
  <div class="ml-banner">
    <img class="ml-banner-bg" src="assets/img/landing/banner-clinic.jpg" alt="">
    <div class="ml-banner-left">
      <svg width="56" height="36" viewBox="0 0 64 36" fill="none" stroke="rgba(255,255,255,0.45)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <polyline points="2 18 14 18 19 8 25 28 31 12 36 18 62 18"></polyline>
      </svg>
      <h2>Your health deserves attentive care</h2>
    </div>
    <a href="book-appointment.php" class="ml-banner-btn">Book your visit &rarr;</a>
  </div>
</div>

<?php public_footer(); ?>
