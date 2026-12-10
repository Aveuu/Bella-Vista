<?php
session_start();
if (!isset($_SESSION['guest_id']) || ($_SESSION['role'] ?? '') !== 'guest') {
    header("Location: ../public/guest_login.php");
    exit;
}
require '../config/db.php';
require '../config/activity_log.php';

$booking_id = (int)($_POST['booking_id'] ?? 0);
$guest_id = $_SESSION['guest_id'];
$guest_email = $_SESSION['guest_email'];

// Verify ownership
$stmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_id = ? AND (guest_id = ? OR guest_email = ?)");
$stmt->execute([$booking_id, $guest_id, $guest_email]);
$booking = $stmt->fetch();

if (!$booking) {
    header("Location: dashboard.php?msg=" . urlencode("Booking not found."));
    exit;
}

// Enforce Policy #2: Cancellations < 3 days prior are not allowed
$days_until = (int)(new DateTime('today'))->diff(new DateTime($booking['check_in']))->format('%r%a');
if ($days_until < 3 || !in_array($booking['status'], ['pending_verification', 'confirmed'])) {
    header("Location: dashboard.php?msg=" . urlencode("Cancellations less than 3 days before check-in are not permitted."));
    exit;
}

$pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?")->execute([$booking_id]);

// Notify waitlisted guests for the same room & overlapping dates (since $days_until >= 3)
$wStmt = $pdo->prepare("
    UPDATE room_waitlist w
    SET w.status = 'notified',
        w.notified_at = NOW()
    WHERE w.room_id = ?
      AND w.status = 'waiting'
      AND (w.check_in < ? AND w.check_out > ?)
      AND w.room_id NOT IN (
          SELECT b.room_id FROM bookings b
          WHERE b.status IN ('pending_verification', 'confirmed', 'checked_in')
            AND (b.check_in < w.check_out AND b.check_out > w.check_in)
      )
");
$wStmt->execute([$booking['room_id'], $booking['check_out'], $booking['check_in']]);

logActivity($pdo, $guest_id, 'guest', "Cancelled booking {$booking['booking_ref']}");

header("Location: dashboard.php?msg=" . urlencode("Reservation {$booking['booking_ref']} has been cancelled."));
exit;