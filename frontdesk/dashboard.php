<?php
require '../config/session.php';
startRoleSession('front_desk');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'front_desk') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}
if (!empty($_SERVER['PATH_INFO'])) {
    header("Location: /bella_vista/frontdesk/dashboard.php");
    exit;
}

require '../config/db.php';
require '../config/activity_log.php';
require_once '../config/security_deposit.php';
date_default_timezone_set('Asia/Manila');
ensureSecurityDepositSchema($pdo);

// Kunin ang flash message mula sa PRG redirect para walang Form Resubmission bug
$success = $_SESSION['fd_flash_success'] ?? '';
$error   = $_SESSION['fd_flash_error'] ?? '';
unset($_SESSION['fd_flash_success'], $_SESSION['fd_flash_error']);

$lifecycleMeta = [
    'VD' => [
        'stage'   => 'Before Cleaning',
        'code'    => 'Vacant and Dirty (VD) / On-Change',
        'meaning' => 'Awaiting cleaning and inspection after guest checkout.',
        'highlight' => 'dirty'
    ],
    'VR' => [
        'stage'   => 'After Inspection',
        'code'    => 'Vacant and Ready (VR) / VCI',
        'meaning' => 'Clean, inspected, and ready for the next arrival.',
        'highlight' => 'ready'
    ],
    'OOS' => [
        'stage'   => 'Maintenance Hold',
        'code'    => 'Out of Service (OOS)',
        'meaning' => 'Minor issue or missing item; hold until fixed.',
        'highlight' => 'maintenance'
    ],
    'OOO' => [
        'stage'   => 'Major Repair Hold',
        'code'    => 'Out of Order (OOO)',
        'meaning' => 'Major repair required; hold until fixed and re-inspected.',
        'highlight' => 'hold'
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $room_id = (int)($_POST['room_id'] ?? 0);

    try {
        $rStmt = $pdo->prepare("SELECT * FROM rooms WHERE room_id = ? LIMIT 1");
        $rStmt->execute([$room_id]);
        $room = $rStmt->fetch(PDO::FETCH_ASSOC);

        if ($room) {
            if ($action === 'collect_security_deposit') {
                $booking_id = (int)($_POST['booking_id'] ?? 0);
                $methodInput = $_POST['security_deposit_method'] ?? '';
                $referenceInput = $_POST['security_deposit_reference'] ?? '';
                $method = is_string($methodInput) ? trim($methodInput) : '';
                $reference = is_string($referenceInput) ? trim($referenceInput) : '';
                $allowedMethods = ['Cash', 'GCash/Bank', 'Card', 'Other'];

                if ($booking_id <= 0 || !in_array($method, $allowedMethods, true) || strlen($reference) > 80) {
                    $error = "Invalid security deposit collection details.";
                } else {
                    $bookingStmt = $pdo->prepare("
                        SELECT booking_ref, guest_name, check_in, security_deposit_amount,
                               security_deposit_status, security_deposit_collected_at
                        FROM bookings
                        WHERE booking_id = ? AND room_id = ? AND status = 'confirmed'
                          AND check_in >= CURDATE()
                        LIMIT 1
                    ");
                    $bookingStmt->execute([$booking_id, $room_id]);
                    $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$booking || $booking['check_in'] < date('Y-m-d')) {
                        $error = "This booking is not eligible for deposit collection.";
                    } elseif ($booking['security_deposit_status'] !== 'uncollected' || !empty($booking['security_deposit_collected_at'])) {
                        $error = "The security deposit has already been recorded for this booking.";
                    } else {
                        $collectStmt = $pdo->prepare("
                            UPDATE bookings
                            SET security_deposit_status = 'collected',
                                security_deposit_collected_at = NOW(),
                                security_deposit_method = ?,
                                security_deposit_reference = ?
                            WHERE booking_id = ? AND room_id = ? AND status = 'confirmed'
                              AND security_deposit_status = 'uncollected'
                              AND security_deposit_collected_at IS NULL
                        ");
                        $collectStmt->execute([$method, $reference !== '' ? $reference : null, $booking_id, $room_id]);

                        if ($collectStmt->rowCount() !== 1) {
                            $error = "The deposit could not be recorded. Refresh and verify the booking status.";
                        } else {
                            $depositAmount = (float)$booking['security_deposit_amount'];
                            logActivity(
                                $pdo,
                                $_SESSION['staff_id'],
                                'front_desk',
                                "Collected ₱" . number_format($depositAmount, 2) . " security deposit for {$booking['booking_ref']} ({$method})"
                            );
                            $success = "₱" . number_format($depositAmount, 2) . " security deposit recorded for {$booking['booking_ref']}.";
                        }
                    }
                }
            } elseif ($action === 'settle_security_deposit_refund') {
                $booking_id = (int)($_POST['booking_id'] ?? 0);
                $methodInput = $_POST['security_deposit_refund_method'] ?? '';
                $referenceInput = $_POST['security_deposit_refund_reference'] ?? '';
                $method = is_string($methodInput) ? trim($methodInput) : '';
                $reference = is_string($referenceInput) ? trim($referenceInput) : '';
                $allowedMethods = ['Cash', 'GCash/Bank', 'Card', 'Other'];

                if ($booking_id <= 0 || !in_array($method, $allowedMethods, true) || strlen($reference) > 80) {
                    $error = "Invalid security deposit refund details.";
                } else {
                    $bookingStmt = $pdo->prepare("
                        SELECT booking_ref, guest_name, security_deposit_refund_amount
                        FROM bookings
                        WHERE booking_id = ? AND room_id = ? AND status = 'checked_out'
                          AND security_deposit_status = 'refund_due'
                        LIMIT 1
                    ");
                    $bookingStmt->execute([$booking_id, $room_id]);
                    $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$booking) {
                        $error = "This booking has no outstanding security deposit refund.";
                    } else {
                        $refundStmt = $pdo->prepare("
                            UPDATE bookings
                            SET security_deposit_status = 'refunded',
                                security_deposit_settled_at = NOW(),
                                security_deposit_refund_method = ?,
                                security_deposit_refund_reference = ?
                            WHERE booking_id = ? AND room_id = ? AND status = 'checked_out'
                              AND security_deposit_status = 'refund_due'
                        ");
                        $refundStmt->execute([$method, $reference !== '' ? $reference : null, $booking_id, $room_id]);

                        if ($refundStmt->rowCount() !== 1) {
                            $error = "The refund could not be recorded. Refresh and verify the booking status.";
                        } else {
                            $refundAmount = (float)$booking['security_deposit_refund_amount'];
                            logActivity(
                                $pdo,
                                $_SESSION['staff_id'],
                                'front_desk',
                                "Recorded ₱" . number_format($refundAmount, 2) . " security deposit refund for {$booking['booking_ref']} ({$method})"
                            );
                            $success = "₱" . number_format($refundAmount, 2) . " security deposit refund recorded for {$booking['booking_ref']}.";
                        }
                    }
                }
            } elseif ($action === 'update_room_lifecycle') {
                $new_hk = $_POST['housekeeping_status'] ?? 'VD';
                $notes  = trim($_POST['housekeeping_notes'] ?? '');

                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS major_repair_requests (
                        repair_id INT AUTO_INCREMENT PRIMARY KEY,
                        room_id INT NOT NULL,
                        room_code VARCHAR(50) NOT NULL,
                        reported_by INT NULL,
                        reported_by_name VARCHAR(120) NULL,
                        issue_description TEXT NOT NULL,
                        status ENUM('pending_manager', 'pending_owner', 'approved_maintenance', 'rejected', 'resolved') NOT NULL DEFAULT 'pending_manager',
                        manager_id INT NULL,
                        manager_notes TEXT NULL,
                        manager_confirmed_at DATETIME NULL,
                        owner_id INT NULL,
                        owner_notes TEXT NULL,
                        owner_approved_at DATETIME NULL,
                        resolved_at DATETIME NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");

                if (!isset($lifecycleMeta[$new_hk])) {
                    $error = "Invalid Room Status Lifecycle code.";
                } elseif ($new_hk === 'OOO') {
                    $issueDesc = $notes !== '' ? $notes : 'Major repair needed reported by staff.';
                    $staffName = $_SESSION['full_name'] ?? 'Front Desk Staff';

                    $pdo->prepare("
                        INSERT INTO major_repair_requests (room_id, room_code, reported_by, reported_by_name, issue_description, status)
                        VALUES (?, ?, ?, ?, ?, 'pending_manager')
                    ")->execute([$room_id, $room['room_code'], $_SESSION['staff_id'], $staffName, $issueDesc]);

                    $pdo->prepare("
                        UPDATE rooms
                        SET housekeeping_notes = ?,
                            housekeeping_updated_at = NOW()
                        WHERE room_id = ?
                    ")->execute(["[Major Repair Reported - Awaiting Manager & Owner Approval] " . $issueDesc, $room_id]);

                    try {
                        $pdo->prepare("
                            INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                            VALUES (?, 'front_desk', 'manager', ?, ?, 0)
                        ")->execute([
                            $_SESSION['staff_id'],
                            "Major Repair Alert: {$room['room_code']} (Needs Manager Confirmation)",
                            "Staff {$staffName} reported a major repair for {$room['room_code']}: \"{$issueDesc}\". Please confirm and forward to Owner."
                        ]);
                    } catch (Throwable $ignore) {}

                    logActivity($pdo, $_SESSION['staff_id'], 'front_desk', "Reported Major Repair for {$room['room_code']} (Sent to Manager)");
                    $success = "Major repair report for {$room['room_code']} has been sent to the Manager for confirmation (and then Owner approval before Under Maintenance takes effect).";
                } else {
                    $stillInStmt = $pdo->prepare("SELECT booking_id, booking_ref, guest_name FROM bookings WHERE room_id = ? AND status = 'checked_in' ORDER BY booking_id DESC LIMIT 1");
                    $stillInStmt->execute([$room_id]);
                    $activeGuestRow = $stillInStmt->fetch(PDO::FETCH_ASSOC);

                    if ($new_hk === 'VR') {
                        $targetBid = $activeGuestRow ? (int)$activeGuestRow['booking_id'] : 0;
                        if ($targetBid <= 0) {
                            $latestCo = $pdo->prepare("
                                SELECT booking_id FROM bookings
                                WHERE room_id = ? AND status = 'checked_out'
                                ORDER BY booking_id DESC LIMIT 1
                            ");
                            $latestCo->execute([$room_id]);
                            $targetBid = (int)$latestCo->fetchColumn();
                        }
                        if ($targetBid > 0) {
                            $pdo->prepare("
                                UPDATE bookings
                                SET inspection_status = IF(inspection_status IN ('damage_reported', 'approved', 'rejected'), inspection_status, 'cleared'),
                                    inspection_notes = IF(inspection_status IN ('damage_reported', 'approved', 'rejected'), inspection_notes, ?),
                                    inspected_by = ?,
                                    inspected_at = NOW()
                                WHERE booking_id = ?
                            ")->execute([
                                $notes ?: 'After Inspection: Vacant and Ready (VR / VCI). Cleared for Check-Out.',
                                $_SESSION['staff_id'],
                                $targetBid
                            ]);
                        }
                        $roomFrontStatus = $activeGuestRow ? 'occupied' : 'available';
                    } else {
                        $curStatus = strtolower(trim((string)($room['status'] ?? 'available')));
                        if ($activeGuestRow) {
                            $roomFrontStatus = 'occupied';
                        } elseif ($new_hk === 'OOS' || $curStatus === 'maintenance') {
                            $roomFrontStatus = 'maintenance';
                        } else {
                            $roomFrontStatus = 'available';
                        }
                    }

                    $pdo->prepare("
                        UPDATE rooms
                        SET housekeeping_status = ?,
                            housekeeping_notes = ?,
                            housekeeping_updated_at = NOW(),
                            status = ?
                        WHERE room_id = ?
                    ")->execute([$new_hk, $notes !== '' ? $notes : null, $roomFrontStatus, $room_id]);

                    $label = $lifecycleMeta[$new_hk]['code'];

                    if ($new_hk === 'VR' && $activeGuestRow) {
                        try {
                            $pdo->prepare("
                                INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                                VALUES (?, 'front_desk', 'manager', ?, ?, 0)
                            ")->execute([
                                $_SESSION['staff_id'],
                                "Ready for Check-Out Approval: {$room['room_code']} ({$activeGuestRow['booking_ref']})",
                                "Staff updated {$room['room_code']} ({$activeGuestRow['guest_name']}) to After Inspection: Vacant and Ready (VR / VCI). Manager can now Approve Check-Out."
                            ]);
                        } catch (Throwable $ignore) {}
                    }

                    logActivity($pdo, $_SESSION['staff_id'], 'front_desk', "Updated {$room['room_code']} lifecycle to {$label}");
                    $success = ($new_hk === 'VR' && $activeGuestRow)
                        ? "Room {$room['room_code']} updated to {$label}. Manager Dashboard is now unlocked to Approve Check-Out."
                        : "Room {$room['room_code']} updated to {$label}.";
                }

            } elseif ($action === 'report_inspection_violation') {
                $booking_id      = (int)($_POST['booking_id'] ?? 0);
                $has_damage      = isset($_POST['policy_damage']);
                $has_smoking     = isset($_POST['policy_smoking']);
                $custom_dmg_fee  = $has_damage ? max(0, (float)($_POST['damage_fee'] ?? 0)) : 0.00;
                $smoking_fine    = $has_smoking ? 2000.00 : 0.00;
                $total_fine      = $custom_dmg_fee + $smoking_fine;
                $notes           = trim($_POST['inspection_notes'] ?? '');
                $post_room_hk    = $_POST['post_violation_hk'] ?? 'VD';

                if (!$has_damage && !$has_smoking) {
                    $error = "Please select at least one policy violated (3. Damage Policy or 4. No Smoking Policy ₱2,000).";
                } elseif ($has_damage && $custom_dmg_fee <= 0) {
                    $error = "Please enter the Damage Policy repair/replacement fine amount (₱).";
                } elseif ($notes === '') {
                    $error = "Please provide inspection details describing the violation.";
                } elseif (empty($_FILES['violation_proof']['name']) || $_FILES['violation_proof']['error'] !== UPLOAD_ERR_OK) {
                    $error = "Camera photo proof is required. Please capture a photo so Manager and Guest can verify the violation.";
                } elseif ($_FILES['violation_proof']['size'] > 5 * 1024 * 1024) {
                    $error = "Photo proof must be 5MB or smaller.";
                } else {
                    $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime  = $finfo->file($_FILES['violation_proof']['tmp_name']);

                    if (!isset($allowedMimes[$mime])) {
                        $error = "Photo proof must be a valid JPG, PNG, or WEBP image.";
                    } else {
                        $ext = $allowedMimes[$mime];
                        if ($booking_id <= 0) {
                            $findB = $pdo->prepare("
                                SELECT booking_id FROM bookings
                                WHERE room_id = ? AND status IN ('checked_in','checked_out')
                                ORDER BY FIELD(status, 'checked_in', 'checked_out'), booking_id DESC LIMIT 1
                            ");
                            $findB->execute([$room_id]);
                            $booking_id = (int)$findB->fetchColumn();
                        }

                        $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_id = ? LIMIT 1");
                        $bStmt->execute([$booking_id]);
                        $targetBooking = $bStmt->fetch(PDO::FETCH_ASSOC);

                        if (!$targetBooking) {
                            $error = "No active or recent guest booking found linked to {$room['room_code']} to bill the policy fine.";
                        } else {
                            $uploadDir = __DIR__ . '/../uploads/damages/';
                            if (!is_dir($uploadDir)) {
                                mkdir($uploadDir, 0755, true);
                            }
                            // Security: Prevent direct script execution in upload directory
                            if (!file_exists($uploadDir . '.htaccess')) {
                                file_put_contents($uploadDir . '.htaccess', "php_flag engine off\nOptions -Indexes\n");
                            }
                            if (!file_exists($uploadDir . 'index.php')) {
                                file_put_contents($uploadDir . 'index.php', "<?php // Silence is golden");
                            }

                            $fileName = 'policy_' . $targetBooking['booking_ref'] . '_' . time() . '.' . $ext;
                            if (move_uploaded_file($_FILES['violation_proof']['tmp_name'], $uploadDir . $fileName)) {
                                $proofPath = 'uploads/damages/' . $fileName;

                                $violatedLabels = [];
                                if ($has_damage)  $violatedLabels[] = "3. Damage Policy (₱" . number_format($custom_dmg_fee, 2) . ")";
                                if ($has_smoking) $violatedLabels[] = "4. No Smoking Policy (₱2,000.00)";
                                $policySummary = implode(' + ', $violatedLabels);

                                $fullNotes = "[{$policySummary}] " . $notes;

                                $dupCheck = $pdo->prepare("
                                    SELECT booking_id FROM bookings
                                    WHERE booking_id = ?
                                      AND inspection_status = 'damage_reported'
                                      AND fine_settled = 0
                                      AND policy_violated = ?
                                      AND inspection_notes = ?
                                ");
                                $dupCheck->execute([$booking_id, $policySummary, $fullNotes]);

                                if (!$dupCheck->fetch()) {
                                    $prevStatus = $targetBooking['inspection_status'] ?? '';
                                    $isFreshOrRejected = in_array($prevStatus, ['', 'not_inspected', 'cleared', 'rejected'], true);

                                    $sqlFineUpdate = $isFreshOrRejected
                                        ? "UPDATE bookings
                                           SET inspection_status = 'damage_reported',
                                               policy_violated = ?,
                                               inspection_notes = ?,
                                               damage_fee = ?,
                                               smoking_fine = ?,
                                               fine_settled = 0,
                                               fine_approved = 0,
                                               damage_proof_path = ?,
                                               inspected_by = ?,
                                               inspected_at = NOW()
                                           WHERE booking_id = ?"
                                        : "UPDATE bookings
                                           SET inspection_status = 'damage_reported',
                                               policy_violated = CONCAT(COALESCE(policy_violated, ''), ' + ', ?),
                                               inspection_notes = CONCAT(COALESCE(inspection_notes, ''), ' | ', ?),
                                               damage_fee = damage_fee + ?,
                                               smoking_fine = smoking_fine + ?,
                                               fine_settled = 0,
                                               fine_approved = 0,
                                               damage_proof_path = ?,
                                               inspected_by = ?,
                                               inspected_at = NOW()
                                           WHERE booking_id = ?";

                                    $pdo->prepare($sqlFineUpdate)->execute([
                                        $policySummary,
                                        $fullNotes,
                                        $custom_dmg_fee,
                                        $smoking_fine,
                                        $proofPath,
                                        $_SESSION['staff_id'],
                                        $booking_id
                                    ]);
                                }

                                $validHk = in_array($post_room_hk, ['VD', 'OOS', 'OOO'], true) ? $post_room_hk : 'VD';

                                if ($has_damage && $validHk === 'OOO') {
                                    $staffName = $_SESSION['full_name'] ?? 'Front Desk Staff';
                                    $pdo->prepare("
                                        INSERT INTO major_repair_requests (room_id, room_code, reported_by, reported_by_name, issue_description, status)
                                        VALUES (?, ?, ?, ?, ?, 'pending_manager')
                                    ")->execute([$room_id, $room['room_code'], $_SESSION['staff_id'], $staffName, "Major Property Damage ({$policySummary}): {$notes}"]);

                                    $pdo->prepare("
                                        UPDATE rooms
                                        SET housekeeping_notes = ?,
                                            housekeeping_updated_at = NOW()
                                        WHERE room_id = ?
                                    ")->execute(["[Major Repair Reported - Awaiting Manager & Owner Approval] {$policySummary}", $room_id]);
                                } else {
                                    $safeHk = ($validHk === 'OOO') ? 'VD' : $validHk;
                                    $pdo->prepare("
                                        UPDATE rooms
                                        SET housekeeping_status = ?,
                                            housekeeping_notes = ?,
                                            housekeeping_updated_at = NOW()
                                        WHERE room_id = ?
                                    ")->execute([$safeHk, "Inspection violation reported ({$policySummary}) — Awaiting Manager fine approval.", $room_id]);
                                }

                                try {
                                    $pdo->prepare("
                                        INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                                        VALUES (?, 'front_desk', 'manager', ?, ?, 0)
                                    ")->execute([
                                        $_SESSION['staff_id'],
                                        "Inspection Policy Violation: {$room['room_code']} ({$targetBooking['booking_ref']})",
                                        "Staff reported {$policySummary} for {$targetBooking['guest_name']} ({$targetBooking['booking_ref']} in {$room['room_code']}). Total Fine Billed: ₱" . number_format($total_fine, 2) . " — Details: {$notes}"
                                    ]);
                                } catch (Throwable $ignore) {}
                                if ($total_fine > 5000) {
                                try {
                                    $pdo->prepare("
                                        INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                                        VALUES (?, 'front_desk', 'owner', ?, ?, 0)
                                    ")->execute([
                                        $_SESSION['staff_id'],
                                        "Tier-2 Escalation (> ₱5,000): {$room['room_code']} ({$targetBooking['booking_ref']})",
                                        "Staff reported {$policySummary} for {$targetBooking['guest_name']} ({$targetBooking['booking_ref']} in {$room['room_code']}). Total Fine Billed: ₱" . number_format($total_fine, 2) . " (Exceeds ₱5,000 Manager limit — requires Owner approval) — Details: {$notes}"
                                    ]);
                                } catch (Throwable $ignore) {}
                            }

                                logActivity($pdo, $_SESSION['staff_id'], 'front_desk', "Reported {$policySummary} on {$room['room_code']} ({$targetBooking['booking_ref']}) — Total Fine: ₱" . number_format($total_fine, 2));
                                $approverRoleLabel = ($total_fine > 5000) ? 'Owner (Tier-2 Escalation > ₱5,000)' : 'Manager';
                                $success = "Policy Violation & ₱" . number_format($total_fine, 2) . " fine reported for {$targetBooking['booking_ref']} ({$targetBooking['guest_name']}). Awaiting {$approverRoleLabel} approval before appearing on Check-Out bill.";
                            } else {
                                $error = "Failed to save camera photo proof.";
                            }
                        }
                    }
                }
            }
        }
    } catch (PDOException $e) {
        $error = "Database error: " . $e->getMessage();
    }

    // PRG Pattern: I-save ang alert sa session at mag-redirect para hindi mag-Form Resubmission kapag nag-reload
    if ($success !== '') $_SESSION['fd_flash_success'] = $success;
    if ($error !== '')   $_SESSION['fd_flash_error']   = $error;
    header("Location: /bella_vista/frontdesk/dashboard.php");
    exit;
}

// Fixed JOIN: Hindi na lalabas ang lumang violation kapag Vacant & Ready (VR) na ang kwarto
$roomsList = $pdo->query("
    SELECT r.*,
           b.booking_id AS latest_booking_id,
           b.booking_ref AS latest_booking_ref,
           b.guest_name AS latest_guest_name,
           b.check_in AS latest_check_in,
           b.check_out AS latest_check_out,
           b.status AS latest_booking_status,
           b.inspection_status,
           b.inspection_notes,
           b.fine_approved,
           b.fine_settled,
           b.damage_fee,
           b.smoking_fine,
           b.policy_violated,
           b.damage_proof_path,
           b.security_deposit_amount,
           b.security_deposit_status,
           b.security_deposit_collected_at,
           b.security_deposit_method,
           b.security_deposit_reference
    FROM rooms r
    LEFT JOIN bookings b ON b.booking_id = (
        SELECT b2.booking_id
        FROM bookings b2
        WHERE b2.room_id = r.room_id
          AND (
            b2.status = 'checked_in'
            OR (r.housekeeping_status <> 'VR' AND b2.status IN ('confirmed', 'checked_out'))
          )
        ORDER BY FIELD(b2.status, 'checked_in', 'confirmed', 'checked_out'), b2.booking_id DESC
        LIMIT 1
    )
    ORDER BY r.room_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$securityDepositRefunds = $pdo->query("
    SELECT b.booking_id, b.room_id, b.booking_ref, b.guest_name, b.security_deposit_amount,
           b.security_deposit_deduction, b.security_deposit_refund_amount, r.room_code
    FROM bookings b
    JOIN rooms r ON r.room_id = b.room_id
    WHERE b.status = 'checked_out' AND b.security_deposit_status = 'refund_due'
    ORDER BY b.checked_out_at ASC, b.booking_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$securityDepositArrivals = $pdo->query("
    SELECT b.booking_id, b.room_id, b.booking_ref, b.guest_name, b.check_in, b.check_out,
           b.security_deposit_amount, b.security_deposit_status,
           b.security_deposit_collected_at, b.security_deposit_method, b.security_deposit_reference,
           r.room_code
    FROM bookings b
    JOIN rooms r ON r.room_id = b.room_id
    WHERE b.status = 'confirmed' AND b.check_in >= CURDATE()
    ORDER BY b.check_in ASC, b.booking_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$readyCount = count(array_filter($roomsList, fn($r) => ($r['housekeeping_status'] ?? 'VR') === 'VR'));
$dirtyCount = count(array_filter($roomsList, fn($r) => in_array($r['housekeeping_status'] ?? '', ['VD', 'VD_IN_PROGRESS', 'VC'], true)));
$holdCount  = count(array_filter($roomsList, fn($r) => in_array($r['housekeeping_status'] ?? '', ['OOS', 'OOO'], true)));
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Staff Portal | Bella Vista Hotel & Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-primary: #FAF5F9;
      --bg-secondary: #F2E6F0;
      --bg-card: #FFFFFF;
      --text-primary: #261224;
      --text-secondary: #593254;
      --text-muted: #845B7E;
      --accent-primary: #8E4585;
      --accent-secondary: #A65A9C;
      --accent-gold: #73346B;
      --border-subtle: rgba(142, 69, 133, 0.18);
      --nav-bg: rgba(31, 13, 29, 0.97);
      --highlight-ready: #166534;
      --highlight-ready-bg: rgba(22, 101, 52, 0.10);
      --highlight-ready-border: rgba(22, 101, 52, 0.32);
      --highlight-dirty: #92400E;
      --highlight-dirty-bg: rgba(146, 64, 14, 0.10);
      --highlight-dirty-border: rgba(146, 64, 14, 0.32);
      --highlight-hold: #9F1239;
      --highlight-hold-bg: rgba(159, 18, 57, 0.10);
      --highlight-hold-border: rgba(159, 18, 57, 0.32);
      --highlight-info: #075985;
      --highlight-info-bg: rgba(7, 89, 133, 0.10);
      --highlight-info-border: rgba(7, 89, 133, 0.32);
      --highlight-maintenance: #9A3412;
      --highlight-maintenance-bg: rgba(154, 52, 18, 0.10);
      --highlight-maintenance-border: rgba(154, 52, 18, 0.32);
      --highlight-accent: #6D2864;
      --highlight-accent-bg: rgba(109, 40, 100, 0.10);
      --highlight-accent-border: rgba(109, 40, 100, 0.32);
    }

    [data-theme="dark"] {
      --bg-primary: #170B16;
      --bg-secondary: #221120;
      --bg-card: #2B1629;
      --text-primary: #FAF3F9;
      --text-secondary: #E3C9DF;
      --text-muted: #B48EB0;
      --accent-primary: #D99BD2;
      --accent-secondary: #B96CB0;
      --accent-gold: #E8BCE3;
      --border-subtle: rgba(217, 155, 210, 0.22);
      --nav-bg: rgba(22, 9, 20, 0.98);
      --highlight-ready: #34D399;
      --highlight-ready-bg: rgba(16, 185, 129, 0.15);
      --highlight-ready-border: rgba(52, 211, 153, 0.38);
      --highlight-dirty: #FBBF24;
      --highlight-dirty-bg: rgba(245, 158, 11, 0.15);
      --highlight-dirty-border: rgba(251, 191, 36, 0.38);
      --highlight-hold: #FB7185;
      --highlight-hold-bg: rgba(244, 63, 94, 0.15);
      --highlight-hold-border: rgba(251, 113, 133, 0.38);
      --highlight-info: #38BDF8;
      --highlight-info-bg: rgba(14, 165, 233, 0.15);
      --highlight-info-border: rgba(56, 189, 248, 0.38);
      --highlight-maintenance: #FB923C;
      --highlight-maintenance-bg: rgba(249, 115, 22, 0.15);
      --highlight-maintenance-border: rgba(251, 146, 60, 0.38);
      --highlight-accent: #E8BCE3;
      --highlight-accent-bg: rgba(142, 69, 133, 0.20);
      --highlight-accent-border: rgba(217, 155, 210, 0.38);
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 15px;
      line-height: 1.6;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.35s ease, color 0.35s ease;
      overflow-x: hidden;
    }
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    @keyframes bvFadeIn {
      from { opacity: 0; transform: translateY(6px); }
      to   { opacity: 1; transform: translateY(0); }
    }
    .portal-smooth-enter {
      animation: bvFadeIn 0.28s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    ::-webkit-scrollbar { width: 8px; }
    ::-webkit-scrollbar-track { background: #170B16; }
    ::-webkit-scrollbar-thumb { background: linear-gradient(180deg, #A65A9C, #692E62); border-radius: 99px; }

    .staff-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: border-color 0.3s ease, box-shadow 0.3s ease, background-color 0.3s ease;
    }
    .staff-hero-gradient {
      background: linear-gradient(125deg, #4A1E45 0%, #6F2F68 48%, #8E4585 82%, #592453 100%);
    }
    .staff-table-head {
      background: linear-gradient(90deg, #4A1E45 0%, #6F2F68 55%, #8E4585 100%);
    }
    .staff-accent-pill {
      background: linear-gradient(90deg, #E8BCE3 0%, #F7E4F5 100%);
      color: #2B1028;
    }
    .staff-berry-btn {
      background: linear-gradient(90deg, #6F2F68 0%, #8E4585 100%);
      color: #FAF0F9;
    }
    .staff-highlight {
      color: var(--highlight-color);
      background-color: var(--highlight-bg);
      border-color: var(--highlight-border);
    }
    .staff-highlight-text {
      color: var(--highlight-color);
    }
    .staff-highlight-panel {
      background-color: var(--highlight-bg);
      border-color: var(--highlight-border);
    }
    .staff-highlight-row {
      background-color: var(--highlight-bg);
    }
    .staff-card[data-highlight] {
      border-left-color: var(--highlight-color);
    }
    [data-highlight="ready"] {
      --highlight-color: var(--highlight-ready);
      --highlight-bg: var(--highlight-ready-bg);
      --highlight-border: var(--highlight-ready-border);
    }
    [data-highlight="dirty"] {
      --highlight-color: var(--highlight-dirty);
      --highlight-bg: var(--highlight-dirty-bg);
      --highlight-border: var(--highlight-dirty-border);
    }
    [data-highlight="hold"] {
      --highlight-color: var(--highlight-hold);
      --highlight-bg: var(--highlight-hold-bg);
      --highlight-border: var(--highlight-hold-border);
    }
    [data-highlight="info"] {
      --highlight-color: var(--highlight-info);
      --highlight-bg: var(--highlight-info-bg);
      --highlight-border: var(--highlight-info-border);
    }
    [data-highlight="maintenance"] {
      --highlight-color: var(--highlight-maintenance);
      --highlight-bg: var(--highlight-maintenance-bg);
      --highlight-border: var(--highlight-maintenance-border);
    }
    [data-highlight="accent"] {
      --highlight-color: var(--highlight-accent);
      --highlight-bg: var(--highlight-accent-bg);
      --highlight-border: var(--highlight-accent-border);
    }

    .inspection-camera-frame {
      aspect-ratio: 4 / 3;
      background: #170B16;
    }

    .inspection-camera-frame video,
    .inspection-camera-frame img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }

    @media (max-width: 640px) {
      body {
        font-size: 14px;
      }

      .staff-mobile-nav {
        min-height: 0;
        padding-top: 0.65rem;
        padding-bottom: 0.65rem;
      }

      .staff-modal-heading {
        font-size: 1.25rem;
        line-height: 1.25;
      }
    }
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- TOP COMMAND NAVIGATION BAR -->
  <nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-[#D99BD2]/20">
    <div class="staff-mobile-nav max-w-[1480px] mx-auto px-3 sm:px-6 lg:px-8 min-h-20 py-3 flex items-center justify-between gap-2 sm:gap-3">
      <a href="/bella_vista/frontdesk/dashboard.php" class="flex items-center gap-2 sm:gap-3.5 shrink-0 group">
        <div class="w-12 h-12 sm:w-16 sm:h-16 rounded-full border-2 border-[#D99BD2]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#D99BD2]/25 transition shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <span class="font-serif text-lg sm:text-2xl lg:text-3xl font-bold tracking-[0.08em] sm:tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
          <span class="text-[10px] sm:text-xs uppercase tracking-[0.18em] sm:tracking-[0.22em] text-[#D99BD2] block mt-1">Staff Portal</span>
        </div>
      </a>

      <div class="hidden xl:flex items-center gap-2.5 text-xs uppercase tracking-[0.12em] font-bold">
        <a href="#roomStatusSection"
           class="staff-accent-pill px-4 py-2 rounded-full inline-flex items-center gap-2 shadow-sm">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
          </svg>
          <span>Room Status</span>
        </a>

        <a href="#lifecycleGuideSection"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#D99BD2]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
          </svg>
          <span>Status Guide</span>
        </a>

        <a href="#inboxSection"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#D99BD2]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
          </svg>
          <span>Manager Alerts</span>
          <span id="navUnreadPill" class="hidden px-2 py-0.5 rounded-full bg-[#E8BCE3] text-[#2B1028] text-xs font-extrabold">0</span>
        </a>
      </div>

      <div class="flex items-center gap-1.5 sm:gap-2.5 shrink-0">
        <span class="hidden sm:inline-flex items-center gap-2 px-3.5 py-2 rounded-full border border-emerald-400/35 bg-emerald-500/15 text-emerald-200 text-xs font-bold uppercase tracking-wider">
          <span class="w-2 h-2 rounded-full bg-emerald-400 animate-ping"></span>
          Live Sync
        </span>

        <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
                aria-label="Toggle color theme" title="Toggle color theme"
                class="px-2.5 sm:px-3.5 py-2 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 text-xs font-semibold flex items-center gap-1.5 transition">
          <svg class="w-4 h-4 text-[#E8BCE3]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>
          </svg>
          <span id="themeIcon" class="hidden sm:inline">Light</span>
          <span id="themeLabel" class="hidden sm:inline">Mode</span>
        </button>

        <a href="/bella_vista/frontdesk/logout.php"
           class="px-3 sm:px-4 py-2 rounded-full border border-rose-300/45 bg-rose-500/20 hover:bg-rose-500/35 text-rose-100 hover:text-white text-[10px] sm:text-xs font-bold uppercase tracking-wider transition">
          Logout
        </a>
      </div>
    </div>
  </nav>

  <!-- EXECUTIVE HERO BANNER -->
  <header class="staff-hero-gradient text-white border-b border-[#D99BD2]/25">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 py-9 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">
      <div class="flex items-center gap-5">
        <div class="w-20 h-20 rounded-full border-2 border-[#D99BD2]/80 flex items-center justify-center bg-white/15 overflow-hidden p-1 shadow-xl shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E8BCE3] font-bold mb-1.5">
            <span class="w-2 h-2 rounded-full bg-[#E8BCE3] animate-pulse"></span>
            Room Operations &bull; Live
          </div>
          <h1 class="text-3xl md:text-5xl font-bold leading-tight">
            Room <span class="italic font-medium text-[#E8BCE3]">Readiness</span> &amp; Inspection
          </h1>
          <p class="text-sm text-[#F2DDF0] mt-1.5 max-w-2xl">
            Track room readiness and report inspection issues.
          </p>
        </div>
      </div>

      <div class="flex flex-col sm:items-end gap-3">
        <div class="px-5 py-3 rounded-2xl border border-[#D99BD2]/45 bg-black/20 backdrop-blur-md">
          <span class="block text-xs uppercase tracking-[0.22em] text-[#F2DDF0] font-bold">Active Role Portal</span>
          <span class="text-sm font-bold text-[#E8BCE3]">Front Desk Workspace</span>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
          <a href="#inboxSection"
             class="staff-accent-pill px-4 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow inline-flex items-center gap-2 hover:opacity-95 transition">
            <span id="heroAlertDot" class="hidden w-2 h-2 rounded-full bg-rose-600 animate-ping"></span>
            <span id="heroUnreadSummary">0 Unread Alerts</span>
          </a>
          <span class="px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider bg-white/15 border border-white/25 text-white">
            <?= count($roomsList) ?> Total Rooms
          </span>
        </div>
      </div>
    </div>
  </header>

  <main class="portal-smooth-enter max-w-[1480px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8 flex-1">

    <!-- Executive KPI Summary Strip -->
    <div class="grid sm:grid-cols-3 gap-4">
      <div class="staff-card p-5 rounded-2xl shadow-sm border-l-4" data-highlight="ready">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Vacant &amp; Ready (VR)</p>
        <p class="staff-highlight-text font-serif text-3xl font-bold mt-1" data-highlight="ready"><?= $readyCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Ready for use</p>
      </div>

      <div class="staff-card p-5 rounded-2xl shadow-sm border-l-4" data-highlight="dirty">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Vacant &amp; Dirty (VD)</p>
        <p class="staff-highlight-text font-serif text-3xl font-bold mt-1" data-highlight="dirty"><?= $dirtyCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Needs cleaning</p>
      </div>

      <div class="staff-card p-5 rounded-2xl shadow-sm border-l-4" data-highlight="hold">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Maintenance Hold (OOS/OOO)</p>
        <p class="staff-highlight-text font-serif text-3xl font-bold mt-1" data-highlight="hold"><?= $holdCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Repair hold</p>
      </div>
    </div>

    <?php if ($securityDepositArrivals): ?>
      <section class="staff-card rounded-3xl shadow-lg overflow-hidden">
        <div style="border-color: var(--border-subtle);" class="p-5 border-b">
          <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Front Desk Check-In</span>
          <h2 class="text-xl font-bold mt-0.5">Security Deposit Collection</h2>
          <p style="color: var(--text-secondary);" class="text-xs mt-1">Collect and record the ₱2,000 deposit before Manager approval; it is refunded at checkout minus approved damages or charges.</p>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-sm">
            <thead class="staff-table-head text-white text-xs uppercase tracking-wider">
              <tr>
                <th class="p-4">Arrival</th>
                <th class="p-4">Guest / Booking</th>
                <th class="p-4">Deposit</th>
                <th class="p-4">Collection</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
              <?php foreach ($securityDepositArrivals as $arrival): ?>
                <tr>
                  <td class="p-4">
                    <div class="font-bold"><?= htmlspecialchars($arrival['check_in']) ?></div>
                    <div style="color: var(--text-muted);" class="text-xs"><?= htmlspecialchars($arrival['room_code']) ?></div>
                  </td>
                  <td class="p-4">
                    <div class="font-bold"><?= htmlspecialchars($arrival['guest_name']) ?></div>
                    <div style="color: var(--text-muted);" class="text-xs font-mono"><?= htmlspecialchars($arrival['booking_ref']) ?></div>
                  </td>
                  <td class="p-4 font-bold">₱<?= number_format((float)$arrival['security_deposit_amount'], 2) ?></td>
                  <td class="p-4">
                    <?php if (($arrival['security_deposit_status'] ?? '') === 'collected' && !empty($arrival['security_deposit_collected_at'])): ?>
                      <span class="staff-highlight px-3 py-1 rounded-full border text-xs font-bold" data-highlight="ready">
                        Collected via <?= htmlspecialchars($arrival['security_deposit_method'] ?: 'recorded payment') ?>
                      </span>
                      <div style="color: var(--text-muted);" class="text-[11px] mt-1">
                        <?= htmlspecialchars($arrival['security_deposit_collected_at']) ?>
                        <?php if (!empty($arrival['security_deposit_reference'])): ?>
                          &bull; Ref <?= htmlspecialchars($arrival['security_deposit_reference']) ?>
                        <?php endif; ?>
                      </div>
                    <?php else: ?>
                      <form method="POST" action="/bella_vista/frontdesk/dashboard.php" class="flex flex-wrap items-center gap-2 min-w-[330px]">
                        <input type="hidden" name="action" value="collect_security_deposit">
                        <input type="hidden" name="room_id" value="<?= (int)$arrival['room_id'] ?>">
                        <input type="hidden" name="booking_id" value="<?= (int)$arrival['booking_id'] ?>">
                        <select name="security_deposit_method" required
                                style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                                class="border rounded-lg px-2.5 py-2 text-xs">
                          <option value="Cash">Cash</option>
                          <option value="GCash/Bank">GCash / Bank</option>
                          <option value="Card">Card</option>
                          <option value="Other">Other</option>
                        </select>
                        <input type="text" name="security_deposit_reference" maxlength="80" placeholder="Reference (optional)"
                               style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                               class="border rounded-lg px-2.5 py-2 text-xs w-36">
                        <button type="submit" class="staff-berry-btn font-bold px-3 py-2 rounded-full text-[11px] uppercase tracking-wider">
                          Record Deposit
                        </button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>

    <?php if ($securityDepositRefunds): ?>
      <section class="staff-card rounded-3xl shadow-lg overflow-hidden">
        <div style="border-color: var(--border-subtle);" class="p-5 border-b">
          <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Checkout Settlements</span>
          <h2 class="text-xl font-bold mt-0.5">Security Deposit Refunds</h2>
          <p style="color: var(--text-secondary);" class="text-xs mt-1">Record the refund after deducting any approved damages or charges.</p>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-sm">
            <thead class="staff-table-head text-white text-xs uppercase tracking-wider">
              <tr>
                <th class="p-4">Guest / Booking</th>
                <th class="p-4">Deposit</th>
                <th class="p-4">Deduction</th>
                <th class="p-4">Refund Due</th>
                <th class="p-4">Record Refund</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
              <?php foreach ($securityDepositRefunds as $depositRefund): ?>
                <tr>
                  <td class="p-4">
                    <div class="font-bold"><?= htmlspecialchars($depositRefund['guest_name']) ?></div>
                    <div style="color: var(--text-muted);" class="text-xs font-mono"><?= htmlspecialchars($depositRefund['booking_ref']) ?> &bull; <?= htmlspecialchars($depositRefund['room_code']) ?></div>
                  </td>
                  <td class="p-4 font-semibold">₱<?= number_format((float)$depositRefund['security_deposit_amount'], 2) ?></td>
                  <td class="p-4">₱<?= number_format((float)$depositRefund['security_deposit_deduction'], 2) ?></td>
                  <td class="p-4 font-bold text-emerald-600 dark:text-emerald-400">₱<?= number_format((float)$depositRefund['security_deposit_refund_amount'], 2) ?></td>
                  <td class="p-4">
                    <form method="POST" action="/bella_vista/frontdesk/dashboard.php" class="flex flex-wrap items-center gap-2 min-w-[300px]">
                      <input type="hidden" name="action" value="settle_security_deposit_refund">
                      <input type="hidden" name="room_id" value="<?= (int)$depositRefund['room_id'] ?>">
                      <input type="hidden" name="booking_id" value="<?= (int)$depositRefund['booking_id'] ?>">
                      <select name="security_deposit_refund_method" required
                              style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                              class="border rounded-lg px-2.5 py-2 text-xs">
                        <option value="Cash">Cash</option>
                        <option value="GCash/Bank">GCash / Bank</option>
                        <option value="Card">Card</option>
                        <option value="Other">Other</option>
                      </select>
                      <input type="text" name="security_deposit_refund_reference" maxlength="80" placeholder="Reference (optional)"
                             style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                             class="border rounded-lg px-2.5 py-2 text-xs w-36">
                      <button type="submit" class="staff-berry-btn font-bold px-3 py-2 rounded-full text-[11px] uppercase tracking-wider">
                        Confirm Refund
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>

    <!-- 1. LIVE ROOM STATUS LIFECYCLE & INSPECTION BOARD -->
    <section id="roomStatusSection" class="staff-card rounded-3xl shadow-lg overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap items-center justify-between gap-3">
        <div>
          <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Live Manager Sync</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Room Readiness Board</h2>
          <p style="color: var(--text-secondary);" class="text-xs mt-1">
            Update room status; report damage or smoking with photo proof.
          </p>
        </div>
        <div class="flex flex-wrap gap-2 text-xs font-bold">
          <span class="staff-highlight px-3 py-1 rounded-full border" data-highlight="dirty">VD: Dirty</span>
          <span class="staff-highlight px-3 py-1 rounded-full border" data-highlight="ready">VR/VCI: Ready</span>
          <span class="staff-highlight px-3 py-1 rounded-full border" data-highlight="hold">OOS / OOO</span>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="staff-table-head text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Room</th>
              <th class="p-4">Stage</th>
              <th class="p-4">Room Status</th>
              <th class="p-4">Current Booking</th>
              <th class="p-4">Update Status</th>
              <th class="p-4">Inspection Report</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-[var(--border-subtle)]">
            <?php foreach ($roomsList as $rm): ?>
              <?php
                $hkCode = $rm['housekeeping_status'] ?? 'VR';
                if (!isset($lifecycleMeta[$hkCode])) $hkCode = 'VR';
                $meta = $lifecycleMeta[$hkCode];
                $totalRoomFines = (float)($rm['damage_fee'] ?? 0) + (float)($rm['smoking_fine'] ?? 0);
                $hasActiveBooking = !empty($rm['latest_booking_id']) && !empty($rm['latest_booking_ref']);
              ?>
              <tr class="hover:bg-white/5 transition">
                <td class="p-4">
                  <div style="color: var(--accent-primary);" class="font-mono font-bold text-base"><?= htmlspecialchars($rm['room_code']) ?></div>
                  <div style="color: var(--text-muted);" class="text-xs"><?= htmlspecialchars($rm['room_type']) ?></div>
                </td>

                <td class="p-4 font-bold text-xs uppercase tracking-wider">
                  <?= htmlspecialchars($meta['stage']) ?>
                </td>

                <td class="p-4 max-w-xs">
                  <span class="staff-highlight inline-block px-3 py-1 rounded-full text-xs font-bold border" data-highlight="<?= $meta['highlight'] ?>">
                    <?= htmlspecialchars($meta['code']) ?>
                  </span>
                  <p style="color: var(--text-secondary);" class="text-xs mt-1.5 leading-relaxed">
                    <?= htmlspecialchars($rm['housekeeping_notes'] ?: $meta['meaning']) ?>
                  </p>
                </td>

                <td class="p-4 text-xs">
                  <?php if ($hasActiveBooking): ?>
                    <?php
                      $bSt = strtolower(trim($rm['latest_booking_status'] ?? ''));
                      $isDueCo = ($bSt === 'checked_in' && !empty($rm['latest_check_out']) && date('Y-m-d', strtotime($rm['latest_check_out'])) <= date('Y-m-d'));
                    ?>
                    <div class="font-mono font-bold text-sm"><?= htmlspecialchars($rm['latest_booking_ref']) ?></div>
                    <div class="font-semibold mt-0.5"><?= htmlspecialchars($rm['latest_guest_name']) ?></div>
                    <?php if ($isDueCo): ?>
                      <span class="staff-highlight inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-extrabold uppercase border" data-highlight="dirty">
                        Due for Check-Out (<?= htmlspecialchars($rm['latest_check_out']) ?>)
                      </span>
                    <?php elseif ($bSt === 'checked_in'): ?>
                      <span class="staff-highlight inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase border" data-highlight="info">
                        Checked-In (Out: <?= htmlspecialchars($rm['latest_check_out']) ?>)
                      </span>
                    <?php elseif ($bSt === 'checked_out'): ?>
                      <span class="staff-highlight inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase border" data-highlight="accent">
                        Checked-Out (Ready for VD to VR)
                      </span>
                    <?php else: ?>
                      <span class="inline-block mt-1.5 px-2.5 py-0.5 rounded-full text-xs uppercase opacity-80">
                        Stay: <?= htmlspecialchars(str_replace('_', ' ', $bSt)) ?>
                      </span>
                    <?php endif; ?>
                    <?php if ($bSt === 'confirmed'): ?>
                      <div class="mt-2 rounded-xl border border-[var(--border-subtle)] p-2.5">
                        <div class="font-bold">Security deposit: ₱<?= number_format((float)$rm['security_deposit_amount'], 2) ?></div>
                        <?php if (($rm['security_deposit_status'] ?? 'uncollected') === 'collected' && !empty($rm['security_deposit_collected_at'])): ?>
                          <div class="staff-highlight mt-1 px-2.5 py-1 rounded-full border inline-block text-[11px] font-bold" data-highlight="ready">
                            Collected via <?= htmlspecialchars($rm['security_deposit_method'] ?: 'recorded payment') ?>
                          </div>
                        <?php else: ?>
                          <div class="mt-1 text-[11px] text-amber-600 dark:text-amber-400 font-bold">
                            Awaiting Front Desk collection
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php elseif ($bSt === 'checked_in'): ?>
                      <div class="mt-2 text-xs font-bold text-emerald-600 dark:text-emerald-400">
                        Deposit recorded: ₱<?= number_format((float)$rm['security_deposit_amount'], 2) ?>
                      </div>
                    <?php endif; ?>
                    <?php
                      $inspStat = strtolower(trim($rm['inspection_status'] ?? ''));
                      $isFineApproved = ((int)($rm['fine_approved'] ?? 0)) === 1 || $inspStat === 'approved';
                    ?>
                    <?php if ($inspStat === 'rejected'): ?>
                      <div class="staff-highlight mt-1.5 px-3 py-1.5 rounded-xl border font-bold text-xs space-y-0.5" data-highlight="hold">
                        <div>
                          Proof Rejected by Manager (₱0.00 Fine)
                          <?php if (!empty($rm['damage_proof_path'])): ?>
                            &bull; <a href="/bella_vista/<?= htmlspecialchars($rm['damage_proof_path']) ?>" target="_blank" class="underline">View Proof</a>
                          <?php endif; ?>
                        </div>
                        <?php if (!empty($rm['inspection_notes'])): ?>
                          <p class="text-[11px] font-normal opacity-90"><?= htmlspecialchars($rm['inspection_notes']) ?></p>
                        <?php endif; ?>
                      </div>
                    <?php elseif ($isFineApproved): ?>
                      <div class="staff-highlight mt-1.5 px-3 py-1 rounded-xl border font-bold text-xs" data-highlight="ready">
                        Proof Approved by Manager: ₱<?= number_format($totalRoomFines, 2) ?>
                        <?php if (!empty($rm['damage_proof_path'])): ?>
                          &bull; <a href="/bella_vista/<?= htmlspecialchars($rm['damage_proof_path']) ?>" target="_blank" class="underline">View Proof</a>
                        <?php endif; ?>
                      </div>
                    <?php elseif ($totalRoomFines > 0 && $inspStat === 'damage_reported'): ?>
                      <div class="staff-highlight mt-1.5 px-3 py-1 rounded-xl border font-bold text-xs" data-highlight="dirty">
                        Pending Manager Approval: ₱<?= number_format($totalRoomFines, 2) ?>
                        <?php if (!empty($rm['damage_proof_path'])): ?>
                          &bull; <a href="/bella_vista/<?= htmlspecialchars($rm['damage_proof_path']) ?>" target="_blank" class="underline">View Proof</a>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span style="color: var(--text-muted);" class="italic">No active booking</span>
                  <?php endif; ?>
                </td>

                <td class="p-4">
                  <form method="POST" action="/bella_vista/frontdesk/dashboard.php" class="flex flex-col gap-2 min-w-[240px]">
                    <input type="hidden" name="action" value="update_room_lifecycle">
                    <input type="hidden" name="room_id" value="<?= (int)$rm['room_id'] ?>">
                    <select name="housekeeping_status"
                            style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                            class="border rounded-xl px-3 py-2 text-xs font-semibold">
                      <option value="VD" <?= $hkCode === 'VD' ? 'selected' : '' ?>>Before Cleaning: Vacant &amp; Dirty (VD) / On-Change</option>
                      <option value="VR" <?= $hkCode === 'VR' ? 'selected' : '' ?>>After Inspection: Vacant &amp; Ready (VR / VCI)</option>
                      <option value="OOS" <?= $hkCode === 'OOS' ? 'selected' : '' ?>>Issue Found: Out of Service (OOS)</option>
                      <option value="OOO" <?= $hkCode === 'OOO' ? 'selected' : '' ?>>Major Repair: Out of Order (OOO)</option>
                    </select>
                    <input type="text" name="housekeeping_notes" placeholder="Optional supervisor/attendant note..."
                           style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                           class="border rounded-xl px-3 py-2 text-xs">
                    <button type="submit"
                            class="staff-berry-btn font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider hover:opacity-95 transition shadow-sm">
                      Save Room Status
                    </button>
                  </form>
                </td>

                <td class="p-4">
                  <?php if ($hasActiveBooking): ?>
                    <button type="button"
                            data-room-id="<?= (int)$rm['room_id'] ?>"
                            data-room-code="<?= htmlspecialchars($rm['room_code']) ?>"
                            data-booking-id="<?= (int)$rm['latest_booking_id'] ?>"
                            data-booking-ref="<?= htmlspecialchars($rm['latest_booking_ref']) ?>"
                            data-guest-name="<?= htmlspecialchars($rm['latest_guest_name']) ?>"
                            onclick="openPolicyViolationModal(this.dataset.roomId, this.dataset.roomCode, this.dataset.bookingId, this.dataset.bookingRef, this.dataset.guestName)"
                            class="bg-rose-600 hover:bg-rose-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow-sm transition inline-flex items-center gap-1.5">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                      </svg>
                      <span>Report Violation</span>
                    </button>
                  <?php else: ?>
                    <button type="button" disabled
                            title="No active guest booking to bill for this room."
                            class="bg-stone-500/20 text-stone-400 border border-stone-500/30 px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider cursor-not-allowed inline-flex items-center gap-1.5">
                      <span>No Active Guest</span>
                    </button>
                  <?php endif; ?>
                  <p style="color: var(--text-muted);" class="text-xs mt-1.5 max-w-[210px]">
                    Policy #3 (Damage) &amp; Policy #4 (No Smoking ₱2,000 fine) + Camera Proof
                  </p>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 2. ROOM STATUS LIFECYCLE REFERENCE TABLE -->
    <section id="lifecycleGuideSection" class="staff-card rounded-3xl shadow-lg overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="p-6 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Quick Reference</span>
        <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Room Status Guide</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider border-b border-[var(--border-subtle)]">
            <tr>
              <th class="p-4">Stage</th>
              <th class="p-4">Status Code</th>
              <th class="p-4">What It Means</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-[var(--border-subtle)] text-sm">
            <tr>
              <td class="p-4 font-bold">Before Cleaning</td>
              <td class="staff-highlight-text p-4 font-bold" data-highlight="dirty">Vacant and Dirty (VD) / On-Change</td>
              <td class="p-4">Awaiting cleaning and inspection after checkout.</td>
            </tr>
            <tr>
              <td class="p-4 font-bold">After Inspection</td>
              <td class="staff-highlight-text p-4 font-bold" data-highlight="ready">Vacant and Ready (VR) / VCI</td>
              <td class="p-4">Clean, inspected, and ready for the next arrival.</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 border-t text-xs">
        <strong>Issue found?</strong> Return to <strong>VD</strong> or place on <strong>OOS/OOO</strong> hold until resolved.
      </div>
    </section>

    <!-- 3. Real-Time Manager Messages & Forwarded Guest Requests Inbox -->
    <section id="inboxSection" class="staff-card rounded-3xl shadow-lg overflow-hidden">
      <div class="staff-table-head text-white px-7 py-5 flex flex-wrap items-center justify-between gap-3">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E8BCE3] font-bold">Live Inbox</span>
          <h2 class="text-2xl font-bold text-white mt-0.5">Manager &amp; Guest Messages</h2>
          <p class="text-xs text-[#F2DDF0] mt-0.5">
            Acknowledge to notify management and update the guest.
          </p>
        </div>
        <span id="fdUnreadBadge" class="staff-accent-pill text-xs font-extrabold uppercase tracking-wider px-4 py-1.5 rounded-full shadow">
          0 Unread
        </span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider border-b border-[var(--border-subtle)]">
            <tr>
              <th class="p-4">Sent Time</th>
              <th class="p-4">Booking Ref</th>
              <th class="p-4">Manager Instruction / Guest Request</th>
              <th class="p-4">Status &amp; Acknowledged Time</th>
              <th class="p-4 text-right">Action</th>
            </tr>
          </thead>
          <tbody id="fdManagerInboxBody" class="divide-y divide-[var(--border-subtle)]">
            <tr>
              <td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">Loading manager messages...</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

  </main>

  <footer class="bg-[#170B16] text-white/80 border-t border-[#D99BD2]/15 mt-12">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
      <div class="flex items-center gap-3.5">
        <div class="w-14 h-14 rounded-full border-2 border-[#D99BD2]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-md shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <span class="font-serif text-lg sm:text-xl font-bold tracking-[0.16em] text-white">BELLA VISTA &bull; STAFF PORTAL</span>
      </div>
      <p class="text-[#B48EB0]">&copy; <?= date('Y') ?> Bella Vista Hotel &amp; Events Place &bull; Room Operations</p>
    </div>
  </footer>

  <?php if ($success || $error): ?>
    <div id="fdCenterNotifModal" class="fixed inset-0 z-[120] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
      <div class="relative w-full max-w-md rounded-3xl shadow-2xl border <?= $success ? 'border-[#D99BD2]/50 bg-[#241022] text-white' : 'border-rose-400/50 bg-rose-950 text-white' ?> p-7 text-center space-y-4">
        <div class="w-12 h-12 mx-auto rounded-full flex items-center justify-center text-lg font-bold <?= $success ? 'bg-[#8E4585]/35 border border-[#D99BD2] text-[#E8BCE3]' : 'bg-rose-500/20 border border-rose-400 text-rose-300' ?>">
          <?= $success ? 'OK' : '!' ?>
        </div>
        <span class="block text-xs uppercase tracking-[0.24em] font-bold <?= $success ? 'text-[#E8BCE3]' : 'text-rose-300' ?>">
          <?= $success ? 'Room Lifecycle Updated' : 'Staff Inspection Alert' ?>
        </span>
        <p class="text-sm font-semibold leading-relaxed">
          <?= htmlspecialchars($success ?: $error) ?>
        </p>
        <button type="button" onclick="closeFdCenterNotif()"
                class="staff-accent-pill font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
          Acknowledge
        </button>
      </div>
    </div>
  <?php endif; ?>

  <!-- DURING INSPECTION: POLICY #3 & POLICY #4 REPORT + CAMERA PROOF MODAL -->
  <div id="policyViolationModal" class="hidden fixed inset-0 z-[115] bg-black/80 backdrop-blur-sm items-start sm:items-center justify-center p-2 sm:p-4 overflow-y-auto">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl max-w-2xl w-full max-h-[calc(100vh-1rem)] sm:max-h-[calc(100vh-2rem)] overflow-y-auto shadow-2xl border my-2 sm:my-4">
      <div class="bg-gradient-to-r from-rose-950 to-rose-800 text-white px-4 sm:px-6 py-4 flex justify-between items-start gap-3 sticky top-0 z-10">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-rose-300 font-bold">During Inspection &bull; Policy Enforcement</span>
          <h3 class="staff-modal-heading font-serif text-2xl font-bold">Report Policy Violation &amp; Capture Proof</h3>
          <p id="pvModalSubtitle" class="text-xs text-rose-200 font-mono mt-0.5"></p>
        </div>
        <button type="button" onclick="closePolicyViolationModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20 shrink-0">Close</button>
      </div>

      <form id="pvInspectionForm" method="POST" action="/bella_vista/frontdesk/dashboard.php" enctype="multipart/form-data" class="p-4 sm:p-6 space-y-4 text-sm">
        <input type="hidden" name="action" value="report_inspection_violation">
        <input type="hidden" name="room_id" id="pvRoomId">
        <input type="hidden" name="booking_id" id="pvBookingId">

        <div class="staff-highlight-panel p-4 rounded-2xl border space-y-2.5" data-highlight="hold">
          <label class="flex items-start gap-3 cursor-pointer">
            <input type="checkbox" name="policy_damage" id="chkPolicyDamage" onchange="recalcPolicyFine()" class="mt-1 w-4 h-4 accent-rose-600">
            <div>
              <span class="staff-highlight-text font-bold block" data-highlight="hold">3. Damage Policy</span>
              <span style="color: var(--text-secondary);" class="text-xs leading-relaxed">
                Guests shall be held liable and billed for any damage or loss caused to hotel property, furniture, or fixtures during their stay.
              </span>
            </div>
          </label>
          <div id="damageFeeBox" class="hidden pl-7">
            <label class="block text-xs font-bold uppercase tracking-wider mb-1">Damage Repair / Loss Fine Amount (₱) *</label>
            <input type="number" step="0.01" min="1" name="damage_fee" id="inputDamageFee" oninput="recalcPolicyFine()" placeholder="e.g. 1500.00"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-3.5 py-2.5 font-mono font-bold">
          </div>
        </div>

        <div class="staff-highlight-panel p-4 rounded-2xl border space-y-1.5" data-highlight="dirty">
          <label class="flex items-start gap-3 cursor-pointer">
            <input type="checkbox" name="policy_smoking" id="chkPolicySmoking" onchange="recalcPolicyFine()" class="mt-1 w-4 h-4 accent-amber-600">
            <div>
              <span class="staff-highlight-text font-bold block" data-highlight="dirty">4. No Smoking Policy (Automatic ₱2,000.00 Fine)</span>
              <span style="color: var(--text-secondary);" class="text-xs leading-relaxed">
                Smoking is strictly prohibited inside all guest rooms. A fine of <strong>₱2,000</strong> will be charged for violations.
              </span>
            </div>
          </label>
        </div>

        <div style="background-color: var(--bg-secondary);" class="px-4 py-3 rounded-2xl flex items-center justify-between">
          <span class="text-xs font-bold uppercase tracking-wider">Total Fine to Bill Guest:</span>
          <span id="pvTotalFineLabel" class="staff-highlight-text font-serif text-2xl font-bold" data-highlight="hold">₱0.00</span>
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1">Inspection Findings / Evidence Details *</label>
          <textarea name="inspection_notes" rows="3" required placeholder="Describe damaged furniture/fixtures or smoking evidence..."
                    style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-4 py-2.5"></textarea>
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1">Set Room Status After Violation *</label>
          <select name="post_violation_hk" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5 text-xs font-semibold">
            <option value="VD">Vacant and Dirty (VD) — Revert for deep re-cleaning &amp; deodorizing (Default for No Smoking / Minor Fines)</option>
            <option value="OOS">Out of Service (OOS) — Temporary maintenance / missing item hold</option>
            <option value="OOO">Out of Order (OOO) — Major Property Damage (Requires Manager &amp; Owner Approval)</option>
          </select>
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-2">Capture Photo Proof * (Visible to Manager &amp; Guest)</label>
          <div class="inspection-camera-frame relative w-full overflow-hidden rounded-2xl border border-[var(--border-subtle)]">
            <video id="pvCameraVideo" class="hidden" autoplay playsinline muted></video>
            <img id="pvCameraPreview" class="hidden" alt="Captured inspection proof preview">
            <div id="pvCameraPlaceholder" class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-5 text-center text-white/75">
              <span class="text-3xl" aria-hidden="true">📷</span>
              <span class="text-xs">Start the camera to capture inspection proof.</span>
            </div>
          </div>
          <canvas id="pvCameraCanvas" class="hidden"></canvas>
          <p id="pvCameraStatus" class="mt-2 text-xs" role="status" aria-live="polite">
            Camera access requires permission and a secure connection (HTTPS or localhost).
          </p>
          <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" id="pvStartCameraBtn" onclick="startViolationCamera()"
                    class="staff-berry-btn px-4 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider">
              Start Camera
            </button>
            <button type="button" id="pvCaptureBtn" onclick="captureViolationPhoto()" disabled
                    class="bg-rose-600 hover:bg-rose-700 disabled:opacity-50 disabled:cursor-not-allowed text-white px-4 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider">
              Capture Photo
            </button>
          </div>
        </div>

        <div class="flex flex-wrap justify-end gap-2 pt-2">
          <button type="button" onclick="closePolicyViolationModal()" style="border-color: var(--border-subtle);" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
          <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white px-5 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow">
            Submit Violation, Fine &amp; Photo
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Global Center Floating Notification Container -->
  <div id="bvLiveCenterModal" class="hidden fixed inset-0 z-[110] items-center justify-center bg-black/75 backdrop-blur-sm p-4">
    <div class="relative w-full max-w-md bg-[#241022] text-white border border-[#D99BD2]/50 rounded-3xl shadow-2xl p-7 text-center space-y-4">
      <div class="w-16 h-16 mx-auto rounded-full border-2 border-[#D99BD2]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg">
        <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
      </div>
      <span class="block text-xs uppercase tracking-[0.22em] text-[#E8BCE3] font-bold">Staff Alert</span>
      <h3 id="bvLiveModalTitle" class="font-serif text-2xl font-bold"></h3>
      <p id="bvLiveModalBody" class="text-sm text-white/85 leading-relaxed whitespace-pre-line"></p>
      <div id="bvLiveModalActions" class="pt-2 flex justify-center gap-2.5"></div>
    </div>
  </div>

  <!-- STAFF REQUEST STATUS & NOTE MODAL -->
  <div id="fdRequestNoteModal" class="hidden fixed inset-0 z-[125] items-center justify-center bg-black/75 backdrop-blur-sm p-4">
    <div class="relative w-full max-w-md bg-[#241022] text-white border border-[#D99BD2]/50 rounded-3xl shadow-2xl p-7 space-y-4">
      <div class="flex items-center justify-between border-b border-white/10 pb-3">
        <div>
          <span id="fdReqModalTag" class="block text-[11px] uppercase tracking-[0.22em] text-[#E8BCE3] font-bold">Staff Request Update</span>
          <h3 id="fdReqModalTitle" class="font-serif text-2xl font-bold mt-0.5">Send Status Update</h3>
        </div>
        <button type="button" onclick="closeFdRequestNoteModal()" class="px-3 py-1 rounded-full bg-white/10 hover:bg-white/20 text-xs font-bold">Close</button>
      </div>

      <input type="hidden" id="fdReqModalNotifId">
      <input type="hidden" id="fdReqModalDecision">

      <div>
        <label id="fdReqModalLabel" class="block text-xs font-bold uppercase tracking-wider text-[#E8BCE3] mb-1.5">
          Message / Note to Manager &amp; Guest
        </label>
        <textarea id="fdReqModalInput" rows="3"
                  placeholder="Enter details or available alternatives for the guest..."
                  class="w-full bg-black/30 border border-[#D99BD2]/40 rounded-2xl px-4 py-3 text-sm text-white placeholder-white/40 focus:outline-none focus:border-[#E8BCE3]"></textarea>
      </div>

      <div class="flex justify-end gap-2.5 pt-2">
        <button type="button" onclick="closeFdRequestNoteModal()"
                class="px-5 py-2.5 rounded-full border border-white/25 hover:bg-white/10 text-xs font-semibold">
          Cancel
        </button>
        <button type="button" id="fdReqModalSubmitBtn" onclick="submitFdRequestNoteModal()"
                class="staff-accent-pill font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
          Confirm &amp; Notify
        </button>
      </div>
    </div>
  </div>

<script>
function applyBvTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  localStorage.setItem('bv_staff_theme', theme);
  const icon = document.getElementById('themeIcon');
  const label = document.getElementById('themeLabel');
  if (icon && label) {
    icon.textContent = theme === 'dark' ? 'Light' : 'Dark';
    label.textContent = 'Mode';
  }
}
function toggleBvTheme() {
  applyBvTheme((document.documentElement.getAttribute('data-theme') || 'dark') === 'dark' ? 'light' : 'dark');
}
applyBvTheme(localStorage.getItem('bv_staff_theme') || 'dark');

function closeFdCenterNotif() {
  const modal = document.getElementById('fdCenterNotifModal');
  if (modal) modal.remove();
  document.body.style.overflow = '';
}

document.addEventListener('DOMContentLoaded', () => {
  const savedScroll = sessionStorage.getItem('bv_fd_scroll_y');
  if (savedScroll !== null) {
    window.scrollTo({ top: parseInt(savedScroll, 10), behavior: 'instant' });
    sessionStorage.removeItem('bv_fd_scroll_y');
  }

  document.querySelectorAll('form[action="/bella_vista/frontdesk/dashboard.php"]').forEach(form => {
    form.addEventListener('submit', async function (event) {
      if (this.id === 'pvInspectionForm') {
        event.preventDefault();
        if (!violationCapturedPhoto) {
          setViolationCameraStatus('Capture a photo with the camera before submitting this report.', true);
          document.getElementById('pvStartCameraBtn').focus();
          return;
        }

        const submitButton = this.querySelector('button[type="submit"]');
        const originalButtonText = submitButton ? submitButton.textContent : '';
        if (submitButton) {
          submitButton.disabled = true;
          submitButton.textContent = 'Sending Photo & Report...';
        }
        sessionStorage.setItem('bv_fd_scroll_y', String(window.scrollY));

        const formData = new FormData(this);
        formData.append('violation_proof', violationCapturedPhoto, `inspection-proof-${Date.now()}.jpg`);
        try {
          const response = await fetch(this.action, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
          });
          if (!response.ok) throw new Error('Inspection report submission failed.');
          window.location.assign(response.url || this.action);
        } catch (error) {
          sessionStorage.removeItem('bv_fd_scroll_y');
          if (submitButton) {
            submitButton.disabled = false;
            submitButton.textContent = originalButtonText;
          }
          setViolationCameraStatus('Could not send the captured photo and report. Check your connection and try again.', true);
        }
        return;
      }

      sessionStorage.setItem('bv_fd_scroll_y', String(window.scrollY));
      const btn = this.querySelector('button[type="submit"]');
      if (btn && !btn.disabled) {
        btn.disabled = true;
        btn.classList.add('opacity-60', 'cursor-not-allowed');
        btn.textContent = 'Saving...';
      }
    });
  });

  if (document.getElementById('fdCenterNotifModal')) {
    document.body.style.overflow = 'hidden';
  }
});

function openPolicyViolationModal(roomId, roomCode, bookingId, bookingRef, guestName) {
  resetViolationCamera();
  document.getElementById('pvRoomId').value = roomId;
  document.getElementById('pvBookingId').value = bookingId;
  document.getElementById('pvModalSubtitle').textContent = `${roomCode} • ${bookingRef} (${guestName})`;
  document.getElementById('chkPolicyDamage').checked = false;
  document.getElementById('chkPolicySmoking').checked = false;
  document.getElementById('inputDamageFee').value = '';
  recalcPolicyFine();
  const m = document.getElementById('policyViolationModal');
  m.classList.remove('hidden');
  m.classList.add('flex');
}

function closePolicyViolationModal() {
  resetViolationCamera();
  const m = document.getElementById('policyViolationModal');
  m.classList.add('hidden');
  m.classList.remove('flex');
}

let violationCameraStream = null;
let violationCameraRequestId = 0;
let violationPreviewUrl = null;
let violationCapturedPhoto = null;

function setViolationCameraStatus(message, isError = false) {
  const status = document.getElementById('pvCameraStatus');
  status.textContent = message;
  status.style.color = isError ? '#e11d48' : 'var(--text-secondary)';
}

function stopViolationCamera() {
  violationCameraRequestId++;
  if (violationCameraStream) {
    violationCameraStream.getTracks().forEach(track => track.stop());
    violationCameraStream = null;
  }

  const video = document.getElementById('pvCameraVideo');
  if (video) video.srcObject = null;
  const captureButton = document.getElementById('pvCaptureBtn');
  if (captureButton) captureButton.disabled = true;
}

function resetViolationCamera() {
  stopViolationCamera();
  violationCapturedPhoto = null;

  const video = document.getElementById('pvCameraVideo');
  const preview = document.getElementById('pvCameraPreview');
  const placeholder = document.getElementById('pvCameraPlaceholder');
  const startButton = document.getElementById('pvStartCameraBtn');
  if (video) video.classList.add('hidden');
  if (preview) {
    preview.classList.add('hidden');
    preview.removeAttribute('src');
  }
  if (violationPreviewUrl) {
    URL.revokeObjectURL(violationPreviewUrl);
    violationPreviewUrl = null;
  }
  if (placeholder) placeholder.classList.remove('hidden');
  if (startButton) {
    startButton.disabled = false;
    startButton.textContent = 'Start Camera';
  }
  setViolationCameraStatus('Camera access requires permission and a secure connection (HTTPS or localhost).');
}

async function startViolationCamera() {
  const video = document.getElementById('pvCameraVideo');
  const preview = document.getElementById('pvCameraPreview');
  const placeholder = document.getElementById('pvCameraPlaceholder');
  const startButton = document.getElementById('pvStartCameraBtn');

  violationCapturedPhoto = null;
  preview.classList.add('hidden');
  preview.removeAttribute('src');
  if (violationPreviewUrl) {
    URL.revokeObjectURL(violationPreviewUrl);
    violationPreviewUrl = null;
  }
  placeholder.classList.remove('hidden');

  stopViolationCamera();
  if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
    setViolationCameraStatus('This browser cannot access the camera. Open the dashboard using HTTPS or localhost on a camera-enabled browser.', true);
    return;
  }

  const requestId = ++violationCameraRequestId;
  startButton.disabled = true;
  startButton.textContent = 'Starting Camera...';
  setViolationCameraStatus('Waiting for camera permission...');

  try {
    const stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 960 } },
      audio: false
    });
    if (requestId !== violationCameraRequestId) {
      stream.getTracks().forEach(track => track.stop());
      return;
    }
    violationCameraStream = stream;
    video.srcObject = violationCameraStream;
    await video.play();
    video.classList.remove('hidden');
    placeholder.classList.add('hidden');
    document.getElementById('pvCaptureBtn').disabled = false;
    startButton.disabled = false;
    startButton.textContent = 'Restart Camera';
    setViolationCameraStatus('Camera is ready. Frame the room issue and capture a clear photo.');
  } catch (error) {
    if (requestId !== violationCameraRequestId) return;
    stopViolationCamera();
    startButton.disabled = false;
    startButton.textContent = 'Start Camera';
    const message = error && error.name === 'NotAllowedError'
      ? 'Camera permission was denied. Allow camera access in your browser settings, then try again.'
      : (error && error.name === 'NotFoundError'
        ? 'No camera was found on this device.'
        : (error && error.name === 'NotReadableError'
          ? 'The camera is being used by another app. Close it and try again.'
          : 'Unable to start the camera. Check browser permission and device availability, then try again.'));
    setViolationCameraStatus(message, true);
  }
}

function captureViolationPhoto() {
  const video = document.getElementById('pvCameraVideo');
  const canvas = document.getElementById('pvCameraCanvas');
  const captureButton = document.getElementById('pvCaptureBtn');

  if (!video.videoWidth || !video.videoHeight) {
    setViolationCameraStatus('The camera is not ready yet. Wait for the preview, then capture again.', true);
    return;
  }
  if (typeof canvas.toBlob !== 'function') {
    setViolationCameraStatus('This browser does not support camera photo capture. Please use a current version of Chrome, Edge, or Safari.', true);
    return;
  }

  captureButton.disabled = true;
  setViolationCameraStatus('Preparing captured photo...');
  const scale = Math.min(1, 1600 / video.videoWidth, 1200 / video.videoHeight);
  canvas.width = Math.round(video.videoWidth * scale);
  canvas.height = Math.round(video.videoHeight * scale);
  const context = canvas.getContext('2d');
  if (!context) {
    captureButton.disabled = false;
    setViolationCameraStatus('Could not prepare the photo. Please capture again.', true);
    return;
  }
  context.drawImage(video, 0, 0, canvas.width, canvas.height);
  canvas.toBlob(blob => {
    if (!blob) {
      captureButton.disabled = false;
      setViolationCameraStatus('Could not prepare the photo. Please capture again.', true);
      return;
    }

    try {
      violationCapturedPhoto = blob;
      violationPreviewUrl = URL.createObjectURL(blob);
      document.getElementById('pvCameraPreview').src = violationPreviewUrl;
      document.getElementById('pvCameraPreview').classList.remove('hidden');
      document.getElementById('pvCameraPlaceholder').classList.add('hidden');
      video.classList.add('hidden');
      stopViolationCamera();
      document.getElementById('pvStartCameraBtn').textContent = 'Retake Photo';
      setViolationCameraStatus('Photo captured. Retake it if needed, or submit the inspection report.');
    } catch (error) {
      captureButton.disabled = false;
      setViolationCameraStatus('Could not attach the captured photo. Please try again or use a supported browser.', true);
    }
  }, 'image/jpeg', 0.88);
}

function recalcPolicyFine() {
  const hasDmg = document.getElementById('chkPolicyDamage').checked;
  const hasSmk = document.getElementById('chkPolicySmoking').checked;
  const dmgBox = document.getElementById('damageFeeBox');
  dmgBox.classList.toggle('hidden', !hasDmg);

  const dmgAmt = hasDmg ? (parseFloat(document.getElementById('inputDamageFee').value) || 0) : 0;
  const smkAmt = hasSmk ? 2000 : 0;
  const total = dmgAmt + smkAmt;
  document.getElementById('pvTotalFineLabel').textContent = '₱' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function showCenterPopup(title, body, ctaHref = '', ctaLabel = 'View Inbox', notifId = 0) {
  const modal = document.getElementById('bvLiveCenterModal');
  if (!modal) return;
  document.getElementById('bvLiveModalTitle').textContent = title;
  document.getElementById('bvLiveModalBody').textContent  = body;
  const actions = document.getElementById('bvLiveModalActions');

  if (Number(notifId) > 0) {
    actions.innerHTML = `
      <button type="button" onclick="acknowledgeManagerNotif(${Number(notifId)}, this); closeCenterPopup();"
              class="staff-accent-pill font-bold px-5 py-2.5 rounded-full text-xs uppercase tracking-wider shadow">
         Acknowledge Alert
      </button>
      <a href="${ctaHref || '#inboxSection'}" onclick="closeCenterPopup()"
         class="border border-white/25 hover:bg-white/10 px-5 py-2.5 rounded-full text-xs font-semibold">
        View Inbox
      </a>`;
  } else {
    actions.innerHTML = ctaHref
      ? `<a href="${ctaHref}" onclick="closeCenterPopup()" class="staff-accent-pill font-bold px-5 py-2.5 rounded-full text-xs uppercase tracking-wider">${ctaLabel}</a>
         <button type="button" onclick="closeCenterPopup()" class="border border-white/25 px-5 py-2.5 rounded-full text-xs font-semibold">Close</button>`
      : `<button type="button" onclick="closeCenterPopup()" class="staff-accent-pill font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider">Acknowledge</button>`;
  }

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeCenterPopup() {
  const modal = document.getElementById('bvLiveCenterModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
  if (window.bvPendingBoardReload) {
    window.bvPendingBoardReload = false;
    sessionStorage.setItem('bv_fd_scroll_y', String(window.scrollY));
    window.location.reload();
  }
}

let lastRoomBoardSignature = null;
async function syncFrontDeskInbox() {
  try {
    const res = await fetch('/bella_vista/public/realtime_api.php?action=frontdesk_state&t=' + Date.now(), { cache: 'no-store' });
    const data = await res.json();
    if (!data.success) return;

    const unreadItems = data.notifications.filter(n => Number(n.is_read) === 0);
    const unreadCount = unreadItems.length;

    const badge = document.getElementById('fdUnreadBadge');
    if (badge) badge.textContent = `${unreadCount} Unread`;

    const heroSummary = document.getElementById('heroUnreadSummary');
    const heroDot     = document.getElementById('heroAlertDot');
    const navPill     = document.getElementById('navUnreadPill');

    if (heroSummary) heroSummary.textContent = `${unreadCount} Unread Alerts`;
    if (heroDot) heroDot.classList.toggle('hidden', unreadCount === 0);
    if (navPill) {
      navPill.textContent = unreadCount;
      navPill.classList.toggle('hidden', unreadCount === 0);
    }

    if (unreadItems.length > 0) {
      const latest = unreadItems[0];
      const latestId = Number(latest.notif_id);
      const seenFdIds = JSON.parse(sessionStorage.getItem('bv_seen_fd_notif_ids') || '[]').map(Number);

      if (!seenFdIds.includes(latestId)) {
        seenFdIds.push(latestId);
        sessionStorage.setItem('bv_seen_fd_notif_ids', JSON.stringify(seenFdIds.slice(-50)));
        const headerRef = latest.booking_ref ? `[${latest.booking_ref}] ` : '';
        showCenterPopup(headerRef + latest.title, latest.body, '#inboxSection', 'View Inbox', latestId);
      }
    }

    const tbody = document.getElementById('fdManagerInboxBody');
    if (!tbody) return;
    if (data.notifications.length === 0) {
      tbody.innerHTML = `<tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">No manager instructions or forwarded guest requests yet.</td></tr>`;
    } else {
      tbody.innerHTML = data.notifications.map(n => {
        const isAck = Number(n.is_read) === 1;
        const isGuestReq = /guest request|guest reply/i.test(`${n.title} ${n.body}`);
        const actionTaken = n.action_taken || '';

        let actionHtml = '';
        if (isGuestReq) {
          if (actionTaken === 'delivered') {
            actionHtml = `
              <div class="flex flex-wrap justify-end gap-1.5">
                <span class="bg-sky-600/30 text-sky-300 border border-sky-400/40 font-bold px-4 py-1.5 rounded-full text-[11px] uppercase tracking-wider">
                   Delivered
                </span>
              </div>`;
          } else if (actionTaken === 'on_the_way') {
            actionHtml = `
              <div class="flex flex-wrap justify-end gap-1.5">
                <button type="button" onclick="openFdRequestNoteModal(${n.notif_id}, 'delivered')"
                        class="bg-sky-600 hover:bg-sky-700 text-white font-bold px-4 py-1.5 rounded-full text-[11px] uppercase tracking-wider shadow-sm transition">
                   Mark as Delivered
                </button>
              </div>`;
          } else if (actionTaken === 'not_available') {
            actionHtml = `
              <div class="flex flex-wrap justify-end gap-1.5">
                <button type="button" disabled
                        class="bg-white/5 text-white/30 border border-white/10 font-bold px-3.5 py-1.5 rounded-full text-[11px] uppercase tracking-wider cursor-not-allowed">
                  On the Way
                </button>
                <button type="button" disabled
                        class="bg-rose-600/30 text-rose-300 border border-rose-400/40 font-bold px-3.5 py-1.5 rounded-full text-[11px] uppercase tracking-wider cursor-not-allowed">
                  Not Available (Sent)
                </button>
              </div>`;
          } else {
            actionHtml = `
              <div class="flex flex-wrap justify-end gap-1.5">
                <button type="button" onclick="openFdRequestNoteModal(${n.notif_id}, 'on_the_way')"
                        class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-3.5 py-1.5 rounded-full text-[11px] uppercase tracking-wider shadow-sm transition">
                  On the Way
                </button>
                <button type="button" onclick="openFdRequestNoteModal(${n.notif_id}, 'not_available')"
                        class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3.5 py-1.5 rounded-full text-[11px] uppercase tracking-wider shadow-sm transition">
                  Not Available
                </button>
              </div>`;
          }
        } else {
          actionHtml = isAck
            ? '<span style="color: var(--text-muted);" class="text-xs font-semibold">Done</span>'
            : `<button type="button" onclick="acknowledgeManagerNotif(${n.notif_id}, this)"
                       class="staff-accent-pill font-bold px-4 py-1.5 rounded-full text-xs uppercase tracking-wider shadow-sm">
                 Acknowledge
               </button>`;
        }

        return `
          <tr class="${isAck ? 'hover:bg-white/5' : 'staff-highlight-row'} transition" data-highlight="accent">
            <td style="color: var(--text-muted);" class="p-4 text-xs whitespace-nowrap">${escapeFdHtml(n.created_at)}</td>
            <td style="color: var(--accent-primary);" class="p-4 font-mono text-xs font-bold">${escapeFdHtml(n.booking_ref || '—')}</td>
            <td class="p-4">
              <p class="font-bold">${escapeFdHtml(n.title)}</p>
              <p style="color: var(--text-secondary);" class="text-xs whitespace-pre-line mt-0.5">${escapeFdHtml(n.body)}</p>
            </td>
            <td class="p-4">
              ${isAck
                ? '<span class="staff-highlight px-3 py-1 rounded-full text-xs font-bold uppercase border" data-highlight="ready">Acknowledged</span>'
                : '<span class="staff-highlight px-3 py-1 rounded-full text-xs font-bold uppercase border" data-highlight="dirty">New Alert</span>'}
            </td>
            <td class="p-4 text-right">${actionHtml}</td>
          </tr>
        `;
      }).join('');
    }

    // I-reload lang ang page kapag ang mismong room_signature (status/fines/check-ins) ang nagbago
    const liveSig = data.room_signature || '';
    if (lastRoomBoardSignature !== null && lastRoomBoardSignature !== liveSig) {
      const pvModal = document.getElementById('policyViolationModal');
      const centerModal = document.getElementById('bvLiveCenterModal');
      const reqNoteModal = document.getElementById('fdRequestNoteModal');
      const hasOpenPv = pvModal && !pvModal.classList.contains('hidden');
      const hasOpenCenter = centerModal && !centerModal.classList.contains('hidden');
      const hasOpenReqNote = reqNoteModal && !reqNoteModal.classList.contains('hidden');
      const isTyping = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName);

      if (!hasOpenPv && !hasOpenReqNote && !isTyping) {
        if (hasOpenCenter) {
          window.bvPendingBoardReload = true;
        } else {
          sessionStorage.setItem('bv_fd_scroll_y', String(window.scrollY));
          setTimeout(() => window.location.reload(), 400);
        }
      }
    }
    lastRoomBoardSignature = liveSig;
  } catch (err) {}
}

async function acknowledgeManagerNotif(notifId, btn) {
  if (btn) { btn.disabled = true; btn.textContent = 'Acknowledging...'; }
  const res = await fetch('/bella_vista/public/realtime_api.php', {
    method: 'POST',
    body: new URLSearchParams({ action: 'frontdesk_ack_notif', notif_id: notifId })
  });
  const data = await res.json();
  if (data.success) {
    showCenterPopup('Alert Acknowledged', 'Management and the Guest Dashboard have been updated.');
    await syncFrontDeskInbox();
  }
}

function openFdRequestNoteModal(notifId, decision) {
  const modal = document.getElementById('fdRequestNoteModal');
  if (!modal) return;
  document.getElementById('fdReqModalNotifId').value = notifId;
  document.getElementById('fdReqModalDecision').value = decision;

  const isDel = decision === 'delivered';
  const isOtw = decision === 'on_the_way';
  document.getElementById('fdReqModalTag').textContent = isDel
    ? 'Delivery Confirmation'
    : (isOtw ? 'Dispatch Confirmation' : 'Item Unavailable Notice');
  document.getElementById('fdReqModalTitle').textContent = isDel
    ? 'Mark Order as Delivered'
    : (isOtw ? 'Mark Order as On the Way' : 'Mark Request as Not Available');
  document.getElementById('fdReqModalLabel').textContent = isDel
    ? 'Optional Completion Note (Sent to Manager & Guest)'
    : (isOtw
        ? 'Optional Delivery Note (Sent to Manager & Guest)'
        : 'Reason / Alternative Options (Sent to Manager & Guest)');

  const input = document.getElementById('fdReqModalInput');
  input.value = '';
  input.placeholder = isDel
    ? 'e.g., Your order has been delivered to your room. Enjoy!'
    : (isOtw
        ? 'e.g., Your order is being delivered to your room shortly.'
        : 'e.g., Fresh milk is currently out of stock. Would you prefer coffee, tea, or juice instead?');

  modal.classList.remove('hidden');
  modal.classList.add('flex');
  setTimeout(() => input.focus(), 50);
}

function closeFdRequestNoteModal() {
  const modal = document.getElementById('fdRequestNoteModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
  if (window.bvPendingBoardReload) {
    window.bvPendingBoardReload = false;
    sessionStorage.setItem('bv_fd_scroll_y', String(window.scrollY));
    window.location.reload();
  }
}

async function submitFdRequestNoteModal() {
  const notifId  = document.getElementById('fdReqModalNotifId').value;
  const decision = document.getElementById('fdReqModalDecision').value;
  const note     = document.getElementById('fdReqModalInput').value.trim();
  const btn      = document.getElementById('fdReqModalSubmitBtn');

  if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }

  const res = await fetch('/bella_vista/public/realtime_api.php', {
    method: 'POST',
    body: new URLSearchParams({
      action: 'frontdesk_request_action',
      notif_id: notifId,
      decision: decision,
      staff_note: note
    })
  });
  const data = await res.json();
  if (btn) { btn.disabled = false; btn.textContent = 'Confirm & Notify'; }
  closeFdRequestNoteModal();

  if (data.success) {
    const popTitle = decision === 'delivered'
      ? 'Order Marked: Delivered'
      : (decision === 'on_the_way' ? 'Order Marked: On the Way' : 'Order Marked: Not Available');
    showCenterPopup(popTitle, data.message);
    await syncFrontDeskInbox();
  } else {
    showCenterPopup('Action Notice', data.error || 'Unable to update guest request.');
  }
}

function escapeFdHtml(str) {
  return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

syncFrontDeskInbox();
setInterval(syncFrontDeskInbox, 3000);
</script>
</body>
</html>
```[cite: 16]