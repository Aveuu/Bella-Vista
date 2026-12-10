<?php
require '../config/auth_guard.php';
requireRole(['manager', 'owner']);
require '../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard.php");
    exit;
}

$account_name       = trim($_POST['account_name'] ?? '');
$account_number     = trim($_POST['account_number'] ?? '');
$downpayment_pct    = (int)($_POST['downpayment_percent'] ?? 50);
$redirect           = ($_POST['source'] ?? 'manager') === 'owner' ? '../owner/dashboard.php' : 'dashboard.php';
$actor_id           = (int)$_SESSION['user_id'];

if (!$account_name || !$account_number || $downpayment_pct < 10 || $downpayment_pct > 100) {
    header("Location: {$redirect}?error=" . urlencode("Please enter valid account details and downpayment % (10–100%)."));
    exit;
}

$current = $pdo->query("SELECT qr_image_path FROM payment_settings WHERE setting_id = 1")->fetch();
$qr_db_path = $current['qr_image_path'] ?? 'uploads/qr/default_qr.png';

// Handle optional new QR image upload
if (!empty($_FILES['qr_image']['name']) && $_FILES['qr_image']['error'] === UPLOAD_ERR_OK) {
    $allowedExt = ['png', 'jpg', 'jpeg', 'webp'];
    $ext = strtolower(pathinfo($_FILES['qr_image']['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, $allowedExt)) {
        header("Location: {$redirect}?error=" . urlencode("Only PNG, JPG, or WEBP images are allowed for the QR code."));
        exit;
    }

    $uploadDir = '../uploads/qr/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $newFilename = 'payment_qr_' . time() . '.' . $ext;
    $destination = $uploadDir . $newFilename;

    if (!move_uploaded_file($_FILES['qr_image']['tmp_name'], $destination)) {
        header("Location: {$redirect}?error=" . urlencode("Failed to save uploaded QR image."));
        exit;
    }

    $qr_db_path = 'uploads/qr/' . $newFilename;
}

$upd = $pdo->prepare("
    UPDATE payment_settings
    SET account_name = ?, account_number = ?, qr_image_path = ?, downpayment_percent = ?, updated_by = ?
    WHERE setting_id = 1
");
$upd->execute([$account_name, $account_number, $qr_db_path, $downpayment_pct, $actor_id]);

$log = $pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'PAYMENT_QR_UPDATED', ?)");
$log->execute([$actor_id, "Updated Payment QR settings ({$account_name} / {$account_number}, Downpayment: {$downpayment_pct}%)"]);

header("Location: {$redirect}?msg=" . urlencode("Payment QR Code and downpayment settings updated live on the customer portal."));
exit;