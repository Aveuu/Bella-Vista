<?php
require '../config/session.php';
startRoleSession('front_desk');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'front_desk') {
    header("Location: ../public/staff_login.php");
    exit;
}
require '../config/db.php';
require '../config/activity_log.php';

$booking_id = (int)($_POST['booking_id'] ?? 0);
$new_status = $_POST['new_status'] ?? '';

// Front Desk can ONLY transition confirmed -> checked_in -> checked_out
if (in_array($new_status, ['checked_in', 'checked_out'])) {
    $pdo->prepare("UPDATE bookings SET status = ? WHERE booking_id = ?")->execute([$new_status, $booking_id]);
    logActivity($pdo, $_SESSION['staff_id'], 'front_desk', "Updated booking #{$booking_id} to {$new_status}");
}

header("Location: dashboard.php");
exit;