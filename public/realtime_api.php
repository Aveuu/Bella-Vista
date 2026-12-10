<?php
require '../config/session.php';
$actionCheck = $_POST['action'] ?? $_GET['action'] ?? '';
if (in_array($actionCheck, ['om_messages_state', 'om_send_message', 'om_mark_read'], true)) {
    if (!empty($_COOKIE['BV_OWNER_SESS']) && empty($_COOKIE['BV_MANAGER_SESS'])) {
        startRoleSession('owner');
    } elseif (!empty($_COOKIE['BV_MANAGER_SESS']) && empty($_COOKIE['BV_OWNER_SESS'])) {
        startRoleSession('manager');
    } else {
        startRoleSession(($_GET['portal'] ?? $_POST['portal'] ?? '') === 'owner' ? 'owner' : 'manager');
    }
} elseif ($actionCheck === 'owner_dashboard_state') {
    startRoleSession('owner');
} elseif (in_array($actionCheck, ['manager_update_booking', 'manager_send_notif', 'manager_dashboard_state', 'manager_messages_state'], true)) {
    startRoleSession('manager');
} elseif (in_array($actionCheck, ['frontdesk_state', 'frontdesk_ack_notif', 'frontdesk_request_action'], true)) {
    startRoleSession('front_desk');
} else {
    session_start();
}
date_default_timezone_set('Asia/Manila');
header('Content-Type: application/json');
require '../config/db.php';
require '../config/activity_log.php';
require_once '../config/owner_report_period.php';
require_once '../config/security_deposit.php';

// Ensure room_reviews table exists automatically
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS room_reviews (
            review_id INT AUTO_INCREMENT PRIMARY KEY,
            room_category VARCHAR(30) NOT NULL,
            guest_id INT NULL,
            guest_name VARCHAR(120) NOT NULL,
            guest_email VARCHAR(150) NOT NULL,
            rating TINYINT NOT NULL,
            comment TEXT NOT NULL,
            is_verified_stay TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_room_category (room_category),
            INDEX idx_guest_email (guest_email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {}

$rawInput = file_get_contents('php://input');
$parsedInput = [];
if (!empty($rawInput)) {
    parse_str($rawInput, $parsedInput);
    if (empty($parsedInput['action'])) {
        $jsonInput = json_decode($rawInput, true);
        if (is_array($jsonInput)) {
            $parsedInput = $jsonInput;
        }
    }
}

$action = $_POST['action'] ?? $_GET['action'] ?? $parsedInput['action'] ?? '';

function triggerWaitlistAlerts(PDO $pdo, int $room_id, string $check_in, string $check_out): int {
    $stmt = $pdo->prepare("
        SELECT w.*
        FROM room_waitlist w
        WHERE w.room_id = ?
          AND w.status = 'waiting'
          AND (w.check_in < ? AND w.check_out > ?)
          AND w.room_id NOT IN (
              SELECT b.room_id FROM bookings b
              WHERE b.status IN ('pending_verification', 'confirmed', 'checked_in')
                AND (b.check_in < w.check_out AND b.check_out > w.check_in)
          )
        ORDER BY w.created_at ASC
    ");
    $stmt->execute([$room_id, $check_out, $check_in]);
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($matches)) {
        $upd = $pdo->prepare("UPDATE room_waitlist SET status = 'notified', notified_at = NOW() WHERE waitlist_id = ?");
        foreach ($matches as $m) {
            $upd->execute([$m['waitlist_id']]);
        }
    }
    return count($matches);
}

/* =========================================================
   0A. GET ROOM REVIEWS & AVERAGE RATINGS (PUBLIC + MEMBER)
========================================================= */
if ($action === 'get_room_reviews') {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM room_reviews")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('room_code', $cols, true)) {
            $pdo->exec("ALTER TABLE room_reviews ADD COLUMN room_code VARCHAR(50) NULL AFTER room_category");
        }
    } catch (Throwable $e) {}

    $roomCodes = ['Room A', 'Room B', 'Room C', 'FR1', 'FR2', 'FR3', 'VIP 1', 'VIP 2', 'Grand Hall'];
    $roomsSummary = [];
    foreach ($roomCodes as $rc) {
        $roomsSummary[$rc] = [
            'avg_rating'   => 0,
            'review_count' => 0,
            'reviews'      => []
        ];
    }

    $stmt = $pdo->query("
        SELECT review_id, room_category, room_code, guest_name, rating, comment, is_verified_stay,
               DATE_FORMAT(created_at, '%b %d, %Y') AS formatted_date
        FROM room_reviews
        ORDER BY created_at DESC
    ");
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($rows as $row) {
        $rc = trim((string)($row['room_code'] ?? ''));
        if ($rc === '' || !isset($roomsSummary[$rc])) continue;
        $roomsSummary[$rc]['reviews'][] = [
            'review_id'        => (int)$row['review_id'],
            'guest_name'       => $row['guest_name'],
            'rating'           => (int)$row['rating'],
            'comment'          => $row['comment'],
            'is_verified_stay' => (int)$row['is_verified_stay'],
            'date'             => $row['formatted_date']
        ];
    }

    foreach ($roomsSummary as $rc => &$data) {
        $count = count($data['reviews']);
        $data['review_count'] = $count;
        if ($count > 0) {
            $sum = array_sum(array_column($data['reviews'], 'rating'));
            $data['avg_rating'] = round($sum / $count, 1);
        }
    }
    unset($data);

    echo json_encode(['success' => true, 'rooms' => $roomsSummary]);
    exit;
}

/* =========================================================
   0B. SUBMIT ROOM REVIEW & STAR RATING (LOGGED-IN GUESTS)
========================================================= */
if ($action === 'submit_room_review' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $guest_name  = $_SESSION['guest_name'] ?? 'Guest';
    $guest_id    = $_SESSION['guest_id'] ?? null;

    if (!$guest_email) {
        echo json_encode(['error' => 'Please sign in to leave a room rating and comment.']);
        exit;
    }

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM room_reviews")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('room_code', $cols, true)) {
            $pdo->exec("ALTER TABLE room_reviews ADD COLUMN room_code VARCHAR(50) NULL AFTER room_category");
        }
    } catch (Throwable $e) {}

    $category = trim($_POST['room_category'] ?? $parsedInput['room_category'] ?? '');
    $roomCode = trim($_POST['room_code'] ?? $parsedInput['room_code'] ?? '');
    $rating   = (int)($_POST['rating'] ?? $parsedInput['rating'] ?? 0);
    $comment  = trim($_POST['comment'] ?? $parsedInput['comment'] ?? '');

    $allowedRooms = ['Room A', 'Room B', 'Room C', 'FR1', 'FR2', 'FR3', 'VIP 1', 'VIP 2', 'Grand Hall'];
    if (!in_array($roomCode, $allowedRooms, true)) {
        echo json_encode(['error' => 'Invalid specific room selected.']);
        exit;
    }
    if ($rating < 1 || $rating > 5) {
        echo json_encode(['error' => 'Please select a star rating from 1 to 5.']);
        exit;
    }
    if (mb_strlen($comment) < 4) {
        echo json_encode(['error' => 'Please write a brief comment (at least 4 characters).']);
        exit;
    }

    // Enforce: Guest must have checked out from THIS EXACT room_code within the last 7 days
    $chkElig = $pdo->prepare("
        SELECT b.booking_id
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE LOWER(b.guest_email) = LOWER(?)
          AND LOWER(TRIM(b.status)) = 'checked_out'
          AND LOWER(TRIM(r.room_code)) = LOWER(?)
          AND TIMESTAMPDIFF(HOUR, COALESCE(b.checked_out_at, CONCAT(b.check_out, ' 23:59:59')), NOW()) <= (7 * 24)
        LIMIT 1
    ");
    $chkElig->execute([$guest_email, $roomCode]);
    if (!$chkElig->fetchColumn()) {
        echo json_encode(['error' => "You can only rate and comment on {$roomCode} if you checked out from {$roomCode} within the last 7 days."]);
        exit;
    }

    $isVerified = 1;

    // Update existing review if guest already reviewed THIS EXACT room_code, otherwise insert
    $existStmt = $pdo->prepare("SELECT review_id FROM room_reviews WHERE LOWER(guest_email) = LOWER(?) AND LOWER(TRIM(room_code)) = LOWER(?) LIMIT 1");
    $existStmt->execute([$guest_email, $roomCode]);
    $existingId = $existStmt->fetchColumn();

    if ($existingId) {
        $upd = $pdo->prepare("
            UPDATE room_reviews
            SET room_category = ?, room_code = ?, rating = ?, comment = ?, guest_name = ?, is_verified_stay = ?, created_at = NOW()
            WHERE review_id = ?
        ");
        $upd->execute([$category, $roomCode, $rating, $comment, $guest_name, $isVerified, $existingId]);
        $msg = "Your review for {$roomCode} has been updated!";
    } else {
        $ins = $pdo->prepare("
            INSERT INTO room_reviews (room_category, room_code, guest_id, guest_name, guest_email, rating, comment, is_verified_stay)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$category, $roomCode, $guest_id, $guest_name, $guest_email, $rating, $comment, $isVerified]);
        $msg = "Thank you! Your {$rating}-star feedback for {$roomCode} is now live.";
    }

    if (function_exists('logActivity')) {
        logActivity($pdo, $guest_id, 'guest', "Submitted {$rating}-star review for {$roomCode}");
    }

    echo json_encode(['success' => true, 'message' => $msg]);
    exit;
}

/* =========================================================
   1. GUEST REAL-TIME FEED (Bookings, Waitlist, Notifications)
========================================================= */
if ($action === 'guest_state') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $guest_id    = $_SESSION['guest_id'] ?? null;

    if (!$guest_email) {
        echo json_encode(['logged_in' => false]);
        exit;
    }

    // Verify that the guest account still exists in users table (in case removed by Owner)
    $chkUserStmt = $pdo->prepare("SELECT user_id FROM users WHERE LOWER(email) = LOWER(?) AND LOWER(role) = 'guest' LIMIT 1");
    $chkUserStmt->execute([trim($guest_email)]);
    if (!$chkUserStmt->fetchColumn()) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        echo json_encode(['logged_in' => false]);
        exit;
    }

    if ($guest_id) {
        $stmt = $pdo->prepare("
            SELECT b.*, r.room_code, r.room_type, r.housekeeping_status
            FROM bookings b
            JOIN rooms r ON b.room_id = r.room_id
            WHERE b.guest_id = ? OR b.guest_email = ?
            ORDER BY b.created_at DESC
        ");
        $stmt->execute([$guest_id, $guest_email]);
    } else {
        $stmt = $pdo->prepare("
           SELECT b.*, r.room_code, r.room_type, r.housekeeping_status
            FROM bookings b
            JOIN rooms r ON b.room_id = r.room_id
            WHERE b.guest_email = ?
            ORDER BY b.created_at DESC
        ");
        $stmt->execute([$guest_email]);
    }
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $todayObj = new DateTime(date('Y-m-d'));
    foreach ($bookings as &$b) {
        $checkInObj  = new DateTime(date('Y-m-d', strtotime($b['check_in'])));
        $checkOutObj = new DateTime(date('Y-m-d', strtotime($b['check_out'])));
        $b['nights']      = max(1, (int)$checkInObj->diff($checkOutObj)->days);
        $b['days_before'] = (int)$todayObj->diff($checkInObj)->format('%r%a');
        $b['can_cancel']  = in_array($b['status'], ['pending_verification', 'confirmed']) && $b['days_before'] >= 3;

        $hk = $b['housekeeping_status'] ?? 'VR';
        $st = $b['status'];

        if ($st === 'pending_verification') {
            $b['tracking_stage']      = 'Pending';
            $b['reservation_status']  = 'Tentative / Pending';
            $b['room_tracking_code']  = 'Any (Inventory Hold)';
            $b['tracking_action']     = 'Awaiting payment, deposit, or booking approval; room is temporarily held.';
            $b['tracking_step']       = 1;
        } elseif ($st === 'confirmed') {
            $b['tracking_stage']      = 'Booking Confirmed';
            $b['reservation_status']  = 'Confirmed / Reserved';
            $b['room_tracking_code']  = in_array($hk, ['VR', 'VC']) ? 'VR / VCI' : $hk;
            $b['tracking_action']     = 'Payment or guarantee is verified; system blocks a specific room or room type.';
            $b['tracking_step']       = 2;
        } elseif ($st === 'checked_in') {
            $b['tracking_stage']      = 'Time for Check-In';
            $b['reservation_status']  = 'Due In / Arrival → Checked In';
            $b['room_tracking_code']  = 'VR / VCI → Occupied Clean (OC)';
            $b['tracking_action']     = 'Front desk verifies guest ID, collects payment, issues keys, and updates room to Occupied.';
            $b['tracking_step']       = 3;
        } elseif ($st === 'checked_out') {
            $b['tracking_stage']      = 'Time for Check-Out';
            $b['reservation_status']  = 'Due Out → Checked Out';
            $b['room_tracking_code']  = 'OC / OD → Vacant Dirty (VD)';
            $b['tracking_action']     = 'Guest settles the bill and returns keys; system alerts Housekeeping to clean the room.';
            $b['tracking_step']       = 4;
        } else {
            $b['tracking_stage']      = 'Cancelled';
            $b['reservation_status']  = 'Cancelled';
            $b['room_tracking_code']  = $hk;
            $b['tracking_action']     = 'Reservation released back to inventory.';
            $b['tracking_step']       = 0;
        }

        $fineApproved = ((int)($b['fine_approved'] ?? 0)) === 1 && ($b['inspection_status'] ?? '') !== 'rejected';
        $combinedFine = (float)($b['damage_fee'] ?? 0) + (float)($b['smoking_fine'] ?? 0);
        $finePaidAmt  = max(0.0, (float)($b['fine_paid_amount'] ?? 0));
        if ($finePaidAmt <= 0 && ((int)($b['fine_settled'] ?? 0) === 1) && $combinedFine > 0) {
            $finePaidAmt = $combinedFine;
        }
        $unpaidFine          = $fineApproved ? max(0.0, $combinedFine - $finePaidAmt) : 0.00;
        $b['fine_paid_amount'] = round($finePaidAmt, 2);
        $b['total_fines']      = round($unpaidFine, 2);
        $b['balance']          = max(0.0, (float)$b['grand_total'] - (float)$b['downpayment']) + $unpaidFine;
    }
    unset($b);

    $wStmt = $pdo->prepare("
        SELECT w.*, r.room_code, r.room_type, r.base_rate
        FROM room_waitlist w
        JOIN rooms r ON w.room_id = r.room_id
        WHERE w.guest_email = ? AND w.status IN ('waiting', 'notified')
        ORDER BY w.created_at DESC
    ");
    $wStmt->execute([$guest_email]);
    $waitlist = $wStmt->fetchAll(PDO::FETCH_ASSOC);

    try {
        $gmCols = $pdo->query("SHOW COLUMNS FROM guest_messages")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('staff_status', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_status VARCHAR(30) NULL AFTER status");
        }
        if (!in_array('staff_note', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_note TEXT NULL AFTER staff_status");
        }
    } catch (Throwable $e) {}

    $msgStmt = $pdo->prepare("
        SELECT message_id, booking_ref, subject, message, status, staff_status, staff_note, created_at
        FROM guest_messages
        WHERE guest_email = ?
        ORDER BY created_at ASC
    ");
    $msgStmt->execute([$guest_email]);
    $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

    $notifications = [];

    foreach ($waitlist as $w) {
        if ($w['status'] === 'notified') {
            $notifications[] = [
                'id'          => 'wl_' . $w['waitlist_id'],
                'type'        => 'waitlist_available',
                'title'       => "Room Opened Up: {$w['room_code']}!",
                'body'        => "Another guest cancelled their reservation! {$w['room_code']} ({$w['room_type']}) is now available for {$w['check_in']} to {$w['check_out']}.",
                'time'        => $w['notified_at'] ?: $w['created_at'],
                'waitlist_id' => (int)$w['waitlist_id'],
                'room_id'     => $w['room_id'],
                'check_in'    => $w['check_in'],
                'check_out'   => $w['check_out'],
                'num_guests'  => $w['num_guests']
            ];
        } else {
            $notifications[] = [
                'id'          => 'wl_wait_' . $w['waitlist_id'],
                'type'        => 'waitlist_active',
                'title'       => "On Waitlist: {$w['room_code']}",
                'body'        => "Monitoring {$w['room_code']} for {$w['check_in']} → {$w['check_out']}. You will be alerted immediately if a guest cancels 3+ days before check-in.",
                'time'        => $w['created_at'],
                'waitlist_id' => (int)$w['waitlist_id'],
                'room_id'     => $w['room_id'],
                'check_in'    => $w['check_in'],
                'check_out'   => $w['check_out']
            ];
        }
    }

    foreach ($bookings as $b) {
        if ($b['status'] === 'cancelled') {
            $notifications[] = [
                'id'    => 'cancel_' . $b['booking_id'],
                'type'  => 'cancellation',
                'title' => "Booking Cancelled ({$b['booking_ref']})",
                'body'  => "Your reservation for {$b['room_code']} ({$b['check_in']} → {$b['check_out']}) was cancelled.",
                'time'  => $b['created_at']
            ];
        } elseif ($b['status'] === 'confirmed') {
            $notifications[] = [
                'id'    => 'conf_' . $b['booking_id'],
                'type'  => 'confirmed',
                'title' => "Booking Confirmed ({$b['booking_ref']})",
                'body'  => "Bella Vista Management confirmed your stay in {$b['room_code']} ({$b['check_in']} → {$b['check_out']}).",
                'time'  => $b['created_at']
            ];
        } elseif ($b['status'] === 'checked_in') {
            $coDateOnly = date('Y-m-d', strtotime($b['check_out']));
            $todayDate  = date('Y-m-d');
            if ($coDateOnly <= $todayDate) {
                $notifications[] = [
                    'id'    => 'due_co_' . $b['booking_id'],
                    'type'  => 'checkout_due',
                    'title' => "⏰ Time for Check-Out ({$b['room_code']} • {$b['booking_ref']})",
                    'body'  => "Standard check-out time is 12:00 NN today ({$coDateOnly}). Please settle any remaining balance or fines and return your key at the Front Desk.",
                    'time'  => $coDateOnly . ' 12:00:00'
                ];
            } else {
                $notifications[] = [
                    'id'    => 'inhouse_' . $b['booking_id'],
                    'type'  => 'checked_in',
                    'title' => "Checked-In Active ({$b['room_code']} • {$b['booking_ref']})",
                    'body'  => "Enjoy your stay in {$b['room_code']}! Scheduled check-out is on {$coDateOnly} at 12:00 NN.",
                    'time'  => $b['checked_in_at'] ?: $b['created_at']
                ];
            }
        } elseif ($b['status'] === 'checked_out') {
            $notifications[] = [
                'id'    => 'done_co_' . $b['booking_id'],
                'type'  => 'checked_out',
                'title' => " Checked-Out Completed ({$b['room_code']} • {$b['booking_ref']})",
                'body'  => "Thank you for staying at Bella Vista! Your check-out from {$b['room_code']} has been processed.",
                'time'  => $b['checked_out_at'] ?: $b['created_at']
            ];
        }

                    $totalViolationFine = (float)($b['damage_fee'] ?? 0) + (float)($b['smoking_fine'] ?? 0);
            if (((int)($b['fine_approved'] ?? 0)) === 1 && $totalViolationFine > 0) {
                $isFinePaid = ((int)($b['fine_settled'] ?? 0)) === 1;
                $notifications[] = [
                    'id'             => 'fine_' . $b['booking_id'],
                    'type'           => 'fine_notice',
                    'booking_id'     => (int)$b['booking_id'],
                    'booking_ref'    => $b['booking_ref'],
                    'damage_fee'     => $totalViolationFine,
                    'balance'        => (float)$b['balance'],
                    'fine_settled'   => $isFinePaid ? 1 : 0,
                    'policy_violated'=> $b['policy_violated'] ?? '',
                    'inspection_notes'=> $b['inspection_notes'] ?? '',
                    'damage_proof_path'=> $b['damage_proof_path'] ?? '',
                    'title'          => ($isFinePaid ? " Fine Settled" : "⚠ Manager Approved Violation / Damage Fine") . " ({$b['booking_ref']})",
                    'body'           => "Amount: ₱" . number_format($totalViolationFine, 2)
                                  . (!empty($b['policy_violated']) ? " • Violation: {$b['policy_violated']}" : "")
                                  . (!empty($b['inspection_notes']) ? " • Notes: {$b['inspection_notes']}" : "")
                                  . ($isFinePaid ? " — Payment receipt recorded." : " — Please settle via QR in 'Check-Out & Fines' before check-out."),
                'time'           => $b['fine_paid_at'] ?: ($b['checked_out_at'] ?: date('Y-m-d H:i:s'))
            ];
        }
    }

    $ackStmt = $pdo->query("SELECT booking_ref, title, body, is_read, created_at FROM staff_notifications WHERE target_role = 'front_desk' ORDER BY created_at DESC LIMIT 50");
    $staffNotifs = $ackStmt ? $ackStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($messages as $m) {
        $stStaff = $m['staff_status'] ?? '';
        if ($stStaff === 'delivered') {
            $notifications[] = [
                'id'    => 'req_del_' . $m['message_id'],
                'type'  => 'request_delivered',
                'title' => " Order Delivered ({$m['subject']})",
                'body'  => $m['staff_note'] ?: "Your requested order/service (\"{$m['message']}\") has been delivered to your room!",
                'time'  => $m['created_at']
            ];
        } elseif ($stStaff === 'on_the_way') {
            $notifications[] = [
                'id'    => 'req_otw_' . $m['message_id'],
                'type'  => 'request_on_the_way',
                'title' => "Your Order Is On the Way ({$m['subject']})",
                'body'  => $m['staff_note'] ?: "Your requested order/service (\"{$m['message']}\") is now on the way to your room!",
                'time'  => $m['created_at']
            ];
        } elseif ($stStaff === 'not_available') {
            $notifications[] = [
                'id'    => 'req_na_' . $m['message_id'],
                'type'  => 'request_not_available',
                'title' => "Item / Service Not Available: {$m['subject']}",
                'body'  => $m['staff_note'] ?: "We apologize, your requested item/service (\"{$m['message']}\") is currently unavailable. Please reply with your preferred alternative.",
                'time'  => $m['created_at']
            ];
        } elseif ($m['status'] === 'forwarded' || $m['status'] === 'read') {
            $fdAcknowledged = false;
            foreach ($staffNotifs as $sn) {
                if ((int)$sn['is_read'] === 1 && (
                    (!empty($m['booking_ref']) && $sn['booking_ref'] === $m['booking_ref']) ||
                    stripos($sn['body'], $m['message']) !== false ||
                    stripos($sn['title'], $m['subject']) !== false
                )) {
                    $fdAcknowledged = true;
                    break;
                }
            }

            if ($fdAcknowledged) {
                $label = ' Acknowledged by Front Desk';
                $desc  = "Front Desk staff has acknowledged and is actively handling your request: \"{$m['message']}\".";
            } elseif ($m['status'] === 'forwarded') {
                $label = 'Acknowledged & Dispatched to Front Desk';
                $desc  = "Your request \"{$m['message']}\" has been forwarded by Management to Front Desk.";
            } else {
                $label = 'Acknowledged by Manager';
                $desc  = "Your request \"{$m['message']}\" has been reviewed by Bella Vista Management.";
            }

            $notifications[] = [
                'id'    => 'msg_' . $m['message_id'],
                'type'  => 'manager_ack',
                'title' => "{$label}: {$m['subject']}",
                'body'  => $desc,
                'time'  => $m['created_at']
            ];
        }
    }

    usort($notifications, fn($a, $b) => strcmp($b['time'], $a['time']));

    echo json_encode([
        'logged_in'     => true,
        'bookings'      => $bookings,
        'waitlist'      => $waitlist,
        'messages'      => $messages,
        'notifications' => $notifications
    ]);
    exit;
}

/* =========================================================
   2. JOIN ROOM WAITLIST
========================================================= */
if ($action === 'join_waitlist' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $guest_name  = $_SESSION['guest_name'] ?? 'Guest';
    $guest_id    = $_SESSION['guest_id'] ?? null;

    $room_id    = (int)($_POST['room_id'] ?? 0);
    $check_in   = trim($_POST['check_in'] ?? '');
    $check_out  = trim($_POST['check_out'] ?? '');
    $num_guests = max(1, (int)($_POST['num_guests'] ?? 1));

    if (!$guest_email) {
        echo json_encode(['error' => 'Please login first to join the waitlist.']);
        exit;
    }
    if (!$room_id || !$check_in || !$check_out || $check_out <= $check_in) {
        echo json_encode(['error' => 'Please select a valid room and check-in/check-out dates.']);
        exit;
    }

    // Block guest from joining waitlist on a room they already booked for overlapping dates
    $ownBookStmt = $pdo->prepare("
        SELECT COUNT(*) FROM bookings
        WHERE room_id = ?
          AND LOWER(guest_email) = LOWER(?)
          AND status IN ('pending_verification', 'confirmed', 'checked_in')
          AND (check_in < ? AND check_out > ?)
    ");
    $ownBookStmt->execute([$room_id, $guest_email, $check_out, $check_in]);
    if ((int)$ownBookStmt->fetchColumn() > 0) {
        echo json_encode(['error' => 'You already have an active reservation for this room on the selected dates.']);
        exit;
    }
    $maintCheck = $pdo->prepare("SELECT room_code, status FROM rooms WHERE room_id = ? LIMIT 1");
    $maintCheck->execute([$room_id]);
    $roomInfo = $maintCheck->fetch(PDO::FETCH_ASSOC);
    if ($roomInfo && in_array(strtolower(trim((string)$roomInfo['status'])), ['maintenance', 'under_maintenance', 'major_repair', 'out_of_order'], true)) {
        echo json_encode(['error' => "{$roomInfo['room_code']} is currently closed for major repair / maintenance. Waitlist is disabled."]);
        exit;
    }

    $availStmt = $pdo->prepare("
        SELECT room_code FROM rooms
        WHERE room_id = ? AND LOWER(COALESCE(status, 'available')) = 'available'
          AND room_id NOT IN (
              SELECT room_id FROM bookings
              WHERE status IN ('pending_verification', 'confirmed', 'checked_in')
                AND (check_in < ? AND check_out > ?)
          )
    ");
    $availStmt->execute([$room_id, $check_out, $check_in]);
    $freeRoom = $availStmt->fetchColumn();

    if ($freeRoom) {
        echo json_encode([
            'available_now' => true,
            'message' => "{$freeRoom} is actually available right now for those dates! You can book it immediately."
        ]);
        exit;
    }

    $dup = $pdo->prepare("
        SELECT waitlist_id FROM room_waitlist
        WHERE guest_email = ? AND room_id = ? AND check_in = ? AND check_out = ? AND status IN ('waiting', 'notified')
    ");
    $dup->execute([$guest_email, $room_id, $check_in, $check_out]);
    if ($dup->fetch()) {
        echo json_encode(['error' => 'You are already on the waitlist for this room and dates.']);
        exit;
    }

    $ins = $pdo->prepare("
        INSERT INTO room_waitlist (guest_id, guest_name, guest_email, room_id, check_in, check_out, num_guests)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$guest_id, $guest_name, $guest_email, $room_id, $check_in, $check_out, $num_guests]);

    $roomCode = $pdo->query("SELECT room_code FROM rooms WHERE room_id = {$room_id}")->fetchColumn();
    logActivity($pdo, $guest_id, 'guest', "Joined waitlist for {$roomCode} ({$check_in} to {$check_out})");

    echo json_encode([
        'success' => true,
        'message' => "Added to Waitlist for {$roomCode} ({$check_in} → {$check_out}). We will notify you immediately if the current guest cancels!"
    ]);
    exit;
}

/* =========================================================
   3. LEAVE / CANCEL WAITLIST ENTRY
========================================================= */
if ($action === 'cancel_waitlist' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $guest_id    = !empty($_SESSION['guest_id']) ? (int)$_SESSION['guest_id'] : null;
    $waitlist_id = (int)($_POST['waitlist_id'] ?? 0);
    $room_id     = (int)($_POST['room_id'] ?? 0);
    $check_in    = trim($_POST['check_in'] ?? '');
    $check_out   = trim($_POST['check_out'] ?? '');

    if (!$guest_email) {
        echo json_encode(['error' => 'Please login first to leave the waitlist.']);
        exit;
    }

    if ($waitlist_id > 0) {
        $stmt = $pdo->prepare("UPDATE room_waitlist SET status = 'cancelled' WHERE waitlist_id = ? AND guest_email = ? AND status IN ('waiting', 'notified')");
        $stmt->execute([$waitlist_id, $guest_email]);
    } elseif ($room_id > 0 && $check_in && $check_out) {
        $stmt = $pdo->prepare("UPDATE room_waitlist SET status = 'cancelled' WHERE guest_email = ? AND room_id = ? AND check_in = ? AND check_out = ? AND status IN ('waiting', 'notified')");
        $stmt->execute([$guest_email, $room_id, $check_in, $check_out]);
    } else {
        echo json_encode(['error' => 'Unable to remove waitlist entry.']);
        exit;
    }

    if ($stmt->rowCount() < 1) {
        echo json_encode(['error' => 'You are not on the waitlist for this room and these dates.']);
        exit;
    }

    logActivity($pdo, $guest_id, 'guest', "Left waitlist" . ($room_id ? " for room #{$room_id}" : " #{$waitlist_id}") . ($check_in ? " ({$check_in} to {$check_out})" : ''));
    echo json_encode(['success' => true, 'message' => 'You have been removed from the waitlist.']);
    exit;
}

/* =========================================================
   4. GUEST INSTANT CANCELLATION (3-DAY REFUND POLICY)
========================================================= */
if ($action === 'guest_cancel_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $guest_id    = $_SESSION['guest_id'] ?? null;
    $booking_id  = (int)($_POST['booking_id'] ?? 0);

    if (!$guest_email || !$booking_id) {
        echo json_encode(['error' => 'Unauthorized request.']);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT * FROM bookings
        WHERE booking_id = ? AND (guest_id = ? OR guest_email = ?)
        LIMIT 1
    ");
    $stmt->execute([$booking_id, $guest_id, $guest_email]);
    $b = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$b || !in_array($b['status'], ['pending_verification', 'confirmed'], true)) {
        echo json_encode(['error' => 'Booking cannot be cancelled at its current stage.']);
        exit;
    }

    $todayObj   = new DateTime(date('Y-m-d'));
    $checkInObj = new DateTime(date('Y-m-d', strtotime($b['check_in'])));
    $daysBefore = (int)$todayObj->diff($checkInObj)->format('%r%a');

    // >= 3 days prior = Automatic Refund; < 3 days prior = Strictly Non-Refundable
    $isRefundable = ($daysBefore >= 3);
    $refundAmount = $isRefundable ? (float)$b['downpayment'] : 0.00;
    $refundStatus = $isRefundable ? 'refunded' : 'non_refundable';
    $cancelReason = $isRefundable
        ? "Guest cancelled {$daysBefore} day(s) prior to check-in (Eligible for Automatic Refund)"
        : "Guest cancelled {$daysBefore} day(s) prior to check-in (< 3 days — Strictly Non-Refundable)";

    $pdo->prepare("
        UPDATE bookings
        SET status = 'cancelled',
            cancelled_at = NOW(),
            cancel_reason = ?,
            refund_amount = ?,
            refund_status = ?
        WHERE booking_id = ?
    ")->execute([$cancelReason, $refundAmount, $refundStatus, $booking_id]);

    $pdo->prepare("
        UPDATE rooms
        SET status = 'available', housekeeping_status = 'VR'
        WHERE room_id = ?
          AND LOWER(COALESCE(status, 'available')) NOT IN ('maintenance', 'under_maintenance', 'major_repair', 'out_of_order')
    ")->execute([$b['room_id']]);
    triggerWaitlistAlerts($pdo, (int)$b['room_id'], $b['check_in'], $b['check_out']);

    try {
        $pdo->prepare("
            INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
            VALUES ('manager', ?, ?, ?, 0)
        ")->execute([
            $b['booking_ref'],
            "Booking Cancelled: {$b['booking_ref']} (" . ($isRefundable ? 'Automatic Refund Approved' : 'Non-Refundable') . ")",
            "Guest {$b['guest_name']} cancelled {$b['booking_ref']} ({$daysBefore} days prior). Refund: ₱" . number_format($refundAmount, 2) . "."
        ]);
    } catch (Throwable $ignore) {}

    logActivity($pdo, $guest_id, 'guest', "Cancelled booking {$b['booking_ref']} ({$daysBefore} days before check-in • {$refundStatus})");

    echo json_encode([
        'success'       => true,
        'is_refundable' => $isRefundable,
        'refund_amount' => $refundAmount,
        'message'       => $isRefundable
            ? "Reservation {$b['booking_ref']} cancelled ({$daysBefore} days before check-in). Automatic Refund of ₱" . number_format($refundAmount, 2) . " has been approved!"
            : "Reservation {$b['booking_ref']} cancelled. It is not refundable (cancellations made less than 3 days prior to check-in are strictly non-refundable)."
    ]);
    exit;
}

/* =========================================================
   4A. GUEST CLAIM / PROCESS ELIGIBLE REFUND
========================================================= */
if ($action === 'claim_guest_refund' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $booking_id  = (int)($_POST['booking_id'] ?? 0);

    if (!$guest_email || !$booking_id) {
        echo json_encode(['error' => 'Unauthorized request.']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_id = ? AND LOWER(guest_email) = LOWER(?) AND status = 'cancelled' LIMIT 1");
    $stmt->execute([$booking_id, $guest_email]);
    $b = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$b) {
        echo json_encode(['error' => 'Cancelled booking record not found.']);
        exit;
    }

    $canDt     = new DateTime(date('Y-m-d', strtotime($b['cancelled_at'] ?? 'now')));
    $checkInDt = new DateTime(date('Y-m-d', strtotime($b['check_in'])));
    $daysPrior = (int)$canDt->diff($checkInDt)->format('%r%a');

    if ($daysPrior < 3 && ($b['refund_status'] ?? 'non_refundable') === 'non_refundable') {
        echo json_encode(['error' => 'It is not refundable. Cancellations made less than 3 days prior to the check-in date are strictly non-refundable.']);
        exit;
    }

    $refundAmt = (float)$b['downpayment'];
    $pdo->prepare("UPDATE bookings SET refund_amount = ?, refund_status = 'refunded' WHERE booking_id = ?")->execute([$refundAmt, $booking_id]);
    if (function_exists('logActivity')) {
        logActivity($pdo, $_SESSION['guest_id'] ?? null, 'guest', "Claimed/approved refund of ₱" . number_format($refundAmt, 2) . " for {$b['booking_ref']}");
    }

echo json_encode([
        'success' => true,
        'message' => "Refund of ₱" . number_format($refundAmt, 2) . " for {$b['booking_ref']} is APPROVED!"
    ]);
    exit;
}

/* =========================================================
   4B. SUBMIT QR PAYMENT FOR CHECK-OUT FINES / BALANCE
========================================================= */
if ($action === 'submit_fine_qr_payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $guest_email = $_SESSION['guest_email'] ?? '';
        $booking_id  = (int)($_POST['booking_id'] ?? 0);
        $ref_no      = trim($_POST['fine_payment_ref_no'] ?? '');

        if (!$guest_email || !$booking_id || !preg_match('/^[0-9]{11,13}$/', $ref_no)) {
            echo json_encode(['error' => 'Please enter a valid 11 to 13-digit GCash/Bank reference number.']);
            exit;
        }

        if (empty($_FILES['fine_payment_proof']['name']) || $_FILES['fine_payment_proof']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['error' => 'Please upload your QR payment receipt screenshot.']);
            exit;
        }

        // Auto-add missing columns on bookings table if not yet existing
        $existingCols = $pdo->query("SHOW COLUMNS FROM bookings")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('fine_payment_ref_no', $existingCols, true)) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_payment_ref_no VARCHAR(50) NULL");
        }
        if (!in_array('fine_payment_proof_path', $existingCols, true)) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_payment_proof_path VARCHAR(255) NULL");
        }
        if (!in_array('fine_paid_at', $existingCols, true)) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_paid_at DATETIME NULL");
        }
        if (!in_array('fine_paid_amount', $existingCols, true)) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00");
        }

        $uploadDir = __DIR__ . '/../uploads/receipts/';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0777, true)) {
            echo json_encode(['error' => 'Server failed to create uploads/receipts folder.']);
            exit;
        }

        $ext = strtolower(pathinfo($_FILES['fine_payment_proof']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            echo json_encode(['error' => 'Only JPG, PNG, or WEBP images are allowed.']);
            exit;
        }

        $fileName = 'fine_qr_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $targetFile = $uploadDir . $fileName;

        if (!move_uploaded_file($_FILES['fine_payment_proof']['tmp_name'], $targetFile)) {
            echo json_encode(['error' => 'Failed to save uploaded screenshot file. Check folder permissions.']);
            exit;
        }
        $proofPath = 'uploads/receipts/' . $fileName;

        $stmt = $pdo->prepare("SELECT booking_ref FROM bookings WHERE booking_id = ? AND LOWER(guest_email) = LOWER(?)");
        $stmt->execute([$booking_id, trim($guest_email)]);
        $refCode = $stmt->fetchColumn();

        if (!$refCode) {
            echo json_encode(['error' => 'Reservation not found.']);
            exit;
        }

        $pdo->prepare("
            UPDATE bookings
            SET fine_payment_ref_no = ?, fine_payment_proof_path = ?, fine_paid_at = NOW()
            WHERE booking_id = ?
        ")->execute([$ref_no, $proofPath, $booking_id]);

        $notifiedManager = false;
        try {
            $stmtMgr = $pdo->prepare("
                INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                VALUES ('manager', ?, ?, ?, 0)
            ");
            $stmtMgr->execute([
                $refCode,
                "QR Fine/Balance Payment Submitted ({$refCode})",
                "Guest submitted QR payment Ref #{$ref_no} for check-out fine/balance settlement. Please review and verify first."
            ]);
            $notifiedManager = true;
        } catch (Throwable $notifErr) {}

        try {
            $actorId = $_SESSION['guest_id'] ?? null;
            $pdo->prepare("
                INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                VALUES (?, 'guest', 'manager', ?, ?, 0)
            ")->execute([
                $actorId,
                "QR Fine/Balance Payment Submitted ({$refCode})",
                "Guest submitted QR payment Ref #{$ref_no} for check-out fine/balance settlement. Please review and verify first."
            ]);
            $notifiedManager = true;
        } catch (Throwable $omErr) {}

        echo json_encode([
            'success' => true,
            'message' => $notifiedManager
                ? 'QR payment proof submitted! Manager has been notified to review and verify your settlement first.'
                : 'QR payment proof submitted! Awaiting Manager review and verification.'
        ]);
        exit;

    } catch (Throwable $e) {
        echo json_encode(['error' => 'Server Error: ' . $e->getMessage()]);
        exit;
    }
}

/* =========================================================
   5. MANAGER INSTANT BOOKING STATUS UPDATE
========================================================= */
if ($action === 'manager_update_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['staff_id']) && empty($_SESSION['user_id'])) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $booking_id = (int)($_POST['booking_id'] ?? 0);
    $new_status = $_POST['status'] ?? '';
    $allowed    = ['confirmed', 'checked_in', 'checked_out', 'cancelled'];

    if (!$booking_id || !in_array($new_status, $allowed, true)) {
        echo json_encode(['error' => 'Invalid status update']);
        exit;
    }

    if (in_array($new_status, ['checked_in', 'checked_out'], true)) {
        ensureSecurityDepositSchema($pdo);
    }

    $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE booking_id = ?");
    $bStmt->execute([$booking_id]);
    $bRow = $bStmt->fetch();

    if ($bRow) {
        if ($new_status === 'checked_in' && (
            $bRow['status'] !== 'confirmed'
            || $bRow['security_deposit_status'] !== 'collected'
            || empty($bRow['security_deposit_collected_at'])
        )) {
            echo json_encode(['error' => 'Front Desk must record the security deposit before check-in approval.']);
            exit;
        }

        if (
            $new_status === 'checked_out'
            && $bRow['status'] === 'checked_in'
            && $bRow['security_deposit_status'] === 'collected'
            && !empty($bRow['security_deposit_collected_at'])
        ) {
            $depositSettlement = calculateSecurityDepositCheckout($bRow);
            $pdo->prepare("
                UPDATE bookings
                SET status = 'checked_out',
                    checked_out_at = NOW(),
                    fine_paid_amount = ?,
                    fine_paid_at = CASE WHEN ? > 0 THEN NOW() ELSE fine_paid_at END,
                    fine_settled = ?,
                    security_deposit_deduction = ?,
                    security_deposit_refund_amount = ?,
                    security_deposit_status = ?,
                    security_deposit_settled_at = CASE WHEN ? = 'deducted' THEN NOW() ELSE NULL END
                WHERE booking_id = ? AND status = 'checked_in'
            ")->execute([
                $depositSettlement['fine_paid_amount'],
                $depositSettlement['fine_paid_now'] ? 1 : 0,
                $depositSettlement['fine_settled'],
                $depositSettlement['deduction'],
                $depositSettlement['refund'],
                $depositSettlement['status'],
                $depositSettlement['status'],
                $booking_id,
            ]);
        } else {
            $pdo->prepare("UPDATE bookings SET status = ? WHERE booking_id = ?")->execute([$new_status, $booking_id]);
        }
        if ($new_status === 'cancelled') {
            triggerWaitlistAlerts($pdo, (int)$bRow['room_id'], $bRow['check_in'], $bRow['check_out']);
        }
        $actorId = $_SESSION['staff_id'] ?? $_SESSION['user_id'];
        logActivity($pdo, $actorId, $_SESSION['role'] ?? 'manager', "Updated booking {$bRow['booking_ref']} to {$new_status}");
        echo json_encode(['success' => true, 'booking_ref' => $bRow['booking_ref'], 'status' => $new_status]);
        exit;
    }
}

/* =========================================================
   6. FRONT DESK LIVE NOTIFICATIONS & GUEST MESSAGES FEED
========================================================= */
if ($action === 'frontdesk_state') {
    if (empty($_SESSION['staff_id']) || !in_array($_SESSION['role'] ?? '', ['front_desk', 'manager', 'admin'], true)) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    try {
        try {
            $snCols = $pdo->query("SHOW COLUMNS FROM staff_notifications")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('action_taken', $snCols, true)) {
                $pdo->exec("ALTER TABLE staff_notifications ADD COLUMN action_taken VARCHAR(30) NULL AFTER is_read");
            }
            if (!in_array('acknowledged_at', $snCols, true)) {
                $pdo->exec("ALTER TABLE staff_notifications ADD COLUMN acknowledged_at DATETIME NULL AFTER action_taken");
            }
        } catch (Throwable $e) {}

        $notifs = $pdo->query("
            SELECT notif_id, booking_ref, title, body, is_read, action_taken, acknowledged_at, created_at
            FROM staff_notifications
            WHERE target_role = 'front_desk' OR target_role IS NULL OR target_role = ''
            ORDER BY is_read ASC, notif_id DESC
            LIMIT 30
        ")->fetchAll(PDO::FETCH_ASSOC);

        $msgs = $pdo->query("
            SELECT message_id, booking_ref, guest_name, guest_email, subject, message, status, forwarded_at, created_at
            FROM guest_messages
            ORDER BY FIELD(status, 'unread', 'forwarded', 'read'), created_at DESC
            LIMIT 30
        ")->fetchAll(PDO::FETCH_ASSOC);

        $roomRows = $pdo->query("SELECT room_id, status, housekeeping_status, housekeeping_updated_at FROM rooms ORDER BY room_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$bookRows = $pdo->query("SELECT booking_id, status, inspection_status, fine_approved, fine_settled, damage_fee, smoking_fine, security_deposit_status, security_deposit_collected_at, security_deposit_refund_amount FROM bookings ORDER BY booking_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
$depositRows = $pdo->query("
    SELECT booking_id, status, security_deposit_status, security_deposit_collected_at,
           security_deposit_refund_amount, security_deposit_settled_at
    FROM bookings
    WHERE (status = 'confirmed' AND check_in >= CURDATE())
       OR security_deposit_status = 'refund_due'
    ORDER BY booking_id ASC
")->fetchAll(PDO::FETCH_ASSOC);
$roomSig  = md5(json_encode([$roomRows, $bookRows, $depositRows]));

        echo json_encode([
            'success'        => true,
            'room_signature' => $roomSig,
            'notifications'  => $notifs,
            'messages'       => $msgs
        ]);
    } catch (Throwable $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

/* =========================================================
   7. FRONT DESK ACKNOWLEDGE MANAGER NOTIFICATION
========================================================= */
if ($action === 'frontdesk_ack_notif' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['staff_id']) || !in_array($_SESSION['role'] ?? '', ['front_desk', 'manager', 'admin'], true)) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $notif_id = (int)($_POST['notif_id'] ?? 0);
    if ($notif_id > 0) {
        $pdo->prepare("UPDATE staff_notifications SET is_read = 1, acknowledged_at = NOW() WHERE notif_id = ?")
            ->execute([$notif_id]);

        logActivity($pdo, $_SESSION['staff_id'], $_SESSION['role'] ?? 'front_desk', "Front Desk acknowledged manager alert #{$notif_id}");

        echo json_encode([
            'success'         => true,
            'notif_id'        => $notif_id,
            'acknowledged_at' => date('M d, Y h:i A')
        ]);
        exit;
    }

    echo json_encode(['error' => 'Invalid notification ID']);
    exit;
}

/* =========================================================
   8. MANAGER SEND NOTIFICATION TO FRONT DESK
========================================================= */
if ($action === 'manager_send_notif' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['staff_id'])) {
        echo json_encode(['error' => 'Session expired. Please login again as Manager.']);
        exit;
    }

    $booking_ref = trim($_POST['booking_ref'] ?? $parsedInput['booking_ref'] ?? '');
    $title       = trim($_POST['title'] ?? $parsedInput['title'] ?? '');
    $body        = trim($_POST['body'] ?? $parsedInput['body'] ?? '');
    $msg_id      = (int)($_POST['message_id'] ?? $parsedInput['message_id'] ?? 0);

    if (!$title || !$body) {
        echo json_encode(['error' => 'Please enter both a title and instructions.']);
        exit;
    }

    try {
        $staffId = (int)($_SESSION['staff_id'] ?? $_SESSION['user_id'] ?? 0);
        $stmt = $pdo->prepare("
            INSERT INTO staff_notifications (sender_id, target_role, booking_ref, title, body, is_read)
            VALUES (?, 'front_desk', ?, ?, ?, 0)
        ");
        $stmt->execute([$staffId ?: null, $booking_ref ?: null, $title, $body]);
        $newId = $pdo->lastInsertId();

        if ($msg_id > 0) {
            $pdo->prepare("UPDATE guest_messages SET status = 'forwarded', forwarded_at = NOW() WHERE message_id = ?")
                ->execute([$msg_id]);
        }

        if (function_exists('logActivity')) {
            try {
                logActivity($pdo, $staffId ?: null, $_SESSION['role'] ?? 'manager', "Sent Front Desk notification: {$title}");
            } catch (Throwable $ignore) {}
        }

        echo json_encode([
            'success'      => true,
            'notif_id'     => $newId,
            'sent_at'      => date('M d, Y h:i A'),
            'forwarded_at' => date('M d, Y h:i A'),
            'message'      => 'Notification sent to Front Desk!'
        ]);
    } catch (Throwable $e) {
        echo json_encode(['error' => 'DB Error: ' . $e->getMessage()]);
    }
    exit;
}

/* =========================================================
   9. OWNER <-> MANAGER DIRECT MESSAGES FEED & ACKNOWLEDGE
========================================================= */
if ($action === 'om_messages_state') {
    $role = $_SESSION['role'] ?? '';
    if (!in_array($role, ['owner', 'manager'], true)) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $msgs = $pdo->query("
        SELECT m.*, u.full_name AS sender_name, u.email AS sender_email
        FROM owner_manager_messages m
        LEFT JOIN users u ON m.sender_id = u.user_id
        WHERE m.sender_role IN ('owner', 'manager')
          AND m.recipient_role IN ('owner', 'manager')
        ORDER BY m.created_at DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    $unreadCount = 0;
    foreach ($msgs as $m) {
        if ($m['recipient_role'] === $role && (int)$m['is_read'] === 0) {
            $unreadCount++;
        }
    }

    echo json_encode([
        'success'      => true,
        'messages'     => $msgs,
        'unread_count' => $unreadCount
    ]);
    exit;
}

if ($action === 'om_send_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $role      = $_SESSION['role'] ?? '';
    $sender_id = ($role === 'owner') ? ($_SESSION['owner_id'] ?? 0) : ($_SESSION['staff_id'] ?? 0);

    if (!$sender_id || !in_array($role, ['owner', 'manager'], true)) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $recipient_role = ($role === 'owner') ? 'manager' : 'owner';
    $subject        = trim($_POST['subject'] ?? $parsedInput['subject'] ?? '');
    $message        = trim($_POST['message'] ?? $parsedInput['message'] ?? '');

    if (!$subject || !$message) {
        echo json_encode(['error' => 'Please enter both Subject and Message.']);
        exit;
    }

    $ins = $pdo->prepare("
        INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
        VALUES (?, ?, ?, ?, ?, 0)
    ");
    $ins->execute([$sender_id, $role, $recipient_role, $subject, $message]);

    if (function_exists('logActivity')) {
        $label = ($role === 'owner') ? 'Owner sent message to Manager' : 'Manager sent message to Owner';
        logActivity($pdo, $sender_id, $role, "{$label}: {$subject}");
    }

    echo json_encode(['success' => true, 'message' => 'Message sent!']);
    exit;
}

if ($action === 'om_mark_read' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $role   = $_SESSION['role'] ?? '';
    $msg_id = (int)($_POST['msg_id'] ?? $parsedInput['msg_id'] ?? 0);

    if (!in_array($role, ['owner', 'manager'], true) || $msg_id <= 0) {
        echo json_encode(['error' => 'Invalid request']);
        exit;
    }

    $pdo->prepare("
        UPDATE owner_manager_messages
        SET is_read = 1, read_at = NOW()
        WHERE msg_id = ? AND recipient_role = ?
    ")->execute([$msg_id, $role]);

   echo json_encode(['success' => true]);
    exit;
}

/* =========================================================
   10. MANAGER GUEST MESSAGES LIVE STATE
========================================================= */
if ($action === 'manager_messages_state') {
    if (empty($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    try {
        $gmCols = $pdo->query("SHOW COLUMNS FROM guest_messages")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('staff_status', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_status VARCHAR(30) NULL AFTER status");
        }
        if (!in_array('staff_note', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_note TEXT NULL AFTER staff_status");
        }
    } catch (Throwable $e) {}

    $msgs = $pdo->query("
        SELECT gm.message_id, gm.booking_ref, gm.guest_name, gm.guest_email,
               gm.subject, gm.message, gm.status, gm.staff_status, gm.staff_note,
               gm.forwarded_at, gm.created_at,
               (
                   SELECT r.room_code
                   FROM bookings b
                   JOIN rooms r ON b.room_id = r.room_id
                   WHERE b.booking_ref = gm.booking_ref
                   LIMIT 1
               ) AS room_code
        FROM guest_messages gm
        ORDER BY gm.message_id DESC
        LIMIT 120
    ")->fetchAll(PDO::FETCH_ASSOC);

    $notifs = $pdo->query("
        SELECT notif_id, booking_ref, title, body, is_read, action_taken, acknowledged_at, created_at
        FROM staff_notifications
        ORDER BY notif_id DESC
        LIMIT 30
    ")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success'       => true,
        'messages'      => $msgs,
        'notifications' => $notifs
    ]);
    exit;
}

/* =========================================================
   11. MANAGER DASHBOARD LIVE STATE (Pending, Verified, Logs)
========================================================= */
if ($action === 'manager_dashboard_state') {
    if (empty($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $pending = $pdo->query("
        SELECT b.booking_id, b.booking_ref, b.guest_name, b.guest_email,
               b.check_in, b.check_out, b.downpayment, b.payment_ref_no, b.payment_proof_path,
               r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.status = 'pending_verification'
        ORDER BY b.created_at DESC, b.booking_id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $verified = $pdo->query("
        SELECT b.booking_id, b.booking_ref, b.guest_name, b.guest_email,
               b.check_in, b.check_out, b.downpayment, b.grand_total, b.status,
               r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.status IN ('confirmed', 'checked_in', 'checked_out')
        ORDER BY COALESCE(b.verified_at, b.created_at) DESC, b.booking_id DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    $frontdesk_logs = [];
    try {
        $frontdesk_logs = $pdo->query("
            SELECT a.created_at, a.action, a.description, u.full_name, u.email
            FROM activity_logs a
            LEFT JOIN users u ON a.user_id = u.user_id
            WHERE a.role = 'front_desk' OR u.role = 'front_desk'
            ORDER BY a.created_at DESC
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $frontdesk_logs = [];
    }

    $checkout_rows = $pdo->query("
        SELECT b.booking_id, b.booking_ref, b.guest_name, b.guest_email,
               b.check_in, b.check_out, b.status, b.num_guests, b.extra_pax_count, b.extra_pax_fee,
               b.grand_total, b.downpayment, b.payment_ref_no, b.payment_method,
               b.inspection_status, b.inspection_notes, b.policy_violated, b.damage_fee, b.smoking_fine,
               b.fine_paid_amount, b.fine_approved, b.fine_settled, b.damage_proof_path,
               b.fine_payment_ref_no, b.fine_payment_proof_path,
               r.room_id, r.room_code, r.room_type, r.status AS room_status,
               r.housekeeping_status, r.housekeeping_notes, r.housekeeping_updated_at
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.status = 'checked_in'
        ORDER BY b.check_out ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $roomSyncRows = $pdo->query("SELECT room_id, status, housekeeping_status, housekeeping_updated_at FROM rooms ORDER BY room_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $bookSyncRows = $pdo->query("SELECT booking_id, status, inspection_status, fine_approved, fine_settled, damage_fee, smoking_fine, checked_in_at, checked_out_at, cancelled_at, security_deposit_status, security_deposit_collected_at, security_deposit_refund_amount FROM bookings ORDER BY booking_id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
    $checkinDepositRows = $pdo->query("
        SELECT booking_id, security_deposit_status, security_deposit_collected_at
        FROM bookings
        WHERE status = 'confirmed' AND check_in >= CURDATE()
        ORDER BY booking_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $checkoutSig  = md5(json_encode([$checkout_rows, $roomSyncRows, $bookSyncRows, $checkinDepositRows]));

    $due_checkouts = array_values(array_filter(
        $checkout_rows,
        fn($row) => date('Y-m-d', strtotime($row['check_out'])) <= date('Y-m-d')
    ));

    $unread_msgs = (int)$pdo->query("SELECT COUNT(*) FROM guest_messages WHERE status = 'unread'")->fetchColumn();
    $unread_owner_msgs = 0;
    try {
        $unread_owner_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE recipient_role = 'manager' AND is_read = 0")->fetchColumn();
    } catch (Throwable $e) {}

    echo json_encode([
        'success'            => true,
        'checkout_signature' => $checkoutSig,
        'pending'            => $pending,
        'verified'           => $verified,
        'checkout_queue'     => $checkout_rows,
        'due_checkouts'      => $due_checkouts,
        'frontdesk_logs'     => $frontdesk_logs,
        'unread_msgs'        => $unread_msgs,
        'unread_owner_msgs'  => $unread_owner_msgs
    ]);
    exit;
}

/* =========================================================
   12. OWNER DASHBOARD LIVE STATE (KPIs, Audit Table, Alerts)
========================================================= */
if ($action === 'owner_dashboard_state') {
    if (empty($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $reportPeriod = getOwnerReportPeriod($_GET);
    $bookingDateWhere = "";
    if ($reportPeriod['start'] instanceof DateTimeImmutable && $reportPeriod['end'] instanceof DateTimeImmutable) {
        $startSql = $pdo->quote($reportPeriod['start']->format('Y-m-d H:i:s'));
        $endSql = $pdo->quote($reportPeriod['end']->format('Y-m-d H:i:s'));
        $bookingDateWhere = " AND b.created_at >= {$startSql} AND b.created_at < {$endSql}";
    }

    $gross_revenue = (float)$pdo->query("
        SELECT COALESCE(SUM(
            b.grand_total + CASE WHEN COALESCE(b.fine_approved, 0) = 1 THEN (COALESCE(b.damage_fee, 0) + COALESCE(b.smoking_fine, 0)) ELSE 0 END
        ), 0)
        FROM bookings b
        WHERE b.status IN ('confirmed', 'checked_in', 'checked_out') {$bookingDateWhere}
    ")->fetchColumn();

    $approved_refunds_total = (float)$pdo->query("
        SELECT COALESCE(SUM(b.refund_amount), 0)
        FROM bookings b
        WHERE b.status = 'cancelled' AND b.refund_status = 'refunded' {$bookingDateWhere}
    ")->fetchColumn();

    $total_revenue = max(0, $gross_revenue - $approved_refunds_total);

    $gross_collected_dp = (float)$pdo->query("
        SELECT COALESCE(SUM(
            b.downpayment + CASE
                WHEN COALESCE(b.fine_paid_amount, 0) > 0 THEN COALESCE(b.fine_paid_amount, 0)
                WHEN COALESCE(b.fine_approved, 0) = 1 AND COALESCE(b.fine_settled, 0) = 1 THEN (COALESCE(b.damage_fee, 0) + COALESCE(b.smoking_fine, 0))
                ELSE 0
            END
        ), 0)
        FROM bookings b
        WHERE b.payment_verified = 1 AND b.status IN ('confirmed', 'checked_in', 'checked_out') {$bookingDateWhere}
    ")->fetchColumn();

    $collected_dp = max(0, $gross_collected_dp - $approved_refunds_total);

    $collectible_balance = max(0, $total_revenue - $collected_dp);

    $active_bookings = (int)$pdo->query("
        SELECT COUNT(*)
        FROM bookings b
        WHERE b.status IN ('confirmed', 'checked_in') {$bookingDateWhere}
    ")->fetchColumn();

    $pending_qr = (int)$pdo->query("
        SELECT COUNT(*)
        FROM bookings b
        WHERE b.status = 'pending_verification' {$bookingDateWhere}
    ")->fetchColumn();

    $unread_mgr_msgs = 0;
    try {
        $unread_mgr_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE sender_role = 'manager' AND recipient_role = 'owner' AND is_read = 0")->fetchColumn();
    } catch (Throwable $e) {}

    $recent_payments = $pdo->query("
        SELECT b.booking_ref, b.guest_name, b.downpayment, b.grand_total,
               b.payment_method, b.payment_ref_no, b.payment_proof_path,
               b.payment_verified, b.verified_at, b.status,
               b.refund_amount, b.refund_status,
               b.damage_fee, b.smoking_fine, b.fine_approved, b.fine_settled,
               b.fine_payment_ref_no, b.fine_payment_proof_path,
               r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.status IN ('pending_verification', 'confirmed', 'checked_in', 'checked_out', 'cancelled')
          {$bookingDateWhere}
        ORDER BY b.created_at DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success'             => true,
        'total_revenue'       => $total_revenue,
        'collected_dp'        => $collected_dp,
        'collectible_balance' => $collectible_balance,
        'active_bookings'     => $active_bookings,
        'pending_qr'          => $pending_qr,
        'unread_mgr_msgs'     => $unread_mgr_msgs,
        'recent_payments'     => $recent_payments
    ]);
    exit;
}

/* =========================================================
   13. STAFF ACTION ON GUEST REQUEST (ON THE WAY / NOT AVAILABLE)
========================================================= */
if ($action === 'frontdesk_request_action' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['staff_id']) || !in_array($_SESSION['role'] ?? '', ['front_desk', 'manager', 'admin'], true)) {
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    try {
        $gmCols = $pdo->query("SHOW COLUMNS FROM guest_messages")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('staff_status', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_status VARCHAR(30) NULL AFTER status");
        }
        if (!in_array('staff_note', $gmCols, true)) {
            $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_note TEXT NULL AFTER staff_status");
        }
        $snCols = $pdo->query("SHOW COLUMNS FROM staff_notifications")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('action_taken', $snCols, true)) {
            $pdo->exec("ALTER TABLE staff_notifications ADD COLUMN action_taken VARCHAR(30) NULL AFTER is_read");
        }
    } catch (Throwable $e) {}

    $notif_id     = (int)($_POST['notif_id'] ?? 0);
    $req_decision = trim($_POST['decision'] ?? ''); // 'on_the_way', 'delivered', or 'not_available'
    $custom_note  = trim($_POST['staff_note'] ?? '');

    if ($notif_id <= 0 || !in_array($req_decision, ['on_the_way', 'delivered', 'not_available'], true)) {
        echo json_encode(['error' => 'Invalid request decision.']);
        exit;
    }

    $nStmt = $pdo->prepare("SELECT * FROM staff_notifications WHERE notif_id = ? LIMIT 1");
    $nStmt->execute([$notif_id]);
    $notif = $nStmt->fetch(PDO::FETCH_ASSOC);

    if (!$notif) {
        echo json_encode(['error' => 'Notification not found.']);
        exit;
    }

    $prevAction = $notif['action_taken'] ?? '';
    // Allow transition ONLY from 'on_the_way' -> 'delivered'
    if ($req_decision === 'delivered') {
        if ($prevAction !== 'on_the_way') {
            echo json_encode(['error' => 'Order must be marked as On the Way before marking as Delivered.']);
            exit;
        }
    } elseif (!empty($prevAction)) {
        echo json_encode(['error' => 'An action has already been submitted for this request.']);
        exit;
    }

    // Find matching guest_messages row
    $matchedMsg = null;
    $gStmt = $pdo->prepare("SELECT * FROM guest_messages WHERE booking_ref = ? ORDER BY message_id DESC LIMIT 15");
    $gStmt->execute([$notif['booking_ref'] ?? '']);
    foreach ($gStmt->fetchAll(PDO::FETCH_ASSOC) as $gm) {
        if (stripos($notif['body'], $gm['message']) !== false) {
            $matchedMsg = $gm;
            break;
        }
    }
    if (!$matchedMsg && !empty($notif['booking_ref'])) {
        $fallback = $pdo->prepare("SELECT * FROM guest_messages WHERE booking_ref = ? ORDER BY message_id DESC LIMIT 1");
        $fallback->execute([$notif['booking_ref']]);
        $matchedMsg = $fallback->fetch(PDO::FETCH_ASSOC);
    }

    $defaultNote = match ($req_decision) {
        'delivered'     => ($custom_note !== '' ? $custom_note : 'Your requested order/service has been delivered to your room.'),
        'on_the_way'    => ($custom_note !== '' ? $custom_note : 'Your requested order/service is now on the way to your room.'),
        'not_available' => ($custom_note !== '' ? $custom_note : 'Requested item/service is currently unavailable. You may reply with an alternative.'),
    };

    if ($matchedMsg) {
        $pdo->prepare("UPDATE guest_messages SET staff_status = ?, staff_note = ? WHERE message_id = ?")
            ->execute([$req_decision, $defaultNote, (int)$matchedMsg['message_id']]);
    }

    // Update staff_notifications action state
    $pdo->prepare("UPDATE staff_notifications SET is_read = 1, action_taken = ?, acknowledged_at = NOW() WHERE notif_id = ?")
        ->execute([$req_decision, $notif_id]);

    // Also notify Manager in Owner/Manager Messages so Manager sees Staff's update & note
    try {
        $staffName = $_SESSION['full_name'] ?? 'Front Desk Staff';
        $bRefLabel = $notif['booking_ref'] ?: 'N/A';
        $statusTxt = match ($req_decision) {
            'delivered'     => 'DELIVERED',
            'on_the_way'    => 'ON THE WAY',
            'not_available' => 'NOT AVAILABLE',
        };
        $pdo->prepare("
            INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
            VALUES (?, 'front_desk', 'manager', ?, ?, 0)
        ")->execute([
            $_SESSION['staff_id'],
            "Staff Update [{$statusTxt}] — Ref: {$bRefLabel}",
            "Staff {$staffName} marked guest request ({$bRefLabel}) as {$statusTxt}.\nStaff Note to Guest: \"{$defaultNote}\""
        ]);
    } catch (Throwable $ignore) {}

    logActivity($pdo, $_SESSION['staff_id'], $_SESSION['role'] ?? 'front_desk', "Marked guest request #{$notif_id} as {$req_decision}");

    $successMsg = match ($req_decision) {
        'delivered'     => 'Order marked as Delivered! Management and the Guest Dashboard have been updated.',
        'on_the_way'    => 'Request marked as On the Way. Click "Mark as Delivered" once delivered to the guest.',
        'not_available' => 'Request marked as Not Available. Management and the Guest Dashboard have been notified, and the guest may now reply.',
    };

    echo json_encode([
        'success' => true,
        'message' => $successMsg
    ]);
    exit;
}

/* =========================================================
   14. GUEST REPLY TO STAFF ("NOT AVAILABLE" / FOLLOW-UP)
========================================================= */
if ($action === 'guest_reply_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $guest_email = $_SESSION['guest_email'] ?? '';
    $message_id  = (int)($_POST['message_id'] ?? 0);
    $rawReplyText = $_POST['reply_text'] ?? '';
    $reply_text  = is_string($rawReplyText) ? trim($rawReplyText) : '';

    if (!$guest_email || $message_id <= 0 || $reply_text === '') {
        echo json_encode(['error' => 'Please enter your reply message.']);
        exit;
    }

    $origStmt = $pdo->prepare("SELECT * FROM guest_messages WHERE message_id = ? AND guest_email = ? LIMIT 1");
    $origStmt->execute([$message_id, $guest_email]);
    $orig = $origStmt->fetch(PDO::FETCH_ASSOC);

    if (!$orig) {
        echo json_encode(['error' => 'Original request not found.']);
        exit;
    }

    if (($orig['staff_status'] ?? '') !== 'not_available') {
        echo json_encode(['error' => 'Replies are only allowed when the requested item or service is marked as Not Available.']);
        exit;
    }

    if (stripos((string)($orig['subject'] ?? ''), 'filipino food order') !== false) {
        echo json_encode(['error' => 'Please choose replacement items from the Filipino Food Menu and send a new order.']);
        exit;
    }

    // Insert reply as a new guest message so Manager can also view & forward it
    $ins = $pdo->prepare("
        INSERT INTO guest_messages (booking_ref, guest_name, guest_email, subject, message, status)
        VALUES (?, ?, ?, ?, ?, 'unread')
    ");
    $ins->execute([
        $orig['booking_ref'],
        $orig['guest_name'],
        $orig['guest_email'],
        $orig['subject'] . ' (Guest Reply)',
        $reply_text
    ]);

    // Also route directly to Front Desk Staff Inbox for immediate action
    $pdo->prepare("
        INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
        VALUES ('front_desk', ?, ?, ?, 0)
    ")->execute([
        $orig['booking_ref'],
        "Guest Reply: {$orig['subject']}",
        "Guest {$orig['guest_name']} replied:\n{$reply_text}"
    ]);

// Lock the old reply input by marking as replied
    $pdo->prepare("UPDATE guest_messages SET staff_status = 'replied' WHERE message_id = ?")
        ->execute([$message_id]);

    echo json_encode([
        'success' => true,
        'message' => 'Your reply has been sent to Management and Front Desk Staff.'
    ]);
    exit;
}