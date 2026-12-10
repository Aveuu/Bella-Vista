<?php
require '../config/auth_guard.php';
requireRole(['front_desk', 'manager', 'owner']);
require '../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard.php");
    exit;
}

$action   = $_POST['action'] ?? '';
$actor_id = (int)$_SESSION['user_id'];

try {
    if ($action === 'room_status') {
        $room_id = (int)($_POST['room_id'] ?? 0);
        $status  = $_POST['operational_status'] ?? '';
        $valid   = ['Available', 'Occupied', 'Housekeeping', 'Maintenance'];

        if (!$room_id || !in_array($status, $valid)) {
            throw new Exception("Invalid room or status.");
        }

        $roomStmt = $pdo->prepare("SELECT room_code, operational_status FROM rooms WHERE room_id = ?");
        $roomStmt->execute([$room_id]);
        $room = $roomStmt->fetch();

        $upd = $pdo->prepare("UPDATE rooms SET operational_status = ? WHERE room_id = ?");
        $upd->execute([$status, $room_id]);

        // Record in audit_logs
        $log = $pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'ROOM_STATUS_UPDATE', ?)");
        $log->execute([$actor_id, "Changed {$room['room_code']} from {$room['operational_status']} to {$status}"]);

        header("Location: dashboard.php?msg=" . urlencode("{$room['room_code']} updated to {$status}."));
        exit;
    }

    if ($action === 'reservation_checkin_out') {
        $res_id     = (int)($_POST['reservation_id'] ?? 0);
        $new_status = $_POST['booking_status'] ?? ''; // 'Checked-In' or 'Checked-Out'

        if (!$res_id || !in_array($new_status, ['Checked-In', 'Checked-Out'])) {
            throw new Exception("Invalid check-in/out action.");
        }

        $pdo->beginTransaction();

        $resStmt = $pdo->prepare("
            SELECT res.*, rm.room_code
            FROM reservations res
            JOIN rooms rm ON res.room_id = rm.room_id
            WHERE res.reservation_id = ? FOR UPDATE
        ");
        $resStmt->execute([$res_id]);
        $res = $resStmt->fetch();

        if (!$res) {
            throw new Exception("Reservation not found.");
        }

        // Update reservation status
        $updRes = $pdo->prepare("UPDATE reservations SET booking_status = ? WHERE reservation_id = ?");
        $updRes->execute([$new_status, $res_id]);

        // Automatically sync physical room status
        $targetRoomStatus = ($new_status === 'Checked-In') ? 'Occupied' : 'Housekeeping';
        $updRoom = $pdo->prepare("UPDATE rooms SET operational_status = ? WHERE room_id = ?");
        $updRoom->execute([$targetRoomStatus, $res['room_id']]);

        // Record in audit_logs
        $log = $pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'FRONT_DESK_MOVEMENT', ?)");
        $log->execute([$actor_id, "Marked {$res['booking_ref']} ({$res['room_code']}) as {$new_status}; room set to {$targetRoomStatus}"]);

        $pdo->commit();
        header("Location: dashboard.php?msg=" . urlencode("Reservation {$res['booking_ref']} marked as {$new_status}."));
        exit;
    }

    throw new Exception("Unknown action.");

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header("Location: dashboard.php?error=" . urlencode($e->getMessage()));
    exit;
}