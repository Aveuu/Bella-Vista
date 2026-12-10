<?php
require_once '../config/session.php';
startRoleSession('manager');

if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}

require_once '../config/db.php';
require_once '../config/activity_log.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $booking_id = (int)($_POST['booking_id'] ?? 0);
    $decision   = $_POST['decision'] ?? '';

    $stmt = $pdo->prepare("
        SELECT booking_ref, payment_ref_no, payment_method, status, room_id, check_in, check_out
        FROM bookings
        WHERE booking_id = ?
        LIMIT 1
    ");
    $stmt->execute([$booking_id]);
    $booking = $stmt->fetch();

    if (!$booking || $booking['status'] !== 'pending_verification') {
        header("Location: /bella_vista/manager/dashboard.php?error=" . urlencode("Reservation not found or already processed."));
        exit;
    }

    if ($decision === 'approve') {
        $payRef = trim((string)($booking['payment_ref_no'] ?? ''));

        if ($payRef === '') {
            header("Location: /bella_vista/manager/dashboard.php?error=" . urlencode("Cannot approve {$booking['booking_ref']}: Missing Payment Reference Number."));
            exit;
        }

        $upd = $pdo->prepare("
            UPDATE bookings
            SET status = 'confirmed',
                payment_verified = 1,
                verified_at = NOW()
            WHERE booking_id = ?
        ");
        $upd->execute([$booking_id]);

        $method = $booking['payment_method'] ?? 'QR';
        logActivity($pdo, $_SESSION['staff_id'], 'manager', "Verified {$method} payment (Ref: {$payRef}) and confirmed booking {$booking['booking_ref']}");

        header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Payment Ref ({$payRef}) verified! Booking {$booking['booking_ref']} is now CONFIRMED."));
        exit;

    } elseif ($decision === 'reject') {
        $upd = $pdo->prepare("
            UPDATE bookings
            SET status = 'cancelled',
                payment_verified = 0
            WHERE booking_id = ?
        ");
        $upd->execute([$booking_id]);

        // Automatically notify waitlisted guests whose dates overlap with the newly freed room
        $wMatch = $pdo->prepare("
            UPDATE room_waitlist w
            SET w.status = 'notified', w.notified_at = NOW()
            WHERE w.room_id = ?
              AND w.status = 'waiting'
              AND (w.check_in < ? AND w.check_out > ?)
              AND w.room_id NOT IN (
                  SELECT b.room_id FROM bookings b
                  WHERE b.status IN ('pending_verification', 'confirmed', 'checked_in')
                    AND (b.check_in < w.check_out AND b.check_out > w.check_in)
              )
        ");
        $wMatch->execute([$booking['room_id'], $booking['check_out'], $booking['check_in']]);

        logActivity($pdo, $_SESSION['staff_id'], 'manager', "Rejected payment (Ref: {$booking['payment_ref_no']}) and cancelled booking {$booking['booking_ref']}");

        header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Booking {$booking['booking_ref']} rejected and cancelled."));
        exit;
    }
}

header("Location: /bella_vista/manager/dashboard.php");
exit;