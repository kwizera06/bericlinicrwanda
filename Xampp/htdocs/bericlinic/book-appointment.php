<?php
// Public endpoint: website appointment form -> online_appointment_requests (seen in MedLink > Appointments > Online Booking).
require_once __DIR__ . '/medlink/includes/database.php';
header('Content-Type: application/json; charset=utf-8');
function out(bool $ok, string $msg, int $code = 200): void { http_response_code($code); echo json_encode(['success' => $ok, 'message' => $msg]); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'POST only', 405);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$f = fn($k, $n) => mb_substr(trim((string)($in[$k] ?? '')), 0, $n);
$name = $f('name', 150); $phone = $f('phone', 40); $email = $f('email', 150); $spec = $f('specialty', 120);
$date = $f('date', 10); $time = $f('time', 40); $msg = $f('message', 1000);

if ($name === '' || $phone === '' || $spec === '') out(false, 'Name, phone and department are required', 422);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(false, 'Enter a valid email', 422);
if (!preg_match('/^[0-9+()\s-]{6,40}$/', $phone)) out(false, 'Enter a valid phone number', 422);
if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d'))) out(false, 'Choose a date from today onward', 422);

// website specialty -> MedLink department name (unmapped choices stay unassigned: admin / front desk see them)
$map = ['Pediatrics' => 'Pediatrics', 'Internal Medicine' => 'Internal Medicine', 'Gynecology' => 'Obstetrics & Gynecology',
        'General Medicine' => 'General Medicine', 'Dentistry' => 'Dental Clinic',
        'Laboratory Services' => 'Laboratory', 'Family Planning' => 'Obstetrics & Gynecology', 'Vaccination' => 'Pediatrics',
        'Ultrasound' => 'Ultrasound Unit', 'Hospitalization' => 'Hospitalization (IPD)'];
$dept = null;
if (isset($map[$spec])) { $q = $pdo->prepare("SELECT id FROM departments WHERE name = ? LIMIT 1"); $q->execute([$map[$spec]]); $dept = $q->fetchColumn() ?: null; }

$pdo->prepare("INSERT INTO online_appointment_requests (name, phone, email, specialty, department_id, preferred_date, preferred_time, message) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([$name, $phone, $email, $spec, $dept, $date ?: null, $time ?: null, $msg ?: null]);
out(true, 'Request received', 201);
