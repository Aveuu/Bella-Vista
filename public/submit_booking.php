<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['guest_email'])) {
    header("Location: /bella_vista/public/guest_login.php?redirect=booking");
    exit;
}

require '../config/db.php';
require '../config/activity_log.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: guest_home.php");
    exit;
}

if (!isset($_POST['accept_terms'])) {
    header("Location: guest_home.php?error=" . urlencode("You must accept the Terms and Conditions."));
    exit;
}

$room_id          = (int)($_POST['room_id'] ?? 0);
$check_in         = $_POST['check_in'] ?? '';
$check_out        = $_POST['check_out'] ?? '';
$num_adults       = max(1, (int)($_POST['num_adults'] ?? 1));
$num_children     = max(0, (int)($_POST['num_children'] ?? 0));
$num_guests       = isset($_POST['num_adults']) ? ($num_adults + $num_children) : max(1, (int)($_POST['num_guests'] ?? 1));
$arrival_time     = '2:00 PM (Standard Check-In)';
$guest_id         = (int)($_SESSION['guest_id'] ?? 0);
$accountStmt      = $pdo->prepare("SELECT full_name, email, phone FROM users WHERE user_id = ? AND LOWER(role) = 'guest' LIMIT 1");
$accountStmt->execute([$guest_id]);
$guestAccount     = $accountStmt->fetch(PDO::FETCH_ASSOC);
$sessionEmail     = trim((string)$_SESSION['guest_email']);

if (!$guestAccount || strcasecmp(trim((string)$guestAccount['email']), $sessionEmail) !== 0) {
    header("Location: /bella_vista/public/guest_login.php?redirect=booking");
    exit;
}

$guest_name       = trim((string)$guestAccount['full_name']);
$guest_email      = trim((string)$guestAccount['email']);
$guest_phone      = trim((string)$guestAccount['phone']);
$payment_method   = trim($_POST['payment_method'] ?? 'GCash QR');
$payment_ref_no   = trim($_POST['payment_ref_no'] ?? '');
$special_requests = '';

if (!$room_id || $check_out <= $check_in || !$guest_name || !$guest_email || !$payment_ref_no) {
    header("Location: guest_home.php?error=" . urlencode("Please complete all required reservation fields."));
    exit;
}

date_default_timezone_set('Asia/Manila');
$earliest_checkin = ((int)date('G') >= 14) ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
if ($check_in < $earliest_checkin) {
    $msg = ($check_in === date('Y-m-d'))
        ? "Same-day online check-in closes at 2:00 PM. Please select tomorrow or a later date."
        : "Past dates cannot be booked.";
    header("Location: guest_home.php?error=" . urlencode($msg) . "#booking");
    exit;
}

if (preg_match('/[0-9]/', $guest_name) || !preg_match("/^[A-Za-z\s.\-']+$/", $guest_name) || mb_strlen($guest_name) < 2) {
    header("Location: guest_home.php?error=" . urlencode("Full Name must contain letters only.") . "#booking");
    exit;
}

if (!preg_match('/^09[0-9]{9}$/', $guest_phone)) {
    header("Location: guest_home.php?error=" . urlencode("Mobile Number must be 11 digits starting with 09.") . "#booking");
    exit;
}

if (!preg_match('/^[0-9]{11,13}$/', $payment_ref_no) || preg_match('/^(\d)\1+$/', $payment_ref_no)) {
    header("Location: guest_home.php?error=" . urlencode("Payment Reference Number must be 11 to 13 valid digits."));
    exit;
}

// Prevent reusing an already submitted Payment Reference Number
$dupCheck = $pdo->prepare("
    SELECT booking_id FROM bookings
    WHERE payment_ref_no = ? AND status != 'cancelled'
    LIMIT 1
");
$dupCheck->execute([$payment_ref_no]);
if ($dupCheck->fetch()) {
    header("Location: guest_home.php?error=" . urlencode("That Payment Reference Number has already been used in another reservation."));
    exit;
}

$base_guests       = max(1, (int)($_POST['base_guests'] ?? 1));
$additional_guests = max(0, (int)($_POST['additional_guests'] ?? 0));
$num_guests        = $base_guests + $additional_guests;
$num_adults        = $num_guests;
$num_children      = 0;

// Re-verify room availability & active maintenance lock server-side
$stmt = $pdo->prepare("
    SELECT * FROM rooms
    WHERE room_id = ?
      AND LOWER(COALESCE(status, 'available')) NOT IN ('maintenance', 'under_maintenance', 'major_repair', 'out_of_order')
      AND room_id NOT IN (
          SELECT room_id FROM bookings
          WHERE status IN ('pending_verification', 'confirmed', 'checked_in')
            AND (check_in < ? AND check_out > ?)
      )
");
$stmt->execute([$room_id, $check_out, $check_in]);
$room = $stmt->fetch();

if (!$room) {
    header("Location: guest_home.php?error=" . urlencode("Sorry, that room is no longer available for those dates."));
    exit;
}

// Enforce exact base capacity, max capacity, and extra pax limits per room
$typeLower = strtolower($room['room_type']);
$baseCap   = 2;
$maxCap    = 3;
$extraRate = 1000.00;

if (str_contains($typeLower, 'family')) {
    $baseCap   = 5;
    $maxCap    = 5;
    $extraRate = 0.00;
} elseif (str_contains($typeLower, 'event') || str_contains($typeLower, 'hall')) {
    $baseCap   = 30;
    $maxCap    = 40;
    $extraRate = 500.00;
} elseif (str_contains($typeLower, 'vip')) {
    $baseCap   = 2;
    $maxCap    = 4;
    $extraRate = 1500.00;
}

$maxExtraAllowed = max(0, $maxCap - $baseCap);
if ($num_guests > $maxCap || $additional_guests > $maxExtraAllowed) {
    header("Location: guest_home.php?error=" . urlencode("{$room['room_code']} allows up to {$maxCap} total pax ({$baseCap} base + max {$maxExtraAllowed} extra guests).") . "#booking");
    exit;
}

// Require GCash / Bank receipt screenshot upload
$payment_proof_path = null;
if (empty($_FILES['payment_proof']['name']) || $_FILES['payment_proof']['error'] !== UPLOAD_ERR_OK) {
    header("Location: guest_home.php?error=" . urlencode("Please upload your GCash / Bank payment receipt screenshot.") . "#booking");
    exit;
}

$uploadDir = __DIR__ . '/../uploads/receipts/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}
if ($_FILES['payment_proof']['size'] > 5 * 1024 * 1024) {
    header("Location: guest_home.php?error=" . urlencode("Receipt image must be 5MB or smaller.") . "#booking");
    exit;
}
$ext = strtolower(pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
    header("Location: guest_home.php?error=" . urlencode("Receipt must be a JPG, PNG, or WEBP image.") . "#booking");
    exit;
}
$fileName = 'receipt_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $uploadDir . $fileName)) {
    $payment_proof_path = 'uploads/receipts/' . $fileName;
} else {
    header("Location: guest_home.php?error=" . urlencode("Failed to upload payment receipt. Please try again.") . "#booking");
    exit;
}

$nights     = max(1, (int)(new DateTime($check_in))->diff(new DateTime($check_out))->days);
$dp_percent = (int)($pdo->query("SELECT downpayment_percent FROM payment_settings WHERE setting_id = 1")->fetchColumn() ?: 50);

// Compute exact extra pax based on total guests vs room's base capacity
$num_guests      = $base_guests + $additional_guests;
$extra_pax_count = max(0, $num_guests - $baseCap);
$extra_pax_fee   = ($extra_pax_count * $extraRate) * $nights;
$grand_total     = ((float)$room['base_rate'] * $nights) + $extra_pax_fee;
$downpayment     = round($grand_total * ($dp_percent / 100), 2);
$booking_ref     = 'BV-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

$ins = $pdo->prepare("
    INSERT INTO bookings (
        booking_ref, guest_id, guest_name, guest_email, guest_phone,
        room_id, check_in, check_out, num_guests, num_adults, num_children,
        extra_pax_count, extra_pax_fee,
        arrival_time, grand_total, downpayment, payment_method, payment_ref_no, payment_proof_path, special_requests
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$ins->execute([
    $booking_ref, $guest_id, $guest_name, $guest_email, $guest_phone,
    $room_id, $check_in, $check_out, $num_guests, $num_adults, $num_children,
    $extra_pax_count, $extra_pax_fee,
    $arrival_time, $grand_total, $downpayment, $payment_method, $payment_ref_no, $payment_proof_path, $special_requests ?: null
]);

$pdo->prepare("UPDATE room_waitlist SET status = 'booked' WHERE guest_email = ? AND room_id = ? AND status IN ('waiting', 'notified')")
    ->execute([$guest_email, $room_id]);

logActivity($pdo, $guest_id, 'guest', "Submitted booking {$booking_ref} (Method: {$payment_method}, Ref: {$payment_ref_no})");

header("Location: guest_dashboard.php?booked=" . urlencode($booking_ref));
exit;