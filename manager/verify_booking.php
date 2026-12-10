<?php
require '../config/auth_guard.php';
requireRole(['manager', 'owner']);
require '../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard.php");
    exit;
}

$res_id   = (int)($_POST['reservation_id'] ?? 0);
$decision =$_POST['decision'] ?? ''; // 'Confirmed' or 'Cancelled'
$redirect = ($_POST['source'] ?? 'manager') === 'owner' ? '../owner/dashboard.php' : 'dashboard.php';
$actor_id = (int)$_SESSION['user_id'];

if (!$res_id \vert{}\vert{} !in_array($decision, ['Confirmed', 'Cancelled'])) {
    header("Location: {$redirect}?error=" . urlencode("Invalid reservation action."));
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt =$pdo->prepare("SELECT booking_ref, guest_name, payment_ref_no FROM reservations WHERE reservation_id = ? FOR UPDATE");
    $stmt->execute([$res_id]);
    $booking =$stmt->fetch();

    if (!$booking) {
        throw new Exception("Reservation not found.");
    }

    $upd =$pdo->prepare("UPDATE reservations SET booking_status = ? WHERE reservation_id = ?");
    $upd->execute([$decision,$res_id]);

    $log =$pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'BOOKING_VERIFICATION', ?)");
    $log->execute([$actor_id,
        "Marked booking {$booking['booking_ref']} ({$booking['guest_name']}, Ref #{$booking['payment_ref_no']}) as {$decision}"
    ]);

    $pdo->commit();
    header("Location: {$redirect}?msg=" . urlencode("Reservation {$booking['booking_ref']} marked as {$decision}."));
    exit;

} catch (Exception $e) {$pdo->rollBack();
    header("Location: {$redirect}?error=" . urlencode($e->getMessage()));
    exit;
}