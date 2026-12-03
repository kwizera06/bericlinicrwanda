<?php
// Shared chrome for public (unauthenticated) pages: landing gateways, patient portal, booking.

function public_hospital(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $out = [
        'name' => 'MedLink',
        'address' => 'KK3 17 Rd, Kabuga, Kigali, Rwanda',
        'phone' => '+250 785 450 270',
        'email' => 'info@medlink.rw',
        'logo' => '',
    ];
    try {
        if (!empty($GLOBALS['pdo'])) {
            $st = $GLOBALS['pdo']->query('SELECT setting_key, setting_value FROM hospital_settings');
            $s = [];
            foreach ($st->fetchAll() as $row) $s[$row['setting_key']] = $row['setting_value'];
            if (!empty($s['hospital_name'])) $out['name'] = $s['hospital_name'];
            if (!empty($s['address'])) $out['address'] = $s['address'];
            if (!empty($s['phone'])) $out['phone'] = $s['phone'];
            if (!empty($s['email'])) $out['email'] = $s['email'];
            if (!empty($s['doc_logo'])) $out['logo'] = $s['doc_logo'];
            elseif (!empty($s['logo'])) $out['logo'] = $s['logo'];
        }
    } catch (Throwable $e) { /* keep defaults */ }
    return $cached = $out;
}

function public_ensure_requests_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS public_care_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('appointment','virtual') NOT NULL,
        first_name VARCHAR(80) NOT NULL,
        last_name VARCHAR(80) NOT NULL,
        phone VARCHAR(40) NOT NULL,
        email VARCHAR(120) NULL,
        patient_no VARCHAR(40) NULL,
        preferred_date DATE NULL,
        preferred_time VARCHAR(20) NULL,
        department VARCHAR(120) NULL,
        reason TEXT NOT NULL,
        status ENUM('pending','contacted','scheduled','cancelled') NOT NULL DEFAULT 'pending',
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_kind_status (kind, status),
        KEY idx_created (created_at)
    ) DEFAULT CHARSET=utf8mb4");
}

function public_departments(PDO $pdo): array {
    try {
        if (function_exists('pb_departments')) {
            return pb_departments($pdo);
        }
        return $pdo->query("SELECT id, name FROM departments 
            WHERE is_active = 1 
              AND LOWER(name) NOT IN ('administration', 'ambulance', 'billing&recovery', 'cleaning', 'reception&registration', 'human resources', 'finance & accounts', 'central store', 'procurement', 'maintenance', 'security', 'housekeeping', 'laundry', 'mortuary')
              AND LOWER(name) NOT LIKE '%admin%'
              AND LOWER(name) NOT LIKE '%billing%'
              AND LOWER(name) NOT LIKE '%cleaning%'
              AND LOWER(name) NOT LIKE '%ambulance%'
            ORDER BY name")->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function public_head(string $title): void {
    $h = public_hospital();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($title) ?> — <?= htmlspecialchars($h['name']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/theme.css">
</head>
<body>
    <?php
}

function public_nav(string $active = ''): void {
    $h = public_hospital();
    ?>
<header class="site-header">
  <div class="container">
    <a class="brand-logo" href="index.php">
      <span class="brand-icon-box">
        <!-- Medical Cross SVG icon -->
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
          <line x1="12" y1="5" x2="12" y2="19"></line>
          <line x1="5" y1="12" x2="19" y2="12"></line>
        </svg>
      </span>
      <span><?= htmlspecialchars($h['name']) ?></span>
    </a>
    <nav class="nav-links">
      <a href="index.php" class="nav-link <?= $active === 'home' ? 'active' : '' ?>">Home</a>
      <a href="patient-portal.php" class="nav-link <?= $active === 'portal' ? 'active' : '' ?>">Patient Portal</a>
      <a href="book-appointment.php" class="nav-link <?= $active === 'book' ? 'active' : '' ?>">Book Appointment</a>
      <a href="virtual-consultation.php" class="nav-link <?= $active === 'virtual' ? 'active' : '' ?>">Virtual Care</a>
      <a href="login.php" class="btn-staff">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
          <circle cx="12" cy="7" r="4"></circle>
        </svg>
        <span>Staff Login</span>
      </a>
    </nav>
  </div>
</header>
    <?php
}

function public_footer(): void {
    $h = public_hospital();
    ?>
<footer class="site-footer">
  <div class="container">
    <div>&copy; 2026 <?= htmlspecialchars($h['name']) ?>. All rights reserved.</div>
    <div style="display:flex;align-items:center;gap:18px;flex-wrap:wrap;">
      <span style="display:inline-flex;align-items:center;gap:6px;">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg>
        <?= htmlspecialchars($h['phone']) ?>
      </span>
      <span style="display:inline-flex;align-items:center;gap:6px;">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
        <?= htmlspecialchars($h['email']) ?>
      </span>
    </div>
  </div>
</footer>
</body>
</html>
    <?php
}
