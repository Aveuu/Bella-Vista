<?php
require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}
require '../config/db.php';
require '../config/activity_log.php';
require_once '../config/security_deposit.php';
ensureSecurityDepositSchema($pdo);

$today = date('Y-m-d');
$isPast2pm = ((int)date('H') >= 14);
$minCheckinDate = $isPast2pm ? date('Y-m-d', strtotime('+1 day')) : $today;
$defaultCheckoutDate = date('Y-m-d', strtotime($minCheckinDate . ' +1 day'));

// Load Official QR Settings for Check-Out Fine / Balance QR Settlement
$payment = [];
try {
    $pStmt = $pdo->query("SELECT * FROM payment_settings LIMIT 1");
    if ($pStmt) $payment = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$qr_path = (!empty($payment['qr_image_path']) && file_exists(__DIR__ . '/../' . $payment['qr_image_path']))
    ? '/bella_vista/' . $payment['qr_image_path']
    : 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' . urlencode('BELLA-VISTA-HOTEL|' . ($payment['account_number'] ?? '0917-888-2021'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mgr_action = $_POST['mgr_action'] ?? '';

    // 0. AJAX REAL-TIME ROOM AVAILABILITY CHECK FOR WALK-IN
    if ($mgr_action === 'check_walkin_rooms') {
        header('Content-Type: application/json');
        $ci = trim($_POST['check_in'] ?? '');
        $co = trim($_POST['check_out'] ?? '');

        if (!$ci || !$co || $co <= $ci) {
            echo json_encode(['success' => false, 'message' => 'Invalid check-in or check-out dates.']);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT room_id FROM rooms
            WHERE LOWER(COALESCE(status, 'available')) NOT IN ('maintenance', 'under_maintenance', 'major_repair', 'out_of_order')
              AND room_id NOT IN (
                SELECT room_id FROM bookings
                WHERE status IN ('pending_verification', 'confirmed', 'checked_in')
                  AND (check_in < ? AND check_out > ?)
            )
        ");
        $stmt->execute([$co, $ci]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        echo json_encode(['success' => true, 'available_room_ids' => $ids]);
        exit;
    }

    // 1. WALK-IN BOOKING (Enforcing Exact Extra Pax Rules)
    if ($mgr_action === 'create_walkin') {
        $room_id      = (int)($_POST['room_id'] ?? 0);
        $check_in     = $_POST['check_in'] ?? '';
        $check_out    = $_POST['check_out'] ?? '';
        $num_adults   = max(1, (int)($_POST['num_adults'] ?? 1));
        $num_children = max(0, (int)($_POST['num_children'] ?? 0));
        $num_guests   = $num_adults + $num_children;
        $guest_name   = trim(preg_replace('/[0-9]/', '', $_POST['guest_name'] ?? ''));
        $guest_email  = trim($_POST['guest_email'] ?? '') ?: 'walkin@bellavista.com';
        $guest_phone  = preg_replace('/\D/', '', $_POST['guest_phone'] ?? '');
        $pay_method   = trim($_POST['payment_method'] ?? 'Walk-In Cash');
        $auto_checkin = isset($_POST['auto_checkin']);

        if ($guest_name === '' || preg_match('/[0-9]/', $guest_name)) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("Guest Full Name must contain letters only (no numbers allowed)."));
            exit;
        }

        if ($guest_phone !== '' && !preg_match('/^09\d{9}$/', $guest_phone)) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("Mobile Number must be exactly 11 digits starting with 09 (e.g., 09171234567)."));
            exit;
        }

        if (!$room_id || $check_out <= $check_in || $check_in < $minCheckinDate || $guest_name === '') {
            $errMsg = ($check_in < $minCheckinDate && $isPast2pm)
                ? "Past 2:00 PM cutoff: Earliest walk-in check-in date is tomorrow (" . date('M d, Y', strtotime($minCheckinDate)) . ")."
                : "Please complete valid Walk-In guest details, room, and dates.";
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode($errMsg));
            exit;
        }

        $rStmt = $pdo->prepare("
            SELECT * FROM rooms
            WHERE room_id = ?
              AND LOWER(COALESCE(status, 'available')) NOT IN ('maintenance', 'under_maintenance', 'major_repair', 'out_of_order')
              AND room_id NOT IN (
                  SELECT room_id FROM bookings
                  WHERE status IN ('pending_verification', 'confirmed', 'checked_in')
                    AND (check_in < ? AND check_out > ?)
              )
        ");
        $rStmt->execute([$room_id, $check_out, $check_in]);
        $room = $rStmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            header("Location: /bella_vista/manager/dashboard.php?error=" . urlencode("Selected room is unavailable for those dates."));
            exit;
        }

        $nights    = max(1, (int)(new DateTime($check_in))->diff(new DateTime($check_out))->days);
        $typeLower = strtolower($room['room_type']);
        $baseCap   = 2;
        $maxCap    = 3;
        $extraRate = 1000.00;

        $maxExtra = 1; // Standard: base 2, max 3 (1 extra)
        if (str_contains($typeLower, 'family')) {
            $baseCap   = 5;
            $maxCap    = 5;
            $maxExtra  = 0;
            $extraRate = 0.00;
            if ($num_children > 0 || $num_adults > 5) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("{$room['room_code']} (Family Room) covers up to 5 pax fixed with no additional pax allowed."));
                exit;
            }
        } elseif (str_contains($typeLower, 'event') || str_contains($typeLower, 'hall')) {
            $baseCap   = 30;
            $maxCap    = 40;
            $maxExtra  = 10;
            $extraRate = 500.00;
        } elseif (str_contains($typeLower, 'vip')) {
            $baseCap   = 2;
            $maxCap    = 4;
            $maxExtra  = 2;
            $extraRate = 1500.00;
        }

        if ($num_adults > $baseCap) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("{$room['room_code']} allows a maximum of {$baseCap} base guests."));
            exit;
        }
        if ($num_children > $maxExtra) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("{$room['room_code']} allows a maximum of {$maxExtra} additional pax."));
            exit;
        }
        if ($num_guests > $maxCap) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelWalkin&error=" . urlencode("{$room['room_code']} allows a maximum of {$maxCap} total pax only."));
            exit;
        }

        $extra_pax_count = max(0, $num_guests - $baseCap);
        $extra_pax_fee   = ($extra_pax_count * $extraRate) * $nights;
        $grand_total     = ((float)$room['base_rate'] * $nights) + $extra_pax_fee;
        $downpayment     = $grand_total;
        $booking_ref     = 'BV-WI-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $init_status     = ($auto_checkin && $check_in === $today) ? 'checked_in' : 'confirmed';

        $ins = $pdo->prepare("
            INSERT INTO bookings (
                booking_ref, guest_name, guest_email, guest_phone, room_id,
                check_in, check_out, num_guests, num_adults, num_children,
                extra_pax_count, extra_pax_fee,
                arrival_time, grand_total, downpayment, payment_method, payment_ref_no,
                payment_verified, verified_at, status, booking_source, checked_in_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Walk-In Arrival', ?, ?, ?, ?, 1, NOW(), ?, 'walk_in', ?)
        ");
        $ins->execute([
            $booking_ref, $guest_name, $guest_email, $guest_phone, $room_id,
            $check_in, $check_out, $num_guests, $num_adults, $num_children,
            $extra_pax_count, $extra_pax_fee,
            $grand_total, $downpayment, $pay_method, 'WALKIN-' . time(),
            $init_status, $init_status === 'checked_in' ? date('Y-m-d H:i:s') : null
        ]);

        if ($init_status === 'checked_in') {
            $pdo->prepare("UPDATE rooms SET status = 'occupied', housekeeping_status = 'VD', housekeeping_notes = 'Occupied: Walk-In Checked In. Awaiting Staff VR before Check-Out.' WHERE room_id = ?")->execute([$room_id]);
        } else {
            $pdo->prepare("UPDATE rooms SET housekeeping_status = 'VR', housekeeping_notes = 'Booking Confirmed: Room blocked as VR / VCI.' WHERE room_id = ? AND status != 'occupied'")->execute([$room_id]);
        }

        logActivity($pdo, $_SESSION['staff_id'], 'manager', "Created Walk-In Booking {$booking_ref} for {$guest_name} ({$room['room_code']}, {$num_guests} pax)");
        header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Walk-In Booking {$booking_ref} ({$num_guests} pax • ₱" . number_format($grand_total, 2) . ") created and confirmed."));
        exit;
    }

    // 2. CANCEL BOOKING (3-Day Refund Policy Enforcement + Room Transfer)
    if ($mgr_action === 'cancel_booking') {
        $booking_id    = (int)($_POST['booking_id'] ?? 0);
        $cancel_reason = trim($_POST['cancel_reason'] ?? 'Guest requested room transfer / cancellation');
        $refund_amount = max(0, (float)($_POST['refund_amount'] ?? 0));
        $refund_status = $_POST['refund_status'] ?? 'refunded';

        $bStmt = $pdo->prepare("SELECT b.*, r.room_code FROM bookings b JOIN rooms r ON b.room_id = r.room_id WHERE b.booking_id = ?");
        $bStmt->execute([$booking_id]);
        $b = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($b && in_array($b['status'], ['pending_verification', 'confirmed', 'checked_in'], true)) {
            $daysPrior = (int)(new DateTime(date('Y-m-d')))->diff(new DateTime(date('Y-m-d', strtotime($b['check_in']))))->format('%r%a');
            $isRoomTransfer = stripos($cancel_reason, 'transfer') !== false;

            // Enforce 3-day rule strictly for standard cancellations (< 3 days prior = Non-Refundable ₱0.00)
            if (!$isRoomTransfer && $daysPrior < 3) {
                $refund_amount = 0.00;
                $refund_status = 'non_refundable';
                $cancel_reason .= " (< 3 days prior to check-in — Strictly Non-Refundable)";
            }

            $pdo->prepare("
                UPDATE bookings
                SET status = 'cancelled',
                    cancelled_at = NOW(),
                    cancel_reason = ?,
                    refund_amount = ?,
                    refund_status = ?
                WHERE booking_id = ?
            ")->execute([$cancel_reason, $refund_amount, $refund_status, $booking_id]);

            $pdo->prepare("UPDATE rooms SET status = 'available', housekeeping_status = 'VR' WHERE room_id = ?")->execute([$b['room_id']]);
            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Cancelled booking {$b['booking_ref']} (Refund: ₱" . number_format($refund_amount, 2) . " • {$refund_status}) — {$cancel_reason}");
            header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Booking {$b['booking_ref']} cancelled & room {$b['room_code']} released. Refund: ₱" . number_format($refund_amount, 2) . " ({$refund_status})."));
            exit;
        }
    }

    // 3. APPROVE CHECK-IN (Updates Room Status to Occupied Clean OC)
    if ($mgr_action === 'approve_checkin') {
        $booking_id = (int)($_POST['booking_id'] ?? 0);
        $bStmt = $pdo->prepare("SELECT b.*, r.room_code FROM bookings b JOIN rooms r ON b.room_id = r.room_id WHERE b.booking_id = ?");
        $bStmt->execute([$booking_id]);
        $b = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($b && $b['status'] === 'confirmed') {
            if ($b['security_deposit_status'] !== 'collected' || empty($b['security_deposit_collected_at'])) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckin&error=" . urlencode("Cannot Approve Check-In yet: Front Desk must collect and record the ₱" . number_format((float)$b['security_deposit_amount'], 2) . " security deposit first."));
                exit;
            }
            $remBal = max(0, (float)$b['grand_total'] - (float)$b['downpayment']);
            if ($remBal > 0) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckin&error=" . urlencode("Cannot Approve Check-In yet: Guest {$b['guest_name']} ({$b['booking_ref']}) still has a remaining balance of ₱" . number_format($remBal, 2) . ". Please click 'Confirm 100% Fully Paid' first."));
                exit;
            }
            if ($b['check_in'] < $today) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckin&error=" . urlencode("Cannot check in: Check-in date ({$b['check_in']}) has already passed."));
                exit;
            }
            $pdo->prepare("UPDATE bookings SET status = 'checked_in', checked_in_at = NOW() WHERE booking_id = ?")->execute([$booking_id]);
            $pdo->prepare("UPDATE rooms SET status = 'occupied', housekeeping_status = 'VD', housekeeping_notes = 'Occupied: Guest checked in. Awaiting Staff VR before Check-Out.' WHERE room_id = ?")->execute([$b['room_id']]);
            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Approved Check-In for {$b['booking_ref']} ({$b['room_code']} -> Occupied Clean OC)");
            header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Check-In approved for {$b['booking_ref']} • {$b['room_code']} updated to Occupied Clean (OC)."));
            exit;
        }
    }

    // 3B. CONFIRM 100% FULL PAYMENT AT CHECK-IN (Settles remaining 50% balance)
    if ($mgr_action === 'confirm_checkin_fullpaid') {
        $booking_id = (int)($_POST['booking_id'] ?? 0);
        $pay_method = trim($_POST['checkin_pay_method'] ?? 'Front Desk Cash / QR');
        $bStmt = $pdo->prepare("SELECT booking_ref, guest_name, grand_total FROM bookings WHERE booking_id = ?");
        $bStmt->execute([$booking_id]);
        $bk = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($bk) {
            $pdo->prepare("
                UPDATE bookings
                SET downpayment = grand_total,
                    payment_verified = 1,
                    verified_at = COALESCE(verified_at, NOW())
                WHERE booking_id = ?
            ")->execute([$booking_id]);

            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Confirmed 100% Full Payment at Check-In for {$bk['booking_ref']} ({$bk['guest_name']} - {$pay_method})");
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckin&msg=" . urlencode("100% Full Payment confirmed for {$bk['booking_ref']} ({$bk['guest_name']}). Remaining balance is now ₱0.00."));
            exit;
        }
    }

    // 4. MARK CHECK-OUT FINE / BALANCE AS PAID DIRECTLY
    if ($mgr_action === 'settle_checkout_qr_fine') {
        $booking_id = (int)($_POST['booking_id'] ?? 0);
        $bStmt = $pdo->prepare("
            SELECT booking_ref, guest_name, grand_total, downpayment, damage_fee, smoking_fine, fine_paid_amount, fine_payment_ref_no
            FROM bookings
            WHERE booking_id = ?
        ");
        $bStmt->execute([$booking_id]);
        $bk = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($bk) {
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM bookings")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('fine_paid_amount', $cols, true)) {
                    $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00");
                }
            } catch (Throwable $ignore) {}

            $totalFineNow  = (float)($bk['damage_fee'] ?? 0) + (float)($bk['smoking_fine'] ?? 0);
            $prevFinePaid  = max(0.0, (float)($bk['fine_paid_amount'] ?? 0));
            $nextFinePaid  = max($prevFinePaid, $totalFineNow);
            $stayBalance   = max(0.0, (float)($bk['grand_total'] ?? 0) - (float)($bk['downpayment'] ?? 0));
            $settledNowAmt = round(max(0.0, $nextFinePaid - $prevFinePaid) + $stayBalance, 2);
            $finalRef      = !empty($bk['fine_payment_ref_no']) ? $bk['fine_payment_ref_no'] : 'FINE-PAID-' . date('His');

            $pdo->prepare("
                UPDATE bookings
                SET downpayment = grand_total,
                    payment_verified = 1,
                    fine_paid_amount = ?,
                    fine_settled = 1,
                    fine_payment_ref_no = ?,
                    fine_paid_at = NOW()
                WHERE booking_id = ?
            ")->execute([$nextFinePaid, $finalRef, $booking_id]);

            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Settled ₱" . number_format($settledNowAmt, 2) . " fine/balance for {$bk['booking_ref']} ({$bk['guest_name']}); cumulative fine paid: ₱" . number_format($nextFinePaid, 2));
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&msg=" . urlencode("Settled ₱" . number_format($settledNowAmt, 2) . " for {$bk['booking_ref']} ({$bk['guest_name']}). Total fine paid to date: ₱" . number_format($nextFinePaid, 2) . "."));
            exit;
        }
    }

    // 4B. APPROVE STAFF-REPORTED DAMAGE FINE + NOTIFY FRONT DESK STAFF (REQUIRES PASSWORD)
    if ($mgr_action === 'approve_fine') {
        $booking_id   = (int)($_POST['booking_id'] ?? 0);
        $mgr_password = $_POST['mgr_password'] ?? '';

        $uStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1");
        $uStmt->execute([$_SESSION['staff_id']]);
        $mgrUser    = $uStmt->fetch(PDO::FETCH_ASSOC);
        $storedHash = $mgrUser['password_hash'] ?? ($mgrUser['password'] ?? '');
        $isValidPwd = ($mgr_password !== '' && $storedHash !== '')
            && (password_verify($mgr_password, $storedHash) || hash_equals($storedHash, $mgr_password));

        if (!$mgrUser || !$isValidPwd) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&error=" . urlencode("Incorrect Manager password. Action was cancelled."));
            exit;
        }

        $bStmt = $pdo->prepare("
            SELECT b.booking_ref, b.guest_name, b.damage_fee, b.smoking_fine, r.room_id, r.room_code
            FROM bookings b
            JOIN rooms r ON b.room_id = r.room_id
            WHERE b.booking_id = ?
        ");
        $bStmt->execute([$booking_id]);
        $bk = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($bk) {
            $rawFineTotal = (float)$bk['damage_fee'] + (float)$bk['smoking_fine'];
            if ($rawFineTotal > 5000.00) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&error=" . urlencode("Tier-2 Escalation Required: Fines above ₱5,000.00 (₱" . number_format($rawFineTotal, 2) . ") must be approved or waived directly by the Owner."));
                exit;
            }

            $approvedAmt = number_format($rawFineTotal, 2);

            try {
                $pdo->exec("ALTER TABLE bookings MODIFY COLUMN inspection_status VARCHAR(50) NOT NULL DEFAULT 'not_inspected'");
            } catch (Throwable $ignore) {}

            try {
                $cols = $pdo->query("SHOW COLUMNS FROM bookings")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('fine_paid_amount', $cols, true)) {
                    $pdo->exec("ALTER TABLE bookings ADD COLUMN fine_paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00");
                }
            } catch (Throwable $ignore) {}

            $prevPaidStmt = $pdo->prepare("SELECT COALESCE(fine_paid_amount, 0) FROM bookings WHERE booking_id = ?");
            $prevPaidStmt->execute([$booking_id]);
            $alreadyPaidFine = max(0.0, (float)$prevPaidStmt->fetchColumn());
            $stillUnpaidFine = max(0.0, $rawFineTotal - $alreadyPaidFine);
            $isSettledNow    = ($stillUnpaidFine <= 0.009) ? 1 : 0;

            $pdo->prepare("
                UPDATE bookings
                SET fine_approved = 1,
                    fine_settled = ?,
                    inspection_status = 'approved',
                    inspection_notes = CONCAT(COALESCE(inspection_notes, ''), ' [Manager Approved Damage Proof & Fine (Tier-1 <= ₱5,000): ₱{$approvedAmt}]')
                WHERE booking_id = ?
            ")->execute([$isSettledNow, $booking_id]);

            $pdo->prepare("
                UPDATE rooms
                SET housekeeping_notes = ?,
                    housekeeping_updated_at = NOW()
                WHERE room_id = ?
            ")->execute([
                "Manager APPROVED Damage/Violation Fine (₱{$approvedAmt}).",
                $bk['room_id']
            ]);

            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS staff_notifications (
                        notif_id INT AUTO_INCREMENT PRIMARY KEY,
                        target_role VARCHAR(50) NOT NULL DEFAULT 'front_desk',
                        booking_ref VARCHAR(60) NULL,
                        title VARCHAR(255) NOT NULL,
                        body TEXT NOT NULL,
                        action_taken VARCHAR(50) NULL,
                        is_read TINYINT(1) NOT NULL DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");

                $pdo->prepare("
                    INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                    VALUES ('front_desk', ?, ?, ?, 0)
                ")->execute([
                    $bk['booking_ref'],
                    "Damage Proof & Fine Approved: {$bk['room_code']}",
                    "Manager APPROVED the ₱{$approvedAmt} damage proof & fine for {$bk['guest_name']} ({$bk['booking_ref']} in {$bk['room_code']}). Added to guest check-out bill."
                ]);
            } catch (Throwable $ignore) {}
            
            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Approved ₱{$approvedAmt} damage proof & fine for {$bk['booking_ref']} ({$bk['guest_name']})");
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&msg=" . urlencode("Damage proof & ₱{$approvedAmt} fine for {$bk['booking_ref']} was APPROVED and added to the guest Check-Out bill."));
            exit;
        }
    }

    // 4C. REJECT / WAIVE STAFF-REPORTED DAMAGE FINE + NOTIFY FRONT DESK STAFF (REQUIRES PASSWORD)
    if ($mgr_action === 'reject_fine') {
        $booking_id   = (int)($_POST['booking_id'] ?? 0);
        $mgr_password = $_POST['mgr_password'] ?? '';

        $uStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1");
        $uStmt->execute([$_SESSION['staff_id']]);
        $mgrUser    = $uStmt->fetch(PDO::FETCH_ASSOC);
        $storedHash = $mgrUser['password_hash'] ?? ($mgrUser['password'] ?? '');
        $isValidPwd = ($mgr_password !== '' && $storedHash !== '')
            && (password_verify($mgr_password, $storedHash) || hash_equals($storedHash, $mgr_password));

        if (!$mgrUser || !$isValidPwd) {
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&error=" . urlencode("Incorrect Manager password. Damage fine rejection was cancelled."));
            exit;
        }
        $bStmt = $pdo->prepare("
            SELECT b.booking_ref, b.guest_name, b.damage_fee, b.smoking_fine, r.room_id, r.room_code
            FROM bookings b
            JOIN rooms r ON b.room_id = r.room_id
            WHERE b.booking_id = ?
        ");
        $bStmt->execute([$booking_id]);
        $bk = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($bk) {
            $rawFineTotal = (float)$bk['damage_fee'] + (float)$bk['smoking_fine'];
            if ($rawFineTotal > 5000.00) {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&error=" . urlencode("Tier-2 Escalation Required: High-value fines/waivers above ₱5,000.00 (₱" . number_format($rawFineTotal, 2) . ") can only be approved or waived by the Owner."));
                exit;
            }

            $waivedAmt = number_format($rawFineTotal, 2);

            // Siguraduhing tatanggapin ng inspection_status column ang 'rejected' (kung ENUM man ito sa DB)
            try {
                $pdo->exec("ALTER TABLE bookings MODIFY COLUMN inspection_status VARCHAR(50) NOT NULL DEFAULT 'not_inspected'");
            } catch (Throwable $ignore) {}

            // 1. I-clear ang fine at markahan bilang 'rejected' (panatilihin ang damage_proof_path para ma-view pa rin ng Staff)
            $pdo->prepare("
                UPDATE bookings
                SET damage_fee = 0.00,
                    smoking_fine = 0.00,
                    fine_approved = 0,
                    fine_settled = 1,
                    inspection_status = 'rejected',
                    policy_violated = NULL,
                    inspection_notes = CONCAT(COALESCE(inspection_notes, ''), ' [Manager Rejected Damage Report (Tier-1 <= ₱5,000): ₱{$waivedAmt}]')
                WHERE booking_id = ?
            ")->execute([$booking_id]);

            // 2. I-check muna kung may naka-check-in pa sa kwarto bago i-update ang rooms table
            $chkInStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE room_id = ? AND status = 'checked_in'");
            $chkInStmt->execute([$bk['room_id']]);
            $newRoomStatus = ((int)$chkInStmt->fetchColumn() > 0) ? 'occupied' : 'available';

            $pdo->prepare("
                UPDATE rooms
                SET status = ?,
                    housekeeping_status = 'VD',
                    housekeeping_notes = ?,
                    housekeeping_updated_at = NOW()
                WHERE room_id = ?
            ")->execute([
                $newRoomStatus,
                "Manager Rejected Damage/Violation Report (₱{$waivedAmt} waived). Room reverted to Vacant & Dirty (VD).",
                $bk['room_id']
            ]);

            // 3. I-cancel din kung may pending major_repair_requests na ginawa ng violation report
            try {
                $pdo->prepare("
                    UPDATE major_repair_requests
                    SET status = 'rejected',
                        manager_id = ?,
                        manager_notes = 'Damage/Violation fine rejected by Manager.',
                        manager_confirmed_at = NOW()
                    WHERE room_id = ? AND status = 'pending_manager'
                ")->execute([$_SESSION['staff_id'], $bk['room_id']]);
            } catch (Throwable $ignore) {}
            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Rejected pending major repair request(s) for {$bk['room_code']} due to rejected damage report");

            // 4. Siguraduhing existing ang staff_notifications table at mag-insert ng alert
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS staff_notifications (
                        notif_id INT AUTO_INCREMENT PRIMARY KEY,
                        target_role VARCHAR(50) NOT NULL DEFAULT 'front_desk',
                        booking_ref VARCHAR(60) NULL,
                        title VARCHAR(255) NOT NULL,
                        body TEXT NOT NULL,
                        action_taken VARCHAR(50) NULL,
                        is_read TINYINT(1) NOT NULL DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");

                $pdo->prepare("
                    INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                    VALUES ('front_desk', ?, ?, ?, 0)
                ")->execute([
                    $bk['booking_ref'],
                    "Damage Report Rejected by Manager: {$bk['room_code']}",
                    "Manager rejected the ₱{$waivedAmt} damage/violation report for {$bk['guest_name']} ({$bk['booking_ref']} in {$bk['room_code']}). No fine will be charged to the guest."
                ]);
            } catch (Throwable $ignore) {}

            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Rejected ₱{$waivedAmt} damage fine for {$bk['booking_ref']} ({$bk['guest_name']})");
            header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&msg=" . urlencode("Damage report & ₱{$waivedAmt} fine for {$bk['booking_ref']} was REJECTED. Front Desk Staff has been notified."));
            exit;
        }
    }

    // 5. APPROVE CHECK-OUT (Requires Staff to set Room Status to VD / Before Cleaning first)
    if ($mgr_action === 'approve_checkout') {
        $booking_id = (int)($_POST['booking_id'] ?? 0);
        $bStmt = $pdo->prepare("SELECT b.*, r.room_code, r.housekeeping_status FROM bookings b JOIN rooms r ON b.room_id = r.room_id WHERE b.booking_id = ?");
        $bStmt->execute([$booking_id]);
        $b = $bStmt->fetch(PDO::FETCH_ASSOC);

        if ($b && $b['status'] === 'checked_in') {
            $hkNow = strtoupper(trim($b['housekeeping_status'] ?? ''));
            if ($hkNow !== 'VR') {
                header("Location: /bella_vista/manager/dashboard.php?tab=panelCheckout&error=" . urlencode("Cannot Approve Check-Out yet: Staff must update {$b['room_code']} to 'After Inspection: Vacant and Ready (VR) / VCI' first."));
                exit;
            }
            $depositSettlement = calculateSecurityDepositCheckout($b);

            $pdo->prepare("
                UPDATE bookings
                SET status = 'checked_out',
                    downpayment = grand_total,
                    fine_paid_amount = ?,
                    fine_paid_at = CASE WHEN ? > 0 THEN NOW() ELSE fine_paid_at END,
                    fine_settled = ?,
                    security_deposit_deduction = ?,
                    security_deposit_refund_amount = ?,
                    security_deposit_status = ?,
                    security_deposit_settled_at = CASE WHEN ? = 'deducted' THEN NOW() ELSE NULL END,
                    checked_out_at = NOW()
                WHERE booking_id = ?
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
            $pdo->prepare("
                UPDATE rooms
                SET status = CASE WHEN LOWER(COALESCE(status, 'available')) = 'maintenance' THEN 'maintenance' ELSE 'available' END,
                    housekeeping_status = 'VR',
                    housekeeping_notes = 'After Inspection: Vacant and Ready (VR / VCI). Check-Out approved & room released.',
                    housekeeping_updated_at = NOW()
                WHERE room_id = ?
            ")->execute([$b['room_id']]);

            try {
                $pdo->prepare("
                    INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                    VALUES ('front_desk', ?, ?, ?, 0)
                ")->execute([
                    $b['booking_ref'],
                    "Check-Out Approved: {$b['room_code']} (VR / VCI)",
                    "Guest {$b['guest_name']} check-out approved for {$b['room_code']}. Room is now Vacant and Ready (VR / VCI) for the next guest."
                ]);
            } catch (Throwable $ignore) {}

            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Approved Check-Out for {$b['booking_ref']} ({$b['room_code']} -> Vacant and Ready VR/VCI)");
            $depositMessage = $depositSettlement['refund'] > 0
                ? " ₱" . number_format($depositSettlement['refund'], 2) . " security deposit refund is ready for Front Desk."
                : ($depositSettlement['status'] === 'deducted' ? " The security deposit was applied to approved charges." : '');
            header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Check-Out approved for {$b['booking_ref']}. Room {$b['room_code']} is now Vacant and Ready (VR / VCI)." . $depositMessage));
            exit;
        }
    }

// 6. MANAGER CONFIRMS STAFF MAJOR REPAIR REPORT -> FORWARDS TO OWNER FOR APPROVAL (REQUIRES PASSWORD)
    if ($mgr_action === 'confirm_major_repair_to_owner') {
        $repair_id     = (int)($_POST['repair_id'] ?? 0);
        $manager_notes = trim($_POST['manager_notes'] ?? 'Verified by Manager. Requesting Owner approval to place room Under Maintenance.');
        $mgr_password  = $_POST['mgr_password'] ?? '';

        $uStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1");
        $uStmt->execute([$_SESSION['staff_id']]);
        $mgrUser    = $uStmt->fetch(PDO::FETCH_ASSOC);
        $storedHash = $mgrUser['password_hash'] ?? ($mgrUser['password'] ?? '');
        $isValidPwd = ($mgr_password !== '' && $storedHash !== '')
            && (password_verify($mgr_password, $storedHash) || hash_equals($storedHash, $mgr_password));

        if (!$mgrUser || !$isValidPwd) {
            header("Location: /bella_vista/manager/dashboard.php?error=" . urlencode("Incorrect Manager password. Forwarding major repair to Owner was cancelled."));
            exit;
        }

        $repStmt = $pdo->prepare("
            SELECT m.*, COALESCE(r.room_code, '') AS room_code
            FROM major_repair_requests m
            LEFT JOIN rooms r ON m.room_id = r.room_id
            WHERE m.repair_id = ? AND m.status = 'pending_manager'
            LIMIT 1
        ");
        $repStmt->execute([$repair_id]);
        $rep = $repStmt->fetch(PDO::FETCH_ASSOC);

        if ($rep) {
            $roomLabel = $rep['room_code'] !== '' ? $rep['room_code'] : ('Room #' . (int)$rep['room_id']);
            $pdo->prepare("
                UPDATE major_repair_requests
                SET status = 'pending_owner',
                    manager_id = ?,
                    manager_notes = ?,
                    manager_confirmed_at = NOW()
                WHERE repair_id = ?
            ")->execute([$_SESSION['staff_id'], $manager_notes, $repair_id]);

            try {
                $pdo->prepare("
                    INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                    VALUES (?, 'manager', 'owner', ?, ?, 0)
                ")->execute([
                    $_SESSION['staff_id'],
                    "Major Repair Approval Needed: {$roomLabel}",
                    "Staff Report: {$rep['issue_description']} | Manager Note: {$manager_notes}. Please approve in Owner Dashboard to set {$roomLabel} to Under Maintenance."
                ]);
            } catch (Throwable $ignore) {}

            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Confirmed Major Repair #{$repair_id} ({$roomLabel}) and forwarded to Owner");
            header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Confirmed Major Repair for {$roomLabel} and forwarded to Owner for final approval."));
            exit;
        }
    }


    // 7. MARK MAJOR REPAIR AS RESOLVED (Re-opens Room for Booking)
    if ($mgr_action === 'resolve_major_repair') {
        $room_id   = (int)($_POST['room_id'] ?? 0);
        $repair_id = (int)($_POST['repair_id'] ?? 0);
        if ($room_id > 0) {
            $pdo->prepare("UPDATE rooms SET status = 'available', housekeeping_status = 'VR', housekeeping_notes = 'Maintenance Resolved: Vacant & Ready (VR).' WHERE room_id = ?")->execute([$room_id]);
            if ($repair_id > 0) {
                try {
                    $pdo->prepare("UPDATE major_repair_requests SET status = 'resolved', resolved_at = NOW() WHERE repair_id = ?")->execute([$repair_id]);
                } catch (Throwable $ignore) {}
            }
            logActivity($pdo, $_SESSION['staff_id'], 'manager', "Marked Major Repair resolved for Room ID #{$room_id}");
            header("Location: /bella_vista/manager/dashboard.php?msg=" . urlencode("Maintenance resolved. Room is now AVAILABLE for booking."));
            exit;
        }
    }
}

// Active Tracking Matrix Query (All Active Reservations)
$live_tracking_list = $pdo->query("
    SELECT b.*, r.room_code, r.room_type, r.housekeeping_status
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.status IN ('pending_verification', 'confirmed', 'checked_in', 'checked_out')
    ORDER BY FIELD(b.status, 'checked_in', 'confirmed', 'pending_verification', 'checked_out'), b.check_in ASC, b.booking_id DESC
    LIMIT 30
")->fetchAll(PDO::FETCH_ASSOC);

$pending = $pdo->query("
    SELECT b.*, r.room_code, r.room_type, u.id_front_path, u.id_back_path, u.birthday AS guest_dob
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    LEFT JOIN users u ON LOWER(u.email) = LOWER(b.guest_email) AND u.role = 'guest'
    WHERE b.status = 'pending_verification'
    ORDER BY b.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$checkin_queue = $pdo->query("
    SELECT b.*, r.room_code, r.room_type, u.id_front_path, u.id_back_path, u.birthday AS guest_dob
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    LEFT JOIN users u ON LOWER(u.email) = LOWER(b.guest_email) AND u.role = 'guest'
    WHERE b.status = 'confirmed' AND b.check_in >= CURDATE()
    ORDER BY b.check_in ASC
")->fetchAll(PDO::FETCH_ASSOC);

$due_checkin_alerts = array_values(array_filter(
    $checkin_queue,
    fn($row) => date('Y-m-d', strtotime($row['check_in'])) <= $today
));

$checkout_queue = $pdo->query("
    SELECT b.*, r.room_code, r.room_type, r.housekeeping_status FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.status = 'checked_in'
    ORDER BY b.check_out ASC
")->fetchAll(PDO::FETCH_ASSOC);

$due_checkout_alerts = array_values(array_filter(
    $checkout_queue,
    fn($row) => date('Y-m-d', strtotime($row['check_out'])) <= $today
));

$history_checked_in = $pdo->query("
    SELECT b.*, r.room_code FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.checked_in_at IS NOT NULL OR b.status = 'checked_in'
    ORDER BY COALESCE(b.checked_in_at, b.created_at) DESC
")->fetchAll(PDO::FETCH_ASSOC);

$history_checked_out = $pdo->query("
    SELECT b.*, r.room_code FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.status = 'checked_out'
       OR (b.status IN ('confirmed','checked_in') AND b.check_out < CURDATE())
    ORDER BY COALESCE(b.checked_out_at, b.check_out) DESC
")->fetchAll(PDO::FETCH_ASSOC);

$history_cancelled = $pdo->query("
    SELECT b.*, r.room_code FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.status = 'cancelled'
    ORDER BY COALESCE(b.cancelled_at, b.created_at) DESC
")->fetchAll(PDO::FETCH_ASSOC);

$available_rooms = $pdo->query("SELECT * FROM rooms ORDER BY room_id ASC")->fetchAll(PDO::FETCH_ASSOC);

$pendingManagerRepairs = [];
try {
    $pendingManagerRepairs = $pdo->query("
        SELECT m.*, COALESCE(r.room_code, CONCAT('Room #', m.room_id)) AS room_code
        FROM major_repair_requests m
        LEFT JOIN rooms r ON m.room_id = r.room_id
        WHERE m.status IN ('pending_manager', 'pending_owner', 'approved_maintenance')
          AND m.issue_description NOT LIKE 'Inspection Violation (%'
        ORDER BY FIELD(m.status, 'pending_manager', 'pending_owner', 'approved_maintenance'), m.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignore) {}

$mgrQrFineAlerts = [];
try {
    $snMgrStmt = $pdo->query("
        SELECT notif_id, booking_ref, title, body, created_at
        FROM staff_notifications
        WHERE target_role = 'manager' AND is_read = 0
        ORDER BY notif_id DESC
        LIMIT 20
    ");
    if ($snMgrStmt) {
        foreach ($snMgrStmt->fetchAll(PDO::FETCH_ASSOC) as $snRow) {
            $mgrQrFineAlerts[] = [
                'source'      => 'notif_' . (int)$snRow['notif_id'],
                'booking_ref' => $snRow['booking_ref'] ?? '',
                'title'       => $snRow['title'] ?? 'QR Fine / Balance Payment Submitted',
                'body'        => $snRow['body'] ?? '',
                'created_at'  => $snRow['created_at'] ?? ''
            ];
        }
    }
} catch (Throwable $ignore) {}

try {
    $omMgrStmt = $pdo->query("
        SELECT msg_id, subject, message, created_at
        FROM owner_manager_messages
        WHERE recipient_role = 'manager' AND is_read = 0
        ORDER BY msg_id DESC
        LIMIT 20
    ");
    if ($omMgrStmt) {
        foreach ($omMgrStmt->fetchAll(PDO::FETCH_ASSOC) as $omRow) {
            $subj = (string)($omRow['subject'] ?? '');
            $bodyTxt = (string)($omRow['message'] ?? '');
            if (stripos($subj, 'QR Fine/Balance Payment') !== false || stripos($bodyTxt, 'QR payment Ref') !== false) {
                preg_match('/\(([^)]+)\)/', $subj, $mRef);
                $mgrQrFineAlerts[] = [
                    'source'      => 'om_' . (int)$omRow['msg_id'],
                    'booking_ref' => $mRef[1] ?? '',
                    'title'       => $subj,
                    'body'        => $bodyTxt,
                    'created_at'  => $omRow['created_at'] ?? ''
                ];
            }
        }
    }
} catch (Throwable $ignore) {}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manager Command Dashboard | Bella Vista Hotel & Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    /* ==========================================================================
       MANAGER PORTAL DISTINCT PALETTE:
       Deep Burgundy / Merlot Wine (#4D1C35) + Rose-Gold Champagne (#C88A7B)
       Distinct from Index (Royal Violet), Staff (Teal-Slate), and Owner (Obsidian-Gold)
    ========================================================================== */
    :root {
      --bg-primary: #FBF7F8;
      --bg-secondary: #F4E9EC;
      --bg-card: #FFFFFF;
      --text-primary: #241319;
      --text-secondary: #583F48;
      --text-muted: #846A73;
      --accent-primary: #6E2543;
      --accent-secondary: #9E4764;
      --accent-gold: #B07B56;
      --border-subtle: rgba(110, 37, 67, 0.16);
      --nav-bg: rgba(46, 13, 27, 0.96);
    }
    [data-theme="dark"] {
      --bg-primary: #1B0911;
      --bg-secondary: #280F1B;
      --bg-card: #2E1220;
      --text-primary: #FAF2F4;
      --text-secondary: #E3C9D1;
      --text-muted: #B6929E;
      --accent-primary: #E5A0B6;
      --accent-secondary: #C87993;
      --accent-gold: #E2B488;
      --border-subtle: rgba(229, 160, 182, 0.20);
      --nav-bg: rgba(24, 7, 15, 0.97);
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 15px;
      line-height: 1.6;
      letter-spacing: 0.01em;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.35s ease, color 0.35s ease;
    }
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
      letter-spacing: 0.01em;
    }

    /* Enforce readable, uniform typography inside Manager workspace */
    .mgr-workspace table th {
      font-size: 0.78rem;
      letter-spacing: 0.08em;
      font-weight: 700;
    }
    .mgr-workspace table td {
      font-size: 0.9rem;
      line-height: 1.5;
      vertical-align: top;
    }
    .mgr-workspace input,
    .mgr-workspace select,
    .mgr-workspace textarea {
      font-size: 0.92rem;
    }

    .luxury-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: background-color 0.35s ease, border-color 0.35s ease;
    }
    .mgr-header-gradient {
      background: linear-gradient(125deg, #2B0B19 0%, #521831 55%, #752748 100%);
    }
    .mgr-table-head {
      background: linear-gradient(90deg, #330D1E 0%, #591B36 55%, #752748 100%);
    }
    .mgr-active-pill {
      background: linear-gradient(90deg, #591B36 0%, #7D2A4E 100%);
      color: #FFFFFF;
      box-shadow: 0 8px 20px -6px rgba(89, 27, 54, 0.45);
    }
    .mgr-cta-rose {
      background: linear-gradient(90deg, #E5A0B6 0%, #E2B488 100%);
      color: #260A16;
    }
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col mgr-workspace">

  <!-- Unified Manager Navigation -->
  <?php include __DIR__ . '/_nav.php'; ?>

  <!-- Editorial Manager Header Strip (Distinct Burgundy & Rose-Gold Palette) -->
  <header class="mgr-header-gradient text-white border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div>
        <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E2B488] font-bold mb-1.5">
          <span class="w-2 h-2 rounded-full bg-[#E5A0B6]"></span>
          Resort Operations
        </div>
        <h1 class="text-4xl md:text-5xl font-bold leading-tight">
          Manager <span class="italic font-medium text-[#E2B488]">Command</span> Dashboard
        </h1>
        <p class="text-sm text-white/85 mt-1.5 max-w-2xl">
          Bookings, arrivals, payments, and staff updates.
        </p>
      </div>

      <!-- Role Distinction Legend Pill -->
      <div class="shrink-0 px-4 py-2.5 rounded-2xl bg-white/10 border border-white/15 text-xs text-white/90 space-y-0.5">
        <span class="block uppercase tracking-[0.2em] text-[#E2B488] font-bold">Active Role Portal</span>
        <span class="font-semibold">Manager Workspace</span>
      </div>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex-1">
    <?php $msg = trim($_GET['msg'] ?? ''); $err = trim($_GET['error'] ?? ''); ?>
    <?php if ($msg || $err): ?>
      <?php
        $isRejectedAlert = stripos($msg, 'REJECTED') !== false;
        $isApprovedAlert = stripos($msg, 'APPROVED') !== false;
      ?>
      <div id="mgrResultModal" class="fixed inset-0 z-[160] bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="relative w-full max-w-md bg-[#280F1B] text-white border-2 <?= $err || $isRejectedAlert ? 'border-rose-400' : 'border-emerald-400' ?> rounded-3xl shadow-2xl overflow-hidden text-center p-7 space-y-4">
          <div class="w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl font-extrabold <?= $err || $isRejectedAlert ? 'bg-rose-500/20 text-rose-300 border border-rose-400/50' : 'bg-emerald-500/20 text-emerald-300 border border-emerald-400/50' ?>">
            <?= $err || $isRejectedAlert ? '✕' : '✓' ?>
          </div>
          <span class="block text-xs uppercase tracking-[0.22em] font-bold <?= $err || $isRejectedAlert ? 'text-rose-300' : 'text-emerald-300' ?>">
            <?= $err ? 'Action Notice' : ($isRejectedAlert ? 'Proof of Damage Rejected' : ($isApprovedAlert ? 'Proof of Damage Approved' : 'Confirmation')) ?>
          </span>
          <h3 class="font-serif text-2xl font-bold text-[#E2B488]">
            <?= $err ? 'Unable to Complete Action' : ($isRejectedAlert ? 'Damage Report & Fine Rejected' : ($isApprovedAlert ? 'Damage Report & Fine Approved' : 'Action Confirmed')) ?>
          </h3>
          <p class="text-sm text-white/90 leading-relaxed">
            <?= htmlspecialchars($msg ?: $err) ?>
          </p>
          <div class="pt-2">
            <button type="button" onclick="document.getElementById('mgrResultModal').remove();"
                    class="mgr-cta-rose px-8 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow">
              OK, Got It
            </button>
          </div>
        </div>
      </div>
      <script>
        (function () {
          const u = new URL(window.location.href);
          u.searchParams.delete('msg');
          u.searchParams.delete('error');
          window.history.replaceState({}, '', u);
        })();
      </script>
    <?php endif; ?>

    <!-- STAFF MAJOR REPAIR REPORTS (MANAGER CONFIRMATION -> FORWARD TO OWNER) -->
    <?php if (!empty($pendingManagerRepairs)): ?>
      <div class="mb-6 luxury-card rounded-3xl border-2 border-amber-500/50 p-5 shadow-lg space-y-3">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase tracking-[0.22em] text-amber-500 font-extrabold">Major Repair Reports</span>
          <span class="px-3 py-0.5 rounded-full text-xs font-bold bg-amber-500/20 text-amber-500"><?= count($pendingManagerRepairs) ?> Report(s)</span>
        </div>


        <div class="space-y-2.5">
          <?php foreach ($pendingManagerRepairs as $rep): ?>
            <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-col lg:flex-row lg:items-center justify-between gap-3">
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <span style="color: var(--accent-primary);" class="font-mono font-bold text-base"><?= htmlspecialchars($rep['room_code']) ?></span>
                  <?php if ($rep['status'] === 'pending_manager'): ?>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase bg-amber-400 text-[#260A16]">Needs Manager Confirmation</span>
                  <?php elseif ($rep['status'] === 'pending_owner'): ?>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase bg-sky-500/20 text-sky-400">Awaiting Owner</span>
                  <?php else: ?>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase bg-rose-600 text-white">Approved &bull; Maintenance</span>
                  <?php endif; ?>
                </div>
                <p class="text-xs mt-1"><strong>Staff Report:</strong> <?= htmlspecialchars($rep['issue_description']) ?></p>
                <p style="color: var(--text-muted);" class="text-[11px] mt-0.5">Reported by <?= htmlspecialchars($rep['reported_by_name'] ?? 'Staff') ?> &bull; <?= htmlspecialchars($rep['created_at']) ?></p>
              </div>

              <?php if ($rep['status'] === 'pending_manager'): ?>
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                  <input type="text" id="repNote_<?= (int)$rep['repair_id'] ?>" placeholder="Manager verification note..."
                         style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                         class="border rounded-xl px-3 py-2 text-xs">
                  <button type="button"
                          onclick="openForwardRepairModal(<?= (int)$rep['repair_id'] ?>, '<?= htmlspecialchars($rep['room_code'], ENT_QUOTES) ?>')"
                          class="mgr-cta-rose font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider shadow whitespace-nowrap">
                    Confirm &amp; Forward to Owner
                  </button>
                </div>

              <?php elseif ($rep['status'] === 'approved_maintenance'): ?>
                <form method="POST">
                  <input type="hidden" name="mgr_action" value="resolve_major_repair">
                  <input type="hidden" name="room_id" value="<?= (int)$rep['room_id'] ?>">
                  <input type="hidden" name="repair_id" value="<?= (int)$rep['repair_id'] ?>">
                  <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider shadow whitespace-nowrap">
                    Mark Repair Done (Re-open Room)
                  </button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if (!empty($mgrQrFineAlerts)): ?>
      <div class="mb-6 luxury-card rounded-3xl border-2 border-emerald-500/60 p-5 shadow-xl space-y-3">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase tracking-[0.22em] text-emerald-500 font-extrabold">Guest QR Payments</span>
          <span class="px-3 py-0.5 rounded-full text-xs font-bold bg-emerald-500/20 text-emerald-500"><?= count($mgrQrFineAlerts) ?> Alert(s)</span>
        </div>
        <div class="space-y-2.5">
          <?php foreach ($mgrQrFineAlerts as $qfa): ?>
            <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-col lg:flex-row lg:items-center justify-between gap-3">
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <span style="color: var(--accent-primary);" class="font-bold text-sm"><?= htmlspecialchars($qfa['title']) ?></span>
                  <?php if (!empty($qfa['booking_ref'])): ?>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-mono font-bold bg-[#591B36] text-white"><?= htmlspecialchars($qfa['booking_ref']) ?></span>
                  <?php endif; ?>
                </div>
                <p class="text-xs mt-1"><?= htmlspecialchars($qfa['body']) ?></p>
                <p style="color: var(--text-muted);" class="text-[11px] mt-0.5"><?= htmlspecialchars($qfa['created_at']) ?></p>
              </div>
              <div class="flex flex-wrap gap-2">
                <button type="button" onclick="openMgrPanel('panelCheckout')"
                        class="mgr-cta-rose font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider shadow whitespace-nowrap">
                  Review in Check-Out Panel
                </button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- LIVE TIME FOR CHECK-OUT MANAGER ALERT BANNER -->
    <?php if (!empty($due_checkout_alerts)): ?>
      <div class="mb-6 p-5 rounded-3xl border-2 border-[#E2B488]/70 mgr-header-gradient text-white shadow-xl flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div class="space-y-1">
          <div class="inline-flex items-center gap-2 text-xs uppercase tracking-[0.22em] text-[#E2B488] font-bold">
            <span class="w-2.5 h-2.5 rounded-full bg-amber-400 animate-ping"></span>
            Time for Check-Out Alert (<?= count($due_checkout_alerts) ?> Due Today / Overdue)
          </div>
          <h3 class="font-serif text-2xl font-bold">
            Check-outs Due Today
          </h3>
          <p class="text-sm text-white/85">
            Notify housekeeping before marking rooms dirty.
          </p>
        </div>
        <div class="flex flex-wrap gap-2.5">
          <?php foreach ($due_checkout_alerts as $dca): ?>
            <button type="button"
                    data-notify-ref="<?= htmlspecialchars($dca['booking_ref'], ENT_QUOTES) ?>"
                    onclick="openNotifyStaffModal(
                      '<?= htmlspecialchars($dca['booking_ref'], ENT_QUOTES) ?>',
                      '<?= htmlspecialchars($dca['guest_name'], ENT_QUOTES) ?>',
                      '<?= htmlspecialchars($dca['room_code'], ENT_QUOTES) ?>',
                      'due_checkout'
                    )"
                    class="mgr-cta-rose font-bold px-4 py-2.5 rounded-full text-xs uppercase tracking-wider shadow hover:opacity-95 transition">
              Notify Staff: <?= htmlspecialchars($dca['room_code']) ?> (<?= htmlspecialchars($dca['guest_name']) ?>)
            </button>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- SIDEBAR NAVIGATION & ACTIVE WORKSPACE PANEL -->
    <div class="grid lg:grid-cols-12 gap-6 items-start">

      <!-- Left Sidebar Options (Clean Monochrome SVG Icons, Zero Emojis) -->
      <aside class="lg:col-span-3 luxury-card rounded-3xl shadow-xl p-4 space-y-2 sticky top-24">
        <p style="color: var(--text-muted);" class="px-3 pt-1 pb-1.5 text-xs font-bold uppercase tracking-[0.2em]">Operations</p>

        <button type="button" onclick="openMgrPanel('panelApprovals')" id="tabBtn-panelApprovals"
                class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition mgr-active-pill">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            Approve Booking
          </span>
          <span class="px-2.5 py-0.5 rounded-full bg-amber-400 text-[#260A16] text-xs font-bold"><?= count($pending) ?></span>
        </button>

        <button type="button" onclick="openMgrPanel('panelLiveTracking')" id="tabBtn-panelLiveTracking"
                class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            Live Tracking Table
          </span>
          <span style="background-color: var(--bg-secondary); color: var(--accent-primary);" class="px-2.5 py-0.5 rounded-full text-xs font-bold"><?= count($live_tracking_list) ?></span>
        </button>

        <button type="button" onclick="openMgrPanel('panelWalkin')" id="tabBtn-panelWalkin"
                class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
            Walk-In Booking
          </span>
        </button>

        <button type="button" onclick="openMgrPanel('panelCheckin')" id="tabBtn-panelCheckin"
                class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
            Check-In Panel
          </span>
          <span class="px-2.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-xs font-bold"><?= count($checkin_queue) ?></span>
        </button>

        <button type="button" onclick="openMgrPanel('panelCheckout')" id="tabBtn-panelCheckout"
                class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
            Check-Out &amp; Room Check
          </span>
          <span class="px-2.5 py-0.5 rounded-full bg-sky-500/20 text-sky-600 dark:text-sky-400 text-xs font-bold"><?= count($checkout_queue) ?></span>
        </button>

        <div style="border-color: var(--border-subtle);" class="pt-3 mt-2 border-t space-y-1.5">
          <p style="color: var(--text-muted);" class="px-3 pb-1 text-xs font-bold uppercase tracking-[0.2em]">Sorted History</p>

          <button type="button" onclick="openMgrPanel('panelHistCheckin')" id="tabBtn-panelHistCheckin"
                  class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"/></svg>
              Checked-In History
            </span>
            <span class="text-xs font-bold opacity-80"><?= count($history_checked_in) ?></span>
          </button>

          <button type="button" onclick="openMgrPanel('panelHistCheckout')" id="tabBtn-panelHistCheckout"
                  class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
              Checked-Out History
            </span>
            <span class="text-xs font-bold opacity-80"><?= count($history_checked_out) ?></span>
          </button>

          <button type="button" onclick="openMgrPanel('panelHistCancelled')" id="tabBtn-panelHistCancelled"
                  class="mgr-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              Cancellation &amp; Refund
            </span>
            <span class="text-xs font-bold opacity-80"><?= count($history_cancelled) ?></span>
          </button>
        </div>
      </aside>

      <!-- Right Content Area -->
      <div class="lg:col-span-9 space-y-6">

        <!-- 1. APPROVE BOOKINGS -->
        <section id="panelApprovals" class="mgr-panel luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap justify-between items-center gap-3">
            <div>
              <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Payment Verification</span>
              <h2 class="text-3xl font-bold mt-0.5">Approve Online Bookings</h2>
            </div>
            <span class="px-4 py-1.5 rounded-full text-xs font-bold bg-amber-500/20 text-amber-600 dark:text-amber-400"><?= count($pending) ?> Pending</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr>
                  <th class="p-4">Ref</th>
                  <th class="p-4">Guest &amp; Pax Count</th>
                  <th class="p-4">Room &amp; Dates</th>
                  <th class="p-4">Total &amp; Downpayment</th>
                  <th class="p-4">Proof</th>
                  <th class="p-4">Action</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($pending)): ?>
                  <tr><td colspan="6" style="color: var(--text-muted);" class="p-8 text-center text-sm">No pending bookings awaiting approval.</td></tr>
                <?php else: ?>
                  <?php foreach ($pending as $p): ?>
                    <?php
                      $pGuests   = max(1, (int)($p['num_guests'] ?? 1));
                      $pExtraPax = (int)($p['extra_pax_count'] ?? 0);
                      $pExtraFee = (float)($p['extra_pax_fee'] ?? 0);
                    ?>
                    <tr>
                      <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold"><?= htmlspecialchars($p['booking_ref']) ?></td>
                      <td class="p-4">
                        <div class="font-bold"><?= htmlspecialchars($p['guest_name']) ?></div>
                        <div style="color: var(--text-secondary);" class="text-xs"><?= htmlspecialchars($p['guest_email']) ?></div>
                        <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold bg-[#591B36] text-white">
                          <?= $pGuests ?> Guest(s) <?= $pExtraPax > 0 ? "(+{$pExtraPax} Extra Pax)" : '' ?>
                        </span>
                        <?php if (!empty($p['id_front_path'])): ?>
                          <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                            <span class="px-2.5 py-0.5 rounded bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 font-bold">Verified ID</span>
                            <a href="/bella_vista/<?= htmlspecialchars($p['id_front_path']) ?>" target="_blank" style="color: var(--accent-primary);" class="underline font-bold">ID Front</a>
                            <?php if (!empty($p['id_back_path'])): ?>
                              &bull; <a href="/bella_vista/<?= htmlspecialchars($p['id_back_path']) ?>" target="_blank" style="color: var(--accent-primary);" class="underline font-bold">ID Back</a>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="p-4">
                        <strong><?= htmlspecialchars($p['room_code']) ?></strong>
                        <div style="color: var(--text-secondary);" class="text-xs mt-0.5"><?= $p['check_in'] ?> &rarr; <?= $p['check_out'] ?></div>
                      </td>
                      <td class="p-4">
                        <div style="color: var(--accent-gold);" class="font-bold text-base">Total: ₱<?= number_format((float)$p['grand_total'], 2) ?></div>
                        <?php if ($pExtraPax > 0): ?>
                          <div class="text-amber-600 dark:text-amber-400 text-xs font-semibold">+₱<?= number_format($pExtraFee, 2) ?> extra pax fee</div>
                        <?php endif; ?>
                        <div class="font-semibold text-emerald-600 dark:text-emerald-400 text-xs mt-0.5">Downpayment: ₱<?= number_format((float)$p['downpayment'], 2) ?></div>
                      </td>
                      <td class="p-4">
                        <div class="font-mono font-bold text-xs"><?= htmlspecialchars($p['payment_ref_no']) ?></div>
                        <?php if (!empty($p['payment_proof_path'])): ?>
                          <a href="/bella_vista/<?= htmlspecialchars($p['payment_proof_path']) ?>" target="_blank" style="color: var(--accent-primary);" class="underline font-bold text-xs mt-1 inline-block">View Receipt</a>
                        <?php endif; ?>
                      </td>
                      <td class="p-4 flex flex-wrap gap-2">
                        <form method="POST" action="/bella_vista/manager/verify_payment.php">
                          <input type="hidden" name="booking_id" value="<?= $p['booking_id'] ?>">
                          <input type="hidden" name="decision" value="approve">
                          <button class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider">Approve</button>
                        </form>
                        <button type="button" onclick="openCancelModal(<?= $p['booking_id'] ?>, '<?= htmlspecialchars($p['booking_ref'], ENT_QUOTES) ?>', <?= (float)$p['downpayment'] ?>, '<?= htmlspecialchars($p['check_in'], ENT_QUOTES) ?>')"
                                class="bg-rose-600 hover:bg-rose-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider">Cancel</button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 1B. LIVE TRACKING STATUS TABLE (SYNCED WITH GUEST DASHBOARD) -->
        <section id="panelLiveTracking" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap justify-between items-center gap-2">
            <div>
              <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Front Desk Updates &bull; Guest Portal Synced</span>
              <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Live Reservations</h2>
            </div>
            <span style="background-color: var(--bg-secondary); color: var(--accent-primary);" class="px-4 py-1.5 rounded-full text-xs font-bold"><?= count($live_tracking_list) ?> Tracked</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr>
                  <th class="p-4">Booking &amp; Guest Count</th>
                  <th class="p-4">Tracking Stage</th>
                  <th class="p-4">Reservation Status</th>
                  <th class="p-4">Corresponding Room Status</th>
                  <th class="p-4">Key Action</th>
                  <th class="p-4">Notify Staff</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php foreach ($live_tracking_list as $tb): ?>
                  <?php
                    $st = $tb['status'];
                    $hk = $tb['housekeeping_status'] ?? 'VR';
                    $numG = max(1, (int)($tb['num_guests'] ?? 1));
                    if ($st === 'pending_verification') {
                        $stageLabel = 'Pending';
                        $stageBadge = 'bg-amber-500/20 text-amber-600 dark:text-amber-400';
                        $resStatus  = 'Tentative / Pending';
                        $roomStat   = 'Any (Inventory Hold)';
                        $keyAction  = 'Awaiting payment or approval; room held.';
                    } elseif ($st === 'confirmed') {
                        $stageLabel = 'Booking Confirmed';
                        $stageBadge = 'bg-emerald-500/20 text-emerald-600 dark:text-emerald-400';
                        $resStatus  = 'Confirmed / Reserved';
                        $roomStat   = in_array($hk, ['VR', 'VC']) ? 'VR / VCI' : $hk;
                        $keyAction  = 'Verified; room held.';
                    } elseif ($st === 'checked_in') {
                        $isDueOutToday = date('Y-m-d', strtotime($tb['check_out'])) <= $today;
                        if ($isDueOutToday) {
                            $stageLabel = 'Time for Check-Out';
                            $stageBadge = 'bg-amber-500/20 text-amber-600 dark:text-amber-400';
                            $resStatus  = 'Checked In &bull; Due Out Today';
                            $roomStat   = 'Occupied (OC) &rarr; Pending VD';
                            $keyAction  = 'Check-out due; inspect and mark room dirty.';
                        } else {
                            $stageLabel = 'Checked-In (In-House)';
                            $stageBadge = 'bg-sky-500/20 text-sky-600 dark:text-sky-400';
                            $resStatus  = 'Checked In / Active Stay';
                            $roomStat   = 'Occupied Clean (OC)';
                            $keyAction  = 'Guest is in-house.';
                        }
                    } else {
                        $stageLabel = 'Time for Check-Out';
                        $stageBadge = 'bg-rose-500/20 text-rose-600 dark:text-rose-300';
                        $resStatus  = 'Due Out &rarr; Checked Out';
                        $roomStat   = 'OC / OD &rarr; Vacant Dirty (VD)';
                        $keyAction  = 'Settle bill, collect keys, and alert housekeeping.';
                    }
                  ?>
                  <tr>
                    <td class="p-4">
                      <span style="color: var(--accent-primary);" class="font-mono font-bold block"><?= htmlspecialchars($tb['booking_ref']) ?></span>
                      <span class="font-semibold text-xs block mt-0.5"><?= htmlspecialchars($tb['guest_name']) ?> &bull; <?= $numG ?> Guest(s) &bull; <?= htmlspecialchars($tb['room_code']) ?></span>
                    </td>
                    <td class="p-4"><span class="px-3 py-1 rounded-full text-xs font-bold uppercase <?= $stageBadge ?>"><?= htmlspecialchars($stageLabel) ?></span></td>
                    <td class="p-4 font-bold text-xs"><?= $resStatus ?></td>
                    <td class="p-4 font-mono font-bold text-xs"><?= $roomStat ?></td>
                    <?php
                      $presetStage = ($st === 'checked_in' && date('Y-m-d', strtotime($tb['check_out'])) <= $today)
                        ? 'due_checkout'
                        : (($st === 'checked_in') ? 'checked_in' : (($st === 'checked_out') ? 'checked_out' : 'confirmed'));
                    ?>
                    <td style="color: var(--text-secondary);" class="p-4 text-xs max-w-sm"><?= htmlspecialchars($keyAction) ?></td>
                    <td class="p-4">
                      <button type="button"
                              data-notify-ref="<?= htmlspecialchars($tb['booking_ref'], ENT_QUOTES) ?>"
                              onclick="openNotifyStaffModal(
                                '<?= htmlspecialchars($tb['booking_ref'], ENT_QUOTES) ?>',
                                '<?= htmlspecialchars($tb['guest_name'], ENT_QUOTES) ?>',
                                '<?= htmlspecialchars($tb['room_code'], ENT_QUOTES) ?>',
                                '<?= $presetStage ?>'
                              )"
                              class="bg-[#591B36] hover:bg-[#3B1023] text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow whitespace-nowrap">
                        Notify Staff
                      </button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 2. WALK-IN BOOKING -->
        <section id="panelWalkin" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b">
            <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Direct Reception</span>
            <h2 class="text-3xl font-bold mt-0.5">Create Walk-In Booking</h2>
            <p style="color: var(--text-secondary);" class="text-sm mt-1">Standard: 2 pax +₱1,000 (max 3) &bull; VIP: 2 +₱1,500 (max 4) &bull; Family: 5 &bull; Hall: 30 +₱500 (max 40).</p>
          </div>

          <?php if ($isPast2pm): ?>
            <div class="mx-6 mt-5 p-3.5 rounded-2xl bg-amber-500/15 border border-amber-500/40 text-xs text-amber-700 dark:text-amber-300 font-semibold">
              <strong>Past 2:00 PM Cutoff:</strong> Same-day walk-in check-in is closed. Earliest available check-in date is tomorrow (<strong><?= date('M d, Y', strtotime($minCheckinDate)) ?></strong>).
            </div>
          <?php endif; ?>

          <form method="POST" onsubmit="return validateWalkinForm()" class="p-6 grid md:grid-cols-2 gap-5">
            <input type="hidden" name="mgr_action" value="create_walkin">
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Guest Full Name *</label>
              <input type="text" name="guest_name" id="wi_guest_name" required placeholder="Juan Dela Cruz"
                     oninput="sanitizeWalkinName(this)"
                     style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
              <p class="text-[11px] opacity-70 mt-1">Letters only.</p>
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Guest Email (Optional)</label>
              <input type="email" name="guest_email" placeholder="guest@email.com" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Mobile Number</label>
              <input type="tel" name="guest_phone" id="wi_guest_phone" maxlength="11" inputmode="numeric"
                     placeholder="09170000000"
                     onfocus="initWalkinPhone(this)"
                     oninput="sanitizeWalkinPhone(this)"
                     style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5 font-mono">
              <p class="text-[11px] opacity-70 mt-1">11 digits, starting with 09.</p>
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Select Available Room *</label>
              <select name="room_id" id="wi_room_id" required onchange="onWalkinRoomChange()" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
                <option value="">-- Choose Available Room --</option>
                <?php foreach ($available_rooms as $ar): ?>
                  <?php
                    $rtLower = strtolower($ar['room_type']);
                    $catKey  = str_contains($rtLower, 'family') ? 'family'
                             : ((str_contains($rtLower, 'event') || str_contains($rtLower, 'hall')) ? 'hall'
                             : (str_contains($rtLower, 'vip') ? 'vip' : 'standard'));
                    $baseLbl = htmlspecialchars($ar['room_code']) . ' — ' . htmlspecialchars($ar['room_type']) . ' (₱' . number_format((float)$ar['base_rate'], 0) . '/night, Max ' . (int)$ar['max_capacity'] . ' pax)';
                  ?>
                  <option value="<?= (int)$ar['room_id'] ?>"
                          data-type="<?= $catKey ?>"
                          data-rate="<?= (float)$ar['base_rate'] ?>"
                          data-label="<?= $baseLbl ?>">
                    <?= $baseLbl ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p id="wi_room_avail_status" class="text-xs text-slate-500 mt-1">Checking room availability for selected dates...</p>
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Check-In Date *</label>
              <input type="date" name="check_in" id="wi_checkin" min="<?= $minCheckinDate ?>" value="<?= $minCheckinDate ?>" required
                     onchange="onWalkinDateChange()"
                     style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Check-Out Date *</label>
              <input type="date" name="check_out" id="wi_checkout" min="<?= $defaultCheckoutDate ?>" value="<?= $defaultCheckoutDate ?>" required
                     onchange="loadWalkinAvailableRooms()"
                     style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Base Guests / Additional Pax</label>
              <div class="grid grid-cols-2 gap-2.5">
                <div>
                  <span class="block text-[11px] opacity-75 mb-1">Base Guests *</span>
                  <input type="number" name="num_adults" id="wi_guests" min="1" max="30" value="2" required
                         oninput="enforceWalkinPaxRules(false)"
                         style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-3.5 py-2.5">
                </div>
                <div>
                  <span class="block text-[11px] opacity-75 mb-1">Additional Pax</span>
                  <input type="number" name="num_children" id="wi_extra_pax" min="0" max="10" value="0"
                         oninput="enforceWalkinPaxRules(false)"
                         style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-3.5 py-2.5">
                </div>
              </div>
              <div id="wi_pax_helper" style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="mt-2 px-3 py-2 rounded-xl border text-xs space-y-1">
                <span id="wi_pax_rule_text" class="block font-semibold">Select a room to view capacity &amp; extra pax rules.</span>
                <span id="wi_pax_warn_text" class="hidden block text-rose-500 font-bold"></span>
              </div>
            </div>
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Payment Method &amp; Live Total</label>
              <select name="payment_method" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
                <option value="Walk-In Cash">Walk-In Cash</option>
                <option value="Walk-In GCash / QR">Walk-In GCash / QR</option>
                <option value="Card Terminal">Card Terminal</option>
              </select>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="mt-2 px-3.5 py-2 rounded-xl border text-xs flex justify-between items-center">
                <span>Stay: <strong id="wi_nights_display">1</strong> night(s) &bull; Extra: <strong id="wi_extra_display">₱0.00</strong></span>
                <span style="color: var(--accent-gold);" class="text-sm font-extrabold">Total: <span id="wi_total_display">₱0.00</span></span>
              </div>
            </div>
            <div class="md:col-span-2 flex flex-wrap items-center justify-between gap-3 pt-2">
              <label class="inline-flex items-center gap-2.5 text-sm font-semibold">
                <input type="checkbox" name="auto_checkin" checked class="rounded w-4 h-4"> Check-In guest immediately if Check-In date is today
              </label>
              <button type="submit" class="mgr-cta-rose font-bold px-7 py-3 rounded-full text-xs uppercase tracking-wider shadow">
                Confirm Walk-In Booking
              </button>
            </div>
          </form>
        </section>

        <!-- 3. CHECK-IN PANEL -->
        <section id="panelCheckin" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap justify-between items-center gap-3">
            <div>
              <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Confirmed Arrivals</span>
              <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Check-In &amp; Transfers</h2>
            </div>
            <span class="px-4 py-1.5 rounded-full text-xs font-bold bg-emerald-500/20 text-emerald-600 dark:text-emerald-400"><?= count($checkin_queue) ?> Active</span>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr>
                  <th class="p-4">Ref &amp; Source</th>
                  <th class="p-4">Guest &amp; Pax</th>
                  <th class="p-4">Room &amp; Stay Dates</th>
                  <th class="p-4">Total &amp; Balance Due</th>
                  <th class="p-4">Actions</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($checkin_queue)): ?>
                  <tr><td colspan="5" style="color: var(--text-muted);" class="p-8 text-center text-sm">No upcoming confirmed arrivals.</td></tr>
                <?php else: ?>
                  <?php foreach ($checkin_queue as $ci): ?>
                    <?php
                      $bal = max(0, (float)$ci['grand_total'] - (float)$ci['downpayment']);
                      $ciGuests = max(1, (int)($ci['num_guests'] ?? 1));
                      $ciExtra  = (int)($ci['extra_pax_count'] ?? 0);
                      $isTimeForCheckIn = date('Y-m-d', strtotime($ci['check_in'])) <= $today;
                    ?>
                    <tr>
                      <td class="p-4">
                        <div style="color: var(--accent-primary);" class="font-mono font-bold"><?= htmlspecialchars($ci['booking_ref']) ?></div>
                        <span class="inline-block mt-1 text-xs uppercase font-bold px-2.5 py-0.5 rounded bg-amber-500/20 text-amber-600 dark:text-amber-400"><?= htmlspecialchars($ci['booking_source'] ?? 'online') ?></span>
                      </td>
                      <td class="p-4">
                        <div class="font-bold"><?= htmlspecialchars($ci['guest_name']) ?></div>
                        <div style="color: var(--text-secondary);" class="text-xs"><?= htmlspecialchars($ci['guest_email']) ?></div>
                        <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold bg-[#591B36] text-white"><?= $ciGuests ?> Pax <?= $ciExtra > 0 ? "(+{$ciExtra} extra)" : '' ?></span>
                        <div class="text-xs font-bold <?= $isTimeForCheckIn ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' ?> mt-1.5">
                          <?= htmlspecialchars($ci['room_code']) ?> (In: <?= $ci['check_in'] ?>)
                        </div>
                        <?php if ($isTimeForCheckIn): ?>
                          <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase bg-amber-400 text-[#260A16]">
                            Time for Check-In
                          </span>
                        <?php else: ?>
                          <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">
                            Confirmed Arrival
                          </span>
                        <?php endif; ?>
                        <?php if (!empty($ci['id_front_path'])): ?>
                          <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                            <span class="px-2.5 py-0.5 rounded bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 font-bold">Verified ID</span>
                            <a href="/bella_vista/<?= htmlspecialchars($ci['id_front_path']) ?>" target="_blank" style="color: var(--accent-primary);" class="underline font-bold">ID Front</a>
                            <?php if (!empty($ci['id_back_path'])): ?>
                              &bull; <a href="/bella_vista/<?= htmlspecialchars($ci['id_back_path']) ?>" target="_blank" style="color: var(--accent-primary);" class="underline font-bold">ID Back</a>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="p-4">
                        <strong><?= htmlspecialchars($ci['room_code']) ?></strong>
                        <div style="color: var(--text-secondary);" class="text-xs mt-0.5"><?= $ci['check_in'] ?> &rarr; <?= $ci['check_out'] ?></div>
                      </td>
                      <td class="p-4">
                        <div class="font-semibold text-xs">Total: ₱<?= number_format((float)$ci['grand_total'], 2) ?></div>
                        <div style="color: var(--accent-gold);" class="font-bold text-base mt-0.5">Balance Due: ₱<?= number_format($bal, 2) ?></div>
                        <div class="text-xs mt-1.5">
                          Security Deposit: <strong>₱<?= number_format((float)$ci['security_deposit_amount'], 2) ?></strong>
                          <?php if (($ci['security_deposit_status'] ?? '') === 'collected' && !empty($ci['security_deposit_collected_at'])): ?>
                            <span class="text-emerald-600 dark:text-emerald-400 font-bold"> &bull; Collected by Front Desk</span>
                          <?php else: ?>
                            <span class="text-amber-600 dark:text-amber-400 font-bold"> &bull; Awaiting Front Desk</span>
                          <?php endif; ?>
                        </div>
                      </td>
                      <?php
                        $isCiFullPaid = ($bal <= 0);
                        $isCiDepositCollected = (($ci['security_deposit_status'] ?? '') === 'collected' && !empty($ci['security_deposit_collected_at']));
                        $ciReceiptData = htmlspecialchars(json_encode([
                          'mode'           => $isCiFullPaid ? 'checkin_100' : 'checkin_50',
                          'booking_ref'    => $ci['booking_ref'],
                          'guest_name'     => $ci['guest_name'],
                          'guest_email'    => $ci['guest_email'],
                          'room_code'      => $ci['room_code'],
                          'room_type'      => $ci['room_type'],
                          'num_guests'     => $ciGuests,
                          'check_in'       => $ci['check_in'],
                          'check_out'      => $ci['check_out'],
                          'grand_total'    => (float)$ci['grand_total'],
                          'downpayment'    => (float)$ci['downpayment'],
                          'damage_fee'     => 0,
                          'balance_due'    => $bal,
                          'payment_ref_no' => $ci['payment_ref_no'] ?? 'N/A',
                          'payment_method' => $ci['payment_method'] ?? 'Online Payment'
                        ]), ENT_QUOTES, 'UTF-8');
                      ?>
                      <td class="p-4 space-y-2">
                        <div class="flex flex-wrap gap-2">
                          <button type="button" onclick="openMgrOfficialReceipt(<?= $ciReceiptData ?>)"
                                  class="bg-[#330D1E] border border-[#E2B488] text-[#E2B488] hover:bg-[#E2B488] hover:text-[#260A16] px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider transition">
                            <?= $isCiFullPaid ? '100% Full Paid Receipt' : '50% DP Receipt' ?>
                          </button>

                          <?php if (!$isCiFullPaid): ?>
                            <button type="button"
                                    onclick="openMgrConfirmModal(
                                      'confirm_checkin_fullpaid',
                                      <?= (int)$ci['booking_id'] ?>,
                                      'Confirm 100% Full Payment',
                                      'Confirm 100% Full Payment (₱<?= number_format((float)$ci['grand_total'], 2) ?>) for <?= htmlspecialchars($ci['booking_ref'], ENT_QUOTES) ?>?'
                                    )"
                                    class="bg-amber-500 hover:bg-amber-600 text-[#260A16] px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                              Confirm 100% Fully Paid
                            </button>
                          <?php else: ?>
                            <span class="px-3.5 py-2 rounded-full text-xs font-extrabold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 border border-emerald-500/40">
                               100% Fully Paid
                            </span>
                          <?php endif; ?>
                        </div>

                        <div class="flex flex-wrap gap-2">
                          <button type="button"
                                  data-notify-ref="<?= htmlspecialchars($ci['booking_ref'], ENT_QUOTES) ?>"
                                  onclick="openNotifyStaffModal(
                                    '<?= htmlspecialchars($ci['booking_ref'], ENT_QUOTES) ?>',
                                    '<?= htmlspecialchars($ci['guest_name'], ENT_QUOTES) ?>',
                                    '<?= htmlspecialchars($ci['room_code'], ENT_QUOTES) ?>',
                                    'checked_in'
                                  )"
                                  class="bg-[#330D1E] border border-[#E2B488] text-[#E2B488] hover:bg-[#E2B488] hover:text-[#260A16] px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow transition">
                            Notify Staff
                          </button>

                          <?php if ($isCiFullPaid && $isCiDepositCollected): ?>
                            <button type="button"
                                    onclick="openMgrConfirmModal(
                                      'approve_checkin',
                                      <?= (int)$ci['booking_id'] ?>,
                                      'Approve Guest Check-In',
                                      'Approve Check-In for <?= htmlspecialchars($ci['booking_ref'], ENT_QUOTES) ?> (<?= htmlspecialchars($ci['room_code'], ENT_QUOTES) ?>)?'
                                    )"
                                    class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                              Approve Check-In
                            </button>
                          <?php elseif (!$isCiFullPaid): ?>
                            <button type="button" disabled
                                    title="Confirm 100% Full Payment first before approving Check-In."
                                    class="px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider bg-stone-500/25 text-stone-400 border border-stone-500/30 cursor-not-allowed">
                              Approve Check-In (Pay 100% First)
                            </button>
                          <?php else: ?>
                            <button type="button" disabled
                                    title="Front Desk must record the ₱2,000 security deposit before check-in approval."
                                    class="px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider bg-stone-500/25 text-stone-400 border border-stone-500/30 cursor-not-allowed">
                              Awaiting Security Deposit
                            </button>
                          <?php endif; ?>

                          <button type="button" onclick="openCancelModal(<?= $ci['booking_id'] ?>, '<?= htmlspecialchars($ci['booking_ref'], ENT_QUOTES) ?>', <?= (float)$ci['downpayment'] ?>, '<?= htmlspecialchars($ci['check_in'], ENT_QUOTES) ?>')"
                                  class="bg-rose-600 hover:bg-rose-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider">
                            Cancel / Transfer Room
                          </button>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 4. CHECK-OUT & ROOM CHECK PANEL -->
        <section id="panelCheckout" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap justify-between items-center gap-3">
            <div>
              <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Inspection &amp; Payment</span>
              <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Check-Out &amp; Verification</h2>
              <p style="color: var(--text-secondary);" class="text-sm mt-1">Review findings, proof, and balance before check-out.</p>
            </div>
            <div class="flex items-center gap-2.5">
              <span class="px-4 py-1.5 rounded-full text-xs font-bold bg-sky-500/20 text-sky-600 dark:text-sky-400"><?= count($checkout_queue) ?> In-House</span>
            </div>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr>
                  <th class="p-4">Ref</th>
                  <th class="p-4">Guest, Pax &amp; Room</th>
                  <th class="p-4">Staff Inspection, Fine &amp; Photo Proof</th>
                  <th class="p-4">Bill &amp; QR Status</th>
                  <th class="p-4">Action</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($checkout_queue)): ?>
                  <tr><td colspan="5" style="color: var(--text-muted);" class="p-8 text-center text-sm">No active checked-in guests.</td></tr>
                <?php else: ?>
                  <?php foreach ($checkout_queue as $co): ?>
                    <?php
                      $insp         = $co['inspection_status'] ?? 'not_inspected';
                      $dmgFee       = (float)($co['damage_fee'] ?? 0) + (float)($co['smoking_fine'] ?? 0);
                      $finePaidAmt  = max(0.0, (float)($co['fine_paid_amount'] ?? 0));
                      if ($finePaidAmt <= 0 && ((int)($co['fine_settled'] ?? 0) === 1) && $dmgFee > 0 && $insp !== 'damage_reported') {
                          $finePaidAmt = $dmgFee;
                      }
                      $fineApproved = ((int)($co['fine_approved'] ?? 0)) === 1 && $insp !== 'rejected';
                      $unpaidFine   = max(0.0, $dmgFee - $finePaidAmt);
                      $fineSettled  = ($dmgFee > 0)
                        ? ($fineApproved && $unpaidFine <= 0.009)
                        : (((int)($co['fine_settled'] ?? 0)) === 1);
                      $approvedFine = $fineApproved ? $dmgFee : 0.00;
                      $coGuests     = max(1, (int)($co['num_guests'] ?? 1));
                      $coExtraPax   = (int)($co['extra_pax_count'] ?? 0);
                      $coExtraFee   = (float)($co['extra_pax_fee'] ?? 0);
                      $stayBalance  = max(0, (float)$co['grand_total'] - (float)$co['downpayment']);
                      $totalDueNow  = $stayBalance + $unpaidFine;
                      $finalTotal   = (float)$co['grand_total'] + ($fineApproved ? $dmgFee : max($dmgFee, $finePaidAmt));
                    ?>
                    <tr>
                      <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold"><?= htmlspecialchars($co['booking_ref']) ?></td>
                      <?php $isDueOutToday = date('Y-m-d', strtotime($co['check_out'])) <= $today; ?>
                      <td class="p-4">
                        <div class="font-bold"><?= htmlspecialchars($co['guest_name']) ?></div>
                        <span class="inline-block mt-1 px-3 py-0.5 rounded-full text-xs font-bold bg-[#591B36] text-white">
                          <?= $coGuests ?> Guest(s) <?= $coExtraPax > 0 ? "(+{$coExtraPax} extra)" : '' ?>
                        </span>
                        <div class="text-xs font-bold <?= $isDueOutToday ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' ?> mt-1.5">
                          <?= htmlspecialchars($co['room_code']) ?> (Out: <?= $co['check_out'] ?>)
                        </div>
                        <?php if ($isDueOutToday): ?>
                          <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase bg-amber-400 text-[#260A16]">
                            Time for Check-Out
                          </span>
                        <?php else: ?>
                          <span class="inline-block mt-1.5 px-3 py-0.5 rounded-full text-xs font-bold uppercase bg-sky-500/20 text-sky-600 dark:text-sky-400">
                            Checked-In (OC)
                          </span>
                        <?php endif; ?>
                      </td>
                      <td class="p-4 max-w-sm">
                        <?php
                          $hkLiveCode = strtoupper(trim($co['housekeeping_status'] ?? 'VD'));
                          $hkLiveLabel = match ($hkLiveCode) {
                            'VR'  => 'Room Status: Vacant & Ready (VR / VCI)',
                            'VD'  => 'Room Status: Vacant & Dirty (VD)',
                            'OOS' => 'Room Status: Out of Service (OOS)',
                            'OOO' => 'Room Status: Out of Order (OOO)',
                            default => "Room Status: {$hkLiveCode}"
                          };
                          $hkLiveClass = match ($hkLiveCode) {
                            'VR'  => 'bg-emerald-500/15 text-emerald-500 border-emerald-500/35',
                            'VD'  => 'bg-amber-500/15 text-amber-500 border-amber-500/35',
                            default => 'bg-rose-500/15 text-rose-500 border-rose-500/35'
                          };
                        ?>
                        <div class="mb-2">
                          <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $hkLiveClass ?>">
                            <?= htmlspecialchars($hkLiveLabel) ?>
                          </span>
                        </div>

                        <?php if ($insp === 'rejected'): ?>
                          <span class="inline-block px-3 py-1 rounded-full text-xs font-bold uppercase bg-rose-500/20 text-rose-500 border border-rose-500/40">
                            ✕ Proof of Damage Rejected (₱0.00 Fine)
                          </span>
                          <?php if (!empty($co['inspection_notes'])): ?>
                            <p class="mt-2 text-xs leading-relaxed opacity-85"><?= htmlspecialchars($co['inspection_notes']) ?></p>
                          <?php endif; ?>
                        <?php elseif ($dmgFee > 0 || $insp === 'damage_reported'): ?>
                          <span class="px-3 py-1 rounded-full text-xs font-bold uppercase <?= $fineApproved ? 'bg-rose-500/20 text-rose-600 dark:text-rose-400' : 'bg-amber-500/20 text-amber-600 dark:text-amber-400' ?>">
                            <?= $fineApproved ? 'Approved Fine:' : 'Pending Manager Fine Approval:' ?> ₱<?= number_format($dmgFee, 2) ?>
                          </span>
                          <p class="mt-2 text-xs leading-relaxed"><?= htmlspecialchars($co['inspection_notes']) ?></p>
                          <?php if (!empty($co['damage_proof_path'])): ?>
                            <a href="/bella_vista/<?= htmlspecialchars($co['damage_proof_path']) ?>" target="_blank" class="inline-block mt-1.5 underline text-rose-500 font-bold text-xs">
                              View Attached Damage Photo Proof &rarr;
                            </a>
                          <?php endif; ?>

                          <?php if (!$fineApproved): ?>
                            <?php if ($dmgFee > 5000.00): ?>
                              <div class="mt-2.5 p-2.5 rounded-xl bg-amber-500/15 border border-amber-500/40 text-amber-500 text-xs font-bold space-y-1">
                                <div>🔒 Tier-2 Escalated to Owner (&gt; ₱5,000.00)</div>
                                <div class="font-normal text-[11px] opacity-90">
                                  Fine of ₱<?= number_format($dmgFee, 2) ?> exceeds Manager Tier-1 limit. Awaiting Owner approval or waiver before billing.
                                </div>
                              </div>
                            <?php else: ?>
                              <div class="mt-2.5 flex flex-wrap gap-2">
                                <button type="button"
                                        onclick="openMgrConfirmModal(
                                          'approve_fine',
                                          <?= (int)$co['booking_id'] ?>,
                                          'Approve Routine Fine (Tier-1 <= ₱5,000)',
                                          'Approve ₱<?= number_format($dmgFee, 2) ?> fine so it appears in the guest Check-Out bill? (Requires Manager Password)'
                                        )"
                                        class="bg-amber-500 hover:bg-amber-600 text-[#260A16] px-3.5 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow">
                                   Approve Fine
                                </button>
                                <button type="button"
                                        onclick="openMgrConfirmModal(
                                          'reject_fine',
                                          <?= (int)$co['booking_id'] ?>,
                                          'Reject / Waive Routine Fine (Tier-1 <= ₱5,000)',
                                          'Reject ₱<?= number_format($dmgFee, 2) ?> fine for <?= htmlspecialchars($co['guest_name'], ENT_QUOTES) ?>? The fine will be removed (₱0.00) and the guest will not need to pay it. (Requires Manager Password)'
                                        )"
                                        class="bg-rose-600 hover:bg-rose-700 text-white px-3.5 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow">
                                   Reject Fine (No Charge)
                                </button>
                              </div>
                            <?php endif; ?>
                          <?php else: ?>
                            <span class="inline-block mt-2 px-2.5 py-0.5 rounded bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-[11px] font-bold">
                               Approved &amp; Added to Check-Out Bill
                            </span>
                          <?php endif; ?>
                        <?php endif; ?>

                        <?php if (!empty($co['fine_payment_ref_no'])): ?>
                          <div class="mt-2.5 p-2.5 rounded-xl bg-emerald-500/15 border border-emerald-500/40 text-emerald-600 dark:text-emerald-400 text-xs">
                            <strong>Guest Paid via QR:</strong> Ref #<?= htmlspecialchars($co['fine_payment_ref_no']) ?>
                            <?php if (!empty($co['fine_payment_proof_path'])): ?>
                              &bull; <a href="/bella_vista/<?= htmlspecialchars($co['fine_payment_proof_path']) ?>" target="_blank" class="underline font-bold">View QR Receipt</a>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="p-4 space-y-1">
                        <div style="color: var(--accent-gold);" class="font-bold text-base">Total: ₱<?= number_format($finalTotal, 2) ?></div>
                        <?php if ($coExtraPax > 0): ?>
                          <div class="text-amber-600 dark:text-amber-400 text-xs font-semibold">Includes +₱<?= number_format($coExtraFee, 2) ?> extra pax</div>
                        <?php endif; ?>
                        <?php if ($dmgFee > 0 && $insp !== 'rejected'): ?>
                          <?php if ($finePaidAmt > 0): ?>
                            <div class="text-emerald-500 text-xs font-bold">
                              Paid Fine: ₱<?= number_format($finePaidAmt, 2) ?>
                            </div>
                          <?php endif; ?>
                          <?php if (!$fineApproved): ?>
                            <div class="text-amber-500 text-xs font-bold">
                              (Total Fine: ₱<?= number_format($dmgFee, 2) ?> &bull; AWAITING APPROVAL)
                            </div>
                            <?php if ($unpaidFine > 0): ?>
                              <div class="text-rose-500 text-xs font-bold">
                                (+₱<?= number_format($unpaidFine, 2) ?> pending new fine)
                              </div>
                            <?php endif; ?>
                          <?php elseif ($unpaidFine > 0): ?>
                            <div class="text-rose-500 text-xs font-bold">
                              (+₱<?= number_format($unpaidFine, 2) ?> remaining fine &bull; UNPAID)
                            </div>
                          <?php else: ?>
                            <div class="text-emerald-500 text-xs font-bold">
                              (Total Fine: ₱<?= number_format($dmgFee, 2) ?> &bull; FINE PAID)
                            </div>
                          <?php endif; ?>
                        <?php endif; ?>
                        <div class="font-bold text-xs pt-0.5">Due Now: ₱<?= number_format($totalDueNow, 2) ?></div>
                      </td>
                      <td class="p-4 space-y-2">
                        <button type="button"
                                data-notify-ref="<?= htmlspecialchars($co['booking_ref'], ENT_QUOTES) ?>"
                                onclick="openNotifyStaffModal(
                                  '<?= htmlspecialchars($co['booking_ref'], ENT_QUOTES) ?>',
                                  '<?= htmlspecialchars($co['guest_name'], ENT_QUOTES) ?>',
                                  '<?= htmlspecialchars($co['room_code'], ENT_QUOTES) ?>',
                                  '<?= $isDueOutToday ? 'due_checkout' : 'checked_in' ?>'
                                )"
                                class="block w-full bg-[#330D1E] border border-[#E2B488] text-[#E2B488] hover:bg-[#E2B488] hover:text-[#260A16] px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow transition">
                          Notify Staff
                        </button>
                        <?php
                          $coHkStatus      = strtoupper(trim($co['housekeeping_status'] ?? 'VD'));
                          $isStaffMarkedVR = ($coHkStatus === 'VR');
                        ?>
                        <?php
                          $coReceiptData = htmlspecialchars(json_encode([
                            'mode'            => 'checkout_100',
                            'booking_ref'     => $co['booking_ref'],
                            'guest_name'      => $co['guest_name'],
                            'guest_email'     => $co['guest_email'],
                            'room_code'       => $co['room_code'],
                            'room_type'       => $co['room_type'],
                            'num_guests'      => $coGuests,
                            'check_in'        => $co['check_in'],
                            'check_out'       => $co['check_out'],
                            'grand_total'     => (float)$co['grand_total'],
                            'downpayment'     => (float)$co['downpayment'],
                            'damage_fee'      => $dmgFee,
                            'fine_paid_amount'=> $finePaidAmt,
                            'fine_settled'    => $fineSettled ? 1 : 0,
                            'inspection_note' => $co['inspection_notes'] ?? '',
                            'balance_due'     => $totalDueNow,
                            'payment_ref_no'  => $co['fine_payment_ref_no'] ?: ($co['payment_ref_no'] ?? 'N/A'),
                            'payment_method'  => $co['payment_method'] ?? 'QR / Front Desk Settlement'
                          ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <button type="button"
                                onclick="openMgrOfficialReceipt(<?= $coReceiptData ?>)"
                                class="block w-full bg-emerald-700 hover:bg-emerald-800 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                          100% Full Paid Receipt
                        </button>

                        <?php if ($dmgFee > 0 || $insp === 'damage_reported'): ?>
                          <?php
                            $dmgReceiptData = htmlspecialchars(json_encode([
                              'mode'            => 'damage_fine',
                              'booking_ref'     => $co['booking_ref'],
                              'guest_name'      => $co['guest_name'],
                              'guest_email'     => $co['guest_email'],
                              'room_code'       => $co['room_code'],
                              'room_type'       => $co['room_type'],
                              'num_guests'      => $coGuests,
                              'check_in'        => $co['check_in'],
                              'check_out'       => $co['check_out'],
                              'grand_total'     => (float)$co['grand_total'],
                              'downpayment'     => (float)$co['downpayment'],
                              'damage_fee'      => $dmgFee,
                              'fine_paid_amount'=> $finePaidAmt,
                              'fine_settled'    => $fineSettled ? 1 : 0,
                              'inspection_note' => $co['inspection_notes'] ?? 'Room Damage / Policy Violation Fine',
                              'balance_due'     => $unpaidFine,
                              'payment_ref_no'  => $co['fine_payment_ref_no'] ?: 'PENDING-QR',
                              'payment_method'  => 'Damage / Policy Fine Settlement'
                            ]), ENT_QUOTES, 'UTF-8');
                          ?>
                          <button type="button"
                                  onclick="openMgrOfficialReceipt(<?= $dmgReceiptData ?>)"
                                  class="block w-full bg-rose-700 hover:bg-rose-800 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                            Damage / Fine Receipt
                          </button>
                        <?php endif; ?>
                        <?php $chargeableFineNow = $unpaidFine; ?>
                        <?php if ($totalDueNow > 0 || $chargeableFineNow > 0): ?>
                          <button type="button"
                                  onclick="openMgrConfirmModal(
                                    'settle_checkout_qr_fine',
                                    <?= (int)$co['booking_id'] ?>,
                                    'Mark Fine / Balance Paid',
                                    'Confirm that <?= htmlspecialchars($co['guest_name'], ENT_QUOTES) ?> (<?= htmlspecialchars($co['booking_ref'], ENT_QUOTES) ?>) has paid ₱<?= number_format($totalDueNow > 0 ? $totalDueNow : $chargeableFineNow, 2) ?>?'
                                  )"
                                  class="block w-full bg-[#752748] hover:bg-[#591B36] text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                            Mark Fine Paid
                          </button>
                        <?php elseif ($dmgFee > 0 && $fineSettled): ?>
                          <div class="px-3 py-1.5 rounded-full bg-emerald-500/20 border border-emerald-500/40 text-emerald-500 text-xs font-extrabold uppercase tracking-wider text-center">
                             Fine Paid
                          </div>
                        <?php endif; ?>

                        <?php if ($isStaffMarkedVR): ?>
                          <div class="px-3 py-1 rounded-xl bg-emerald-500/15 border border-emerald-500/40 text-emerald-600 dark:text-emerald-400 text-[11px] font-bold text-center">
                            Staff Updated: Vacant &amp; Ready (VR)
                          </div>
                          <button type="button"
                                  onclick="openMgrConfirmModal(
                                    'approve_checkout',
                                    <?= (int)$co['booking_id'] ?>,
                                    'Approve Guest Check-Out',
                                    'Approve Check-Out for <?= htmlspecialchars($co['booking_ref'], ENT_QUOTES) ?> (<?= htmlspecialchars($co['room_code'], ENT_QUOTES) ?>)?'
                                  )"
                                  class="block w-full mgr-cta-rose px-4 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                            Approve Check-Out
                          </button>
                        <?php elseif (in_array($coHkStatus, ['OOS', 'OOO'], true)): ?>
                          <div class="px-3 py-1.5 rounded-xl bg-rose-500/15 border border-rose-500/40 text-rose-500 text-[11px] font-bold text-center">
                            Staff Updated: <?= htmlspecialchars($coHkStatus) ?> &bull; Awaiting Staff VR
                          </div>
                        <?php else: ?>
                          <div class="px-3 py-1.5 rounded-xl bg-amber-500/15 border border-amber-500/40 text-amber-600 dark:text-amber-400 text-[11px] font-bold text-center">
                            Staff Updated: <?= htmlspecialchars($coHkStatus ?: 'VD') ?> &bull; Awaiting Staff VR
                          </div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 5A. SORTED HISTORY: CHECKED-IN -->
        <section id="panelHistCheckin" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b">
            <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Audit Log</span>
            <h2 class="text-3xl font-bold mt-0.5">Sorted History &mdash; Checked-In</h2>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr><th class="p-4">Checked-In Time</th><th class="p-4">Ref</th><th class="p-4">Guest &amp; Pax</th><th class="p-4">Room</th><th class="p-4">Status</th></tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php foreach ($history_checked_in as $h): ?>
                  <tr>
                    <td class="p-4 text-xs"><?= htmlspecialchars($h['checked_in_at'] ?? $h['check_in']) ?></td>
                    <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold"><?= htmlspecialchars($h['booking_ref']) ?></td>
                    <td class="p-4 font-semibold"><?= htmlspecialchars($h['guest_name']) ?> (<?= max(1, (int)($h['num_guests'] ?? 1)) ?> pax)</td>
                    <td class="p-4 font-semibold"><?= htmlspecialchars($h['room_code']) ?></td>
                    <td class="p-4 uppercase text-xs font-bold"><?= htmlspecialchars(str_replace('_', ' ', $h['status'])) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 5B. SORTED HISTORY: CHECKED-OUT -->
        <section id="panelHistCheckout" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b">
            <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Audit Log</span>
            <h2 class="text-3xl font-bold mt-0.5">Sorted History &mdash; Checked-Out &amp; Expired Stays</h2>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr><th class="p-4">Check-Out Date</th><th class="p-4">Ref</th><th class="p-4">Guest &amp; Pax</th><th class="p-4">Room</th><th class="p-4">Damage Fine &amp; Proof</th><th class="p-4">Total</th></tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php foreach ($history_checked_out as $h): ?>
                  <tr>
                    <td class="p-4 text-xs"><?= htmlspecialchars($h['checked_out_at'] ?? $h['check_out']) ?></td>
                    <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold"><?= htmlspecialchars($h['booking_ref']) ?></td>
                    <td class="p-4 font-semibold"><?= htmlspecialchars($h['guest_name']) ?> (<?= max(1, (int)($h['num_guests'] ?? 1)) ?> pax)</td>
                    <td class="p-4 font-semibold"><?= htmlspecialchars($h['room_code']) ?></td>
                    <td class="p-4 text-xs">
                      <span class="font-bold text-rose-500">₱<?= number_format((float)$h['damage_fee'], 2) ?></span>
                      <?php if (!empty($h['damage_proof_path'])): ?>
                        &bull; <a href="/bella_vista/<?= htmlspecialchars($h['damage_proof_path']) ?>" target="_blank" class="underline text-rose-500 font-bold">Photo</a>
                      <?php endif; ?>
                    </td>
                    <td style="color: var(--accent-gold);" class="p-4 font-bold">₱<?= number_format((float)$h['grand_total'] + (float)$h['damage_fee'], 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 5C. SORTED HISTORY: CANCELLATION & REFUND FEE -->
        <section id="panelHistCancelled" class="mgr-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
          <div style="border-color: var(--border-subtle);" class="p-6 border-b">
            <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Audit Log</span>
            <h2 class="text-3xl font-bold mt-0.5">Sorted History &mdash; Cancellation &amp; Refund Fee Details</h2>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="mgr-table-head text-white uppercase">
                <tr>
                  <th class="p-4">Cancelled Date</th>
                  <th class="p-4">Ref</th>
                  <th class="p-4">Guest &amp; Room</th>
                  <th class="p-4">Reason</th>
                  <th class="p-4">Downpayment</th>
                  <th class="p-4">Refund Fee / Amount</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($history_cancelled)): ?>
                  <tr><td colspan="6" style="color: var(--text-muted);" class="p-8 text-center text-sm">No cancelled bookings recorded.</td></tr>
                <?php else: ?>
                  <?php foreach ($history_cancelled as $hc): ?>
                    <?php
                      $hcRefStat = $hc['refund_status'] ?? 'non_refundable';
                      $hcRefAmt  = (float)($hc['refund_amount'] ?? 0);
                      $hcIsApproved = ($hcRefStat === 'refunded' && $hcRefAmt > 0);
                    ?>
                    <tr>
                      <td class="p-4 text-xs"><?= htmlspecialchars($hc['cancelled_at'] ?? $hc['created_at']) ?></td>
                      <td class="p-4 font-mono font-bold text-rose-500"><?= htmlspecialchars($hc['booking_ref']) ?></td>
                      <td class="p-4">
                        <div class="font-bold"><?= htmlspecialchars($hc['guest_name']) ?></div>
                        <div style="color: var(--text-secondary);" class="text-xs"><?= htmlspecialchars($hc['room_code']) ?> (Check-In: <?= htmlspecialchars($hc['check_in']) ?>)</div>
                      </td>
                      <td class="p-4 text-xs"><?= htmlspecialchars($hc['cancel_reason'] ?? 'Cancelled') ?></td>
                      <td class="p-4 font-semibold">₱<?= number_format((float)$hc['downpayment'], 2) ?></td>
                      <td class="p-4">
                        <?php if ($hcIsApproved): ?>
                          <span class="px-3 py-1 rounded-full text-xs font-extrabold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">
                             Approved Refund: ₱<?= number_format($hcRefAmt, 2) ?>
                          </span>
                        <?php else: ?>
                          <span class="px-3 py-1 rounded-full text-xs font-extrabold uppercase bg-rose-500/20 text-rose-600 dark:text-rose-400">
                             Not Refundable (₱0.00)
                          </span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </section>

      </div>
    </div>
  </main>

  <!-- OFFICIAL QR PAYMENT & FINE SETTLEMENT MODAL -->
  <div id="mgrQrSettlementModal" class="hidden fixed inset-0 z-50 bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div class="relative w-full max-w-md bg-[#280F1B] text-white border-2 border-[#E2B488] rounded-3xl shadow-2xl p-7 text-center space-y-4">
      <button type="button" onclick="closeMgrQrModal()" class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs font-bold">X</button>
      <span class="block text-xs uppercase tracking-[0.24em] text-[#E5A0B6] font-bold">Official Bella Vista QR Code</span>
      <h3 class="font-serif text-3xl font-bold text-[#E2B488]">Pay Fine / Balance via QR</h3>
      <p id="mgrQrGuestInfo" class="text-sm text-white/85"></p>

      <img src="<?= htmlspecialchars($qr_path) ?>" alt="Official QR" class="w-44 h-44 mx-auto rounded-2xl bg-white p-2 object-contain shadow-lg">
      <p class="text-sm font-bold"><?= htmlspecialchars($payment['account_name'] ?? 'Bella Vista Hotel & Events') ?> &bull; <?= htmlspecialchars($payment['account_number'] ?? '0917-888-2021') ?></p>

      <div id="mgrQrDueHighlight" class="p-3.5 rounded-2xl bg-white/10 border border-[#E2B488]/50 text-sm font-bold text-[#E2B488]"></div>

      <form id="mgrSettleQrForm" method="POST" enctype="multipart/form-data" class="hidden text-left space-y-3.5 pt-1">
        <input type="hidden" name="mgr_action" value="settle_checkout_qr_fine">
        <input type="hidden" name="booking_id" id="mgrQrBookingId">
        <div>
          <label class="block text-xs font-bold uppercase tracking-wider text-white/85 mb-1">QR Payment Reference No.</label>
          <input type="text" name="fine_payment_ref_no"
                 inputmode="numeric"
                 pattern="[0-9]{11,13}"
                 minlength="11"
                 maxlength="13"
                 oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 13);"
                 placeholder="Enter GCash / Bank Ref No. "
                 class="w-full bg-white/10 border border-white/25 rounded-xl px-3.5 py-2.5 text-sm text-white font-mono">
        </div>
        <div>
          <label class="block text-xs font-bold uppercase tracking-wider text-white/85 mb-1">Attach Receipt Photo (Optional)</label>
          <input type="file" name="mgr_fine_proof" accept="image/jpeg,image/png,image/webp" class="w-full text-xs text-white/85">
        </div>
        <button type="submit" class="w-full mgr-cta-rose font-bold py-3 rounded-full text-xs uppercase tracking-wider">
          Verify &amp; Mark Fine / Balance Settled
        </button>
      </form>
    </div>
  </div>

  <!-- NOTIFY STAFF (FRONT DESK & HOUSEKEEPING) MODAL -->
  <div id="notifyStaffModal" class="hidden fixed inset-0 z-50 bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="mgr-header-gradient text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E2B488] font-bold block">Staff &amp; Housekeeping Dispatch</span>
          <h3 class="font-serif text-2xl font-bold">Notify Staff of Guest &amp; Room Status</h3>
        </div>
        <button type="button" onclick="closeNotifyStaffModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form onsubmit="submitNotifyStaffForm(event)" class="p-6 space-y-4">
        <input type="hidden" id="nsBookingRef">
        <input type="hidden" id="nsGuestName">
        <input type="hidden" id="nsRoomCode">

        <div style="background-color: var(--bg-secondary);" class="p-4 rounded-2xl text-sm space-y-1.5">
          <div class="flex justify-between"><span class="opacity-75">Guest Name:</span><strong id="nsGuestLabel">&mdash;</strong></div>
          <div class="flex justify-between"><span class="opacity-75">Assigned Room:</span><strong id="nsRoomLabel" style="color: var(--accent-gold);" class="font-mono">&mdash;</strong></div>
          <div class="flex justify-between"><span class="opacity-75">Booking Ref:</span><strong id="nsRefLabel" class="font-mono">&mdash;</strong></div>
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Select Stay / Lifecycle Alert Stage *</label>
          <select id="nsStageSelect" onchange="updateNotifyStaffTemplate()"
                  style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                  class="w-full border rounded-xl px-4 py-2.5 font-semibold">
            <option value="due_checkout">Time for Check-Out (Prepare Inspection &amp; VD Turnover)</option>
            <option value="checked_in">Guest Checked-In (Occupied Clean OC &mdash; In-House)</option>
            <option value="checked_out">Guest Checked-Out (Set Room to Vacant Dirty VD &amp; Clean)</option>
          </select>
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Alert Title *</label>
          <input type="text" id="nsTitleInput" required
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-2.5 font-bold">
        </div>

        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Instructions to Staff (Before Updating Room Lifecycle) *</label>
          <textarea id="nsBodyInput" rows="3" required
                    style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-4 py-2.5"></textarea>
        </div>

        <p id="nsFeedbackMsg" class="hidden text-sm font-bold"></p>

        <div class="flex justify-end gap-2.5 pt-1">
          <button type="button" onclick="closeNotifyStaffModal()" class="px-5 py-2.5 rounded-full border text-xs font-bold uppercase tracking-wider">Cancel</button>
          <button type="submit" id="nsSubmitBtn"
                  class="mgr-cta-rose px-6 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow">
            Send Alert to Staff &rarr;
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Cancel & Refund Modal -->
  <div id="cancelModal" class="hidden fixed inset-0 z-50 bg-black/75 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="mgr-header-gradient text-white px-6 py-4 flex justify-between items-center">
        <div>
          <h3 class="font-serif text-2xl font-bold">Cancel Booking &amp; Record Refund</h3>
          <p id="cancelModalRef" class="text-xs text-[#E2B488] font-mono"></p>
        </div>
        <button type="button" onclick="closeCancelModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form method="POST" class="p-6 space-y-4">
        <input type="hidden" name="mgr_action" value="cancel_booking">
        <input type="hidden" name="booking_id" id="cancelBookingId">
        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Cancellation Reason *</label>
          <select name="cancel_reason" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
            <option value="Guest requested room transfer to another suite">Guest requested room transfer to another suite</option>
            <option value="Guest cancelled 3+ days prior (Eligible for Refund)">Guest cancelled 3+ days prior (Eligible for Refund)</option>
            <option value="Schedule change / Emergency">Schedule change / Emergency</option>
            <option value="No-show / Late cancellation (Non-refundable)">No-show / Late cancellation (Non-refundable)</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Refund Fee / Amount Returned (₱) *</label>
          <input type="number" step="0.01" min="0" name="refund_amount" id="cancelRefundAmount" required style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5 font-mono font-bold">
        </div>
        <div>
          <label class="block text-xs font-bold uppercase tracking-wider mb-1.5">Refund Status</label>
          <select name="refund_status" style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="w-full border rounded-xl px-4 py-2.5">
            <option value="refunded">Refunded / Credited to New Room</option>
            <option value="eligible_full">Eligible for Full Refund</option>
            <option value="partial">Partial Refund (Less Processing Fee)</option>
            <option value="non_refundable">Non-Refundable</option>
          </select>
        </div>
        <div class="flex justify-end gap-2.5 pt-2">
          <button type="button" onclick="closeCancelModal()" class="px-5 py-2.5 rounded-full border text-xs font-bold uppercase tracking-wider">Close</button>
          <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white px-6 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider">Confirm Cancellation</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MANAGER OFFICIAL RECEIPT MODAL (50% CHECK-IN DP & 100% CHECK-OUT FULL PAID) -->
  <div id="mgrOfficialReceiptModal" class="hidden fixed inset-0 z-[130] bg-black/80 backdrop-blur-sm items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-lg bg-white text-[#241319] border-2 border-[#B07B56] rounded-3xl shadow-2xl overflow-hidden my-6">
      <div class="mgr-header-gradient text-white px-6 py-5 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3.5">
          <div class="w-14 h-14 rounded-full border-2 border-[#E2B488]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg shrink-0">
            <img src="/bella_vista/public/assets/images/logo.png"
                 onerror="this.onerror=null; this.src='../public/assets/images/logo.png';"
                 alt="Bella Vista Logo"
                 class="w-full h-full object-contain scale-110">
          </div>
          <div>
            <span class="text-xs uppercase tracking-[0.22em] text-[#E2B488] font-bold block">Bella Vista Hotel &amp; Events Place</span>
            <h3 id="mgrRecTitle" class="font-serif text-2xl font-bold leading-tight">Official Receipt</h3>
          </div>
        </div>
        <button type="button" onclick="closeMgrOfficialReceipt()" class="w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 text-white text-xs font-bold shrink-0">X</button>
      </div>

      <div class="p-6 space-y-4 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-dashed border-stone-300">
          <div>
            <span class="text-xs uppercase text-stone-500 font-bold block">Booking Reference</span>
            <span id="mgrRecRef" class="font-mono text-xl font-extrabold text-[#6E2543]">—</span>
          </div>
          <span id="mgrRecStatusPill" class="px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider">50% DOWNPAYMENT</span>
        </div>

        <div class="grid grid-cols-2 gap-3 bg-[#FBF7F8] p-4 rounded-2xl border border-stone-200 text-xs">
          <div><span class="text-stone-500 uppercase font-bold block">Guest Name</span><strong id="mgrRecGuest" class="text-sm">—</strong></div>
          <div><span class="text-stone-500 uppercase font-bold block">Room &amp; Pax</span><strong id="mgrRecRoom" class="text-sm text-[#6E2543]">—</strong></div>
          <div><span class="text-stone-500 uppercase font-bold block">Check-In</span><strong id="mgrRecIn">—</strong></div>
          <div><span class="text-stone-500 uppercase font-bold block">Check-Out</span><strong id="mgrRecOut">—</strong></div>
        </div>

        <div class="border border-stone-200 rounded-2xl p-4 space-y-2 text-xs">
          <div class="flex justify-between"><span class="text-stone-600">Payment Reference No.:</span><strong id="mgrRecPayRef" class="font-mono">—</strong></div>
          <div class="flex justify-between"><span class="text-stone-600">Room Stay Total:</span><strong id="mgrRecTotal">₱0.00</strong></div>
          <div id="mgrRecFineRow" class="hidden flex justify-between text-rose-600 font-bold"><span>Policy / Damage Fee:</span><span id="mgrRecFine">₱0.00</span></div>
          <div id="mgrRecNoteRow" class="hidden p-2.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-[11px]">
            <strong class="block uppercase tracking-wider text-[10px]">Inspection / Damage Report:</strong>
            <span id="mgrRecNoteText"></span>
          </div>
          <div id="mgrRecFinePaidRow" class="hidden flex justify-between text-emerald-700 font-bold">
            <span>Damage Fine Paid:</span>
            <span id="mgrRecFinePaid">₱0.00</span>
          </div>
          <div class="flex justify-between text-emerald-700 font-bold"><span id="mgrRecPaidLabel">Amount Paid:</span><span id="mgrRecPaid">₱0.00</span></div>
          <div class="border-t border-dashed border-stone-300 pt-2 flex justify-between items-center">
            <span class="font-extrabold uppercase text-stone-800">Remaining Balance:</span>
            <span id="mgrRecBalance" class="font-serif text-2xl font-extrabold">₱0.00</span>
          </div>
        </div>

        <div class="flex gap-2.5 pt-1">
          <button type="button" onclick="window.print()" class="flex-1 mgr-header-gradient text-white font-bold py-3 rounded-full text-xs uppercase tracking-wider shadow">
            Print Official Receipt
          </button>
          <button type="button" onclick="closeMgrOfficialReceipt()" class="px-6 py-3 rounded-full border border-stone-300 text-xs font-bold uppercase">
            Close
          </button>
        </div>
      </div>
    </div>
  </div>

  <div id="mgrConfirmModal" class="hidden fixed inset-0 z-[140] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div class="relative w-full max-w-md bg-[#280F1B] text-white border-2 border-[#E2B488] rounded-3xl shadow-2xl overflow-hidden">
      <div class="mgr-header-gradient px-6 py-4 flex items-center justify-between border-b border-white/15">
        <div>
          <span class="block text-[11px] uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Manager Verification</span>
          <h3 id="mgrConfirmTitle" class="font-serif text-2xl font-bold text-[#E2B488]">Confirm Action</h3>
        </div>
        <button type="button" onclick="closeMgrConfirmModal()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-xs font-bold">X</button>
      </div>
      <form method="POST" class="p-6 space-y-5">
        <input type="hidden" name="mgr_action" id="mgrConfirmAction">
        <input type="hidden" name="booking_id" id="mgrConfirmBookingId">

        <p id="mgrConfirmMessage" class="text-sm text-white/90 leading-relaxed"></p>

        <div id="mgrConfirmPasswordWrap" class="hidden space-y-1.5 text-left">
          <label for="mgrConfirmPassword" class="block text-xs font-bold uppercase tracking-wider text-[#E2B488]">
            Enter Manager Password to Confirm *
          </label>
          <input type="password" name="mgr_password" id="mgrConfirmPassword"
                 placeholder="Enter your manager password..."
                 class="w-full bg-white/10 border border-white/25 rounded-xl px-4 py-2.5 text-sm text-white focus:outline-none focus:border-[#E2B488]">
        </div>

        <div class="flex justify-end gap-2.5 pt-1">
          <button type="button" onclick="closeMgrConfirmModal()"
                  class="px-5 py-2.5 rounded-full border border-white/25 hover:bg-white/10 text-xs font-bold uppercase tracking-wider transition">
            Cancel
          </button>
          <button type="submit"
                  class="mgr-cta-rose px-6 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow hover:opacity-95 transition">
            Confirm &amp; Proceed
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- FORWARD MAJOR REPAIR TO OWNER PASSWORD MODAL -->
  <div id="mgrForwardRepairModal" class="hidden fixed inset-0 z-[145] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div class="relative w-full max-w-md bg-[#280F1B] text-white border-2 border-[#E2B488] rounded-3xl shadow-2xl overflow-hidden">
      <div class="mgr-header-gradient px-6 py-4 flex items-center justify-between border-b border-white/15">
        <div>
          <span class="block text-[11px] uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Manager Verification</span>
          <h3 class="font-serif text-2xl font-bold text-[#E2B488]">Forward Repair to Owner</h3>
        </div>
        <button type="button" onclick="closeForwardRepairModal()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-xs font-bold">X</button>
      </div>
      <form method="POST" class="p-6 space-y-4">
        <input type="hidden" name="mgr_action" value="confirm_major_repair_to_owner">
        <input type="hidden" name="repair_id" id="fwdRepairIdInput">
        <input type="hidden" name="manager_notes" id="fwdRepairNotesInput">

        <p id="fwdRepairDesc" class="text-sm text-white/90 leading-relaxed"></p>

        <div class="space-y-1.5 text-left">
          <label for="fwdRepairPassword" class="block text-xs font-bold uppercase tracking-wider text-[#E2B488]">
            Enter Manager Password to Forward *
          </label>
          <div class="relative">
            <input type="password" name="mgr_password" id="fwdRepairPassword" required
                   placeholder="Enter your manager password..."
                   class="w-full bg-white/10 border border-white/25 rounded-xl px-4 py-2.5 pr-16 text-sm text-white focus:outline-none focus:border-[#E2B488]">
            <button type="button"
                    onclick="const i=document.getElementById('fwdRepairPassword'); const show=i.type==='password'; i.type=show?'text':'password'; this.textContent=show?'Hide':'Show';"
                    class="absolute inset-y-0 right-0 px-3.5 text-xs font-bold text-[#E2B488] hover:text-white">
              Show
            </button>
          </div>
        </div>

        <div class="flex justify-end gap-2.5 pt-1">
          <button type="button" onclick="closeForwardRepairModal()"
                  class="px-5 py-2.5 rounded-full border border-white/25 hover:bg-white/10 text-xs font-bold uppercase tracking-wider transition">
            Cancel
          </button>
          <button type="submit"
                  class="mgr-cta-rose px-6 py-2.5 rounded-full text-xs font-bold uppercase tracking-wider shadow hover:opacity-95 transition">
            Confirm &amp; Forward
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- TIME FOR CHECK-IN & TIME FOR CHECK-OUT POP-UP ALERT MODAL -->
  <?php if (!empty($due_checkin_alerts) || !empty($due_checkout_alerts)): ?>
  <div id="mgrSchedulePopupModal" class="fixed inset-0 z-[150] bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="relative w-full max-w-lg bg-[#280F1B] text-white border-2 border-[#E2B488] rounded-3xl shadow-2xl overflow-hidden">
      <div class="mgr-header-gradient px-6 py-4 flex items-center justify-between border-b border-white/15">
        <div>
          <span class="block text-[11px] uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Schedule Notification</span>
          <h3 class="font-serif text-2xl font-bold text-[#E2B488]">Check-In &amp; Check-Out Alerts</h3>
        </div>
        <button type="button" onclick="document.getElementById('mgrSchedulePopupModal').remove()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-xs font-bold">X</button>
      </div>
      <div class="p-6 space-y-3 max-h-[65vh] overflow-y-auto text-sm">
        <?php foreach ($due_checkin_alerts as $dci): ?>
          <div class="p-3.5 rounded-2xl bg-emerald-500/15 border border-emerald-400/50 flex items-center justify-between gap-3">
            <div>
              <span class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-emerald-400 text-[#260A16] mb-1">Time for Check-In (2:00 PM)</span>
              <p class="font-bold text-white"><?= htmlspecialchars($dci['guest_name']) ?> &bull; <span class="text-[#E2B488]"><?= htmlspecialchars($dci['room_code']) ?></span></p>
              <p class="text-xs text-white/75 font-mono"><?= htmlspecialchars($dci['booking_ref']) ?> (Check-In: <?= htmlspecialchars($dci['check_in']) ?>)</p>
            </div>
            <button type="button" onclick="document.getElementById('mgrSchedulePopupModal').remove(); openMgrPanel('panelCheckin');"
                    class="px-3.5 py-2 rounded-full bg-emerald-500 hover:bg-emerald-600 text-[#260A16] text-xs font-bold uppercase whitespace-nowrap">
              Open Check-In
            </button>
          </div>
        <?php endforeach; ?>

        <?php foreach ($due_checkout_alerts as $dco): ?>
          <div class="p-3.5 rounded-2xl bg-amber-500/15 border border-amber-400/50 flex items-center justify-between gap-3">
            <div>
              <span class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-amber-400 text-[#260A16] mb-1">Time for Check-Out (12:00 NN)</span>
              <p class="font-bold text-white"><?= htmlspecialchars($dco['guest_name']) ?> &bull; <span class="text-[#E2B488]"><?= htmlspecialchars($dco['room_code']) ?></span></p>
              <p class="text-xs text-white/75 font-mono"><?= htmlspecialchars($dco['booking_ref']) ?> (Check-Out: <?= htmlspecialchars($dco['check_out']) ?>)</p>
            </div>
            <button type="button" onclick="document.getElementById('mgrSchedulePopupModal').remove(); openMgrPanel('panelCheckout');"
                    class="px-3.5 py-2 rounded-full bg-amber-400 hover:bg-amber-500 text-[#260A16] text-xs font-bold uppercase whitespace-nowrap">
              Open Check-Out
            </button>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="px-6 py-4 border-t border-white/10 flex justify-end">
        <button type="button" onclick="dismissMgrScheduleModal()"
                class="mgr-cta-rose px-6 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
          Dismiss
        </button>
      </div>
    </div>
  </div>
  <script>
    function dismissMgrScheduleModal() {
      sessionStorage.setItem('bv_mgr_sched_dismissed_<?= $today ?>', '1');
      document.getElementById('mgrSchedulePopupModal')?.remove();
    }
    if (sessionStorage.getItem('bv_mgr_sched_dismissed_<?= $today ?>') === '1') {
      document.getElementById('mgrSchedulePopupModal')?.remove();
    }
  </script>
  <?php endif; ?>

  <script>
    function openMgrOfficialReceipt(d) {
      const isDamageMode = (d.mode === 'damage_fine');
      const isFull = (!isDamageMode && (d.mode === 'checkin_100' || d.mode === 'checkout_100') && Number(d.balance_due || 0) <= 0);

      document.getElementById('mgrRecTitle').textContent = isDamageMode
        ? 'Damage & Policy Violation Official Receipt'
        : (isFull
            ? 'Official Receipt (100% Fully Paid)'
            : (d.mode === 'checkout_100' ? 'Check-Out Settlement Receipt' : 'Check-In Official Receipt (50% Downpayment)'));

      const pill = document.getElementById('mgrRecStatusPill');
      if (isDamageMode) {
        const fineSettled = Number(d.fine_settled || 0) === 1 || Number(d.balance_due || 0) <= 0;
        pill.textContent = fineSettled ? 'DAMAGE FINE SETTLED' : 'DAMAGE FINE UNPAID';
        pill.className   = fineSettled
          ? 'px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800 border border-emerald-300'
          : 'px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider bg-rose-100 text-rose-800 border border-rose-300';
      } else if (isFull) {
        pill.textContent = '100% FULLY PAID';
        pill.className = 'px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800 border border-emerald-300';
      } else {
        pill.textContent = '50% DOWNPAYMENT PAID';
        pill.className = 'px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider bg-amber-100 text-amber-800 border border-amber-300';
      }

      document.getElementById('mgrRecRef').textContent    = d.booking_ref || '—';
      document.getElementById('mgrRecGuest').textContent  = d.guest_name || '—';
      document.getElementById('mgrRecRoom').textContent   = `${d.room_code} (${d.room_type}) • ${d.num_guests} Pax`;
      document.getElementById('mgrRecIn').textContent     = `${d.check_in} (2:00 PM)`;
      document.getElementById('mgrRecOut').textContent    = `${d.check_out} (12:00 NN)`;
      document.getElementById('mgrRecPayRef').textContent = d.payment_ref_no || 'N/A';

      const grandTotal   = Number(d.grand_total || 0);
      const fineAmt      = Number(d.damage_fee || 0);
      const finePaidRaw  = Number(d.fine_paid_amount ?? 0);
      const balDue       = Number(d.balance_due || 0);
      const finePaidAmt  = finePaidRaw > 0
        ? finePaidRaw
        : (Number(d.fine_settled || 0) === 1 && balDue <= 0 ? fineAmt : 0);
      const dpAmt        = Number(d.downpayment || 0);
      const paidAmt      = isDamageMode
        ? finePaidAmt
        : (dpAmt + finePaidAmt);

      document.getElementById('mgrRecTotal').textContent = '₱' + grandTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });

      const fineRow = document.getElementById('mgrRecFineRow');
      if (fineAmt > 0) {
        fineRow.classList.remove('hidden');
        document.getElementById('mgrRecFine').textContent = '+ ₱' + fineAmt.toLocaleString('en-PH', { minimumFractionDigits: 2 });
      } else {
        fineRow.classList.add('hidden');
      }

      const noteRow = document.getElementById('mgrRecNoteRow');
      if (isDamageMode && d.inspection_note) {
        noteRow.classList.remove('hidden');
        document.getElementById('mgrRecNoteText').textContent = d.inspection_note;
      } else {
        noteRow.classList.add('hidden');
      }

      const finePaidRow = document.getElementById('mgrRecFinePaidRow');
      if (!isDamageMode && finePaidAmt > 0) {
        finePaidRow.classList.remove('hidden');
        document.getElementById('mgrRecFinePaid').textContent = '₱' + finePaidAmt.toLocaleString('en-PH', { minimumFractionDigits: 2 });
      } else {
        finePaidRow.classList.add('hidden');
      }

      document.getElementById('mgrRecPaidLabel').textContent = isDamageMode
        ? 'Damage Fine Paid:'
        : (isFull ? 'Total Paid (Room + Fine):' : 'Downpayment Paid (50%):');
      document.getElementById('mgrRecPaid').textContent = '₱' + paidAmt.toLocaleString('en-PH', { minimumFractionDigits: 2 });

      const balEl = document.getElementById('mgrRecBalance');
      balEl.textContent = '₱' + balDue.toLocaleString('en-PH', { minimumFractionDigits: 2 });
      balEl.className   = balDue > 0
        ? 'font-serif text-2xl font-extrabold text-rose-600'
        : 'font-serif text-2xl font-extrabold text-emerald-600';

      const m = document.getElementById('mgrOfficialReceiptModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
    }

    function closeMgrOfficialReceipt() {
      const m = document.getElementById('mgrOfficialReceiptModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    function applyBvTheme(theme) {
      document.documentElement.setAttribute('data-theme', theme);
      localStorage.setItem('bv_theme', theme);
      const icon = document.getElementById('themeIcon');
      const label = document.getElementById('themeLabel');
      if (icon && label) {
        icon.textContent = theme === 'dark' ? 'Light' : 'Dark';
        label.textContent = theme === 'dark' ? 'Mode' : 'Mode';
      }
    }
   function toggleBvTheme() {
      applyBvTheme((document.documentElement.getAttribute('data-theme') || 'light') === 'dark' ? 'light' : 'dark');
    }
    applyBvTheme(localStorage.getItem('bv_theme') || 'light');

   const WALKIN_PAX_RULES = {
      standard: { baseCap: 2,  maxCap: 3,  maxExtra: 1,  extraRate: 1000, defaultGuests: 2,  label: 'Standard Room: Base 2 pax | Max 3 pax | Extra Fee: +₱1,000/night (max 1)' },
      family:   { baseCap: 5,  maxCap: 5,  maxExtra: 0,  extraRate: 0,    defaultGuests: 5,  label: 'Family Room: Fixed up to 5 pax | Max 5 pax | No additional pax allowed (₱0)' },
      vip:      { baseCap: 2,  maxCap: 4,  maxExtra: 2,  extraRate: 1500, defaultGuests: 2,  label: 'VIP Jacuzzi Suite: Base 2 pax | Max 4 pax | Extra Fee: +₱1,500/night (max 2)' },
      hall:     { baseCap: 30, maxCap: 40, maxExtra: 10, extraRate: 500,  defaultGuests: 30, label: 'Grand Event Hall: Base 30 pax | Max 40 pax | Extra Fee: +₱500/night (max 10)' }
    };

    function formatLocalYMD(dateObj) {
      const y = dateObj.getFullYear();
      const m = String(dateObj.getMonth() + 1).padStart(2, '0');
      const d = String(dateObj.getDate()).padStart(2, '0');
      return `${y}-${m}-${d}`;
    }

    function initWalkinDates() {
      const ciEl = document.getElementById('wi_checkin');
      const coEl = document.getElementById('wi_checkout');
      if (!ciEl || !coEl) return;

      const now = new Date();
      const isPast2pm = now.getHours() >= 14; // 2:00 PM cutoff

      const minCiDate = new Date(now.getFullYear(), now.getMonth(), now.getDate());
      if (isPast2pm) {
        minCiDate.setDate(minCiDate.getDate() + 1);
      }
      const minCiStr = formatLocalYMD(minCiDate);

      const minCoDate = new Date(minCiDate);
      minCoDate.setDate(minCoDate.getDate() + 1);
      const minCoStr = formatLocalYMD(minCoDate);

      ciEl.min = minCiStr;
      if (!ciEl.value || ciEl.value < minCiStr) {
        ciEl.value = minCiStr;
      }

      coEl.min = minCoStr;
      if (!coEl.value || coEl.value <= ciEl.value) {
        coEl.value = minCoStr;
      }

      loadWalkinAvailableRooms();
    }

    function onWalkinDateChange() {
      const ciEl = document.getElementById('wi_checkin');
      const coEl = document.getElementById('wi_checkout');
      if (!ciEl || !coEl || !ciEl.value) return;

      const ciParts = ciEl.value.split('-').map(Number);
      const nextDay = new Date(ciParts[0], ciParts[1] - 1, ciParts[2] + 1);
      const nextDayStr = formatLocalYMD(nextDay);

      coEl.min = nextDayStr;
      if (!coEl.value || coEl.value <= ciEl.value) {
        coEl.value = nextDayStr;
      }
      loadWalkinAvailableRooms();
    }

    // Block numbers in Guest Full Name
    function sanitizeWalkinName(el) {
      el.value = el.value.replace(/[0-9]/g, '');
    }

    // Force Mobile Number to start with 09 and max 11 digits
    function initWalkinPhone(el) {
      if (!el.value || !el.value.startsWith('09')) {
        el.value = '09';
      }
    }

    function sanitizeWalkinPhone(el) {
      let digits = el.value.replace(/\D/g, '');
      if (digits === '') {
        el.value = '';
        return;
      }
      if (!digits.startsWith('09')) {
        if (digits.startsWith('9')) {
          digits = '0' + digits;
        } else if (digits.startsWith('0')) {
          digits = '09' + digits.slice(1);
        } else {
          digits = '09' + digits;
        }
      }
      el.value = digits.slice(0, 11);
    }

    function validateWalkinForm() {
      const nameEl = document.getElementById('wi_guest_name');
      const phoneEl = document.getElementById('wi_guest_phone');
      if (nameEl) {
        nameEl.value = nameEl.value.replace(/[0-9]/g, '').trim();
        if (!nameEl.value) {
          alert('Please enter a valid Guest Full Name (letters only).');
          nameEl.focus();
          return false;
        }
      }
      if (phoneEl && phoneEl.value.trim() !== '') {
        if (!/^09\d{9}$/.test(phoneEl.value.trim())) {
          alert('Mobile Number must be exactly 11 digits starting with 09 (e.g., 09171234567).');
          phoneEl.focus();
          return false;
        }
      }
      return true;
    }

    async function loadWalkinAvailableRooms() {
      const ci = document.getElementById('wi_checkin')?.value || '';
      const co = document.getElementById('wi_checkout')?.value || '';
      const roomSelect = document.getElementById('wi_room_id');
      const statusEl = document.getElementById('wi_room_avail_status');

      if (!roomSelect || !ci || !co || co <= ci) return;

      if (statusEl) {
        statusEl.textContent = 'Checking available rooms...';
        statusEl.className = 'text-xs text-slate-500 mt-1';
      }

      try {
        const formData = new FormData();
        formData.append('mgr_action', 'check_walkin_rooms');
        formData.append('check_in', ci);
        formData.append('check_out', co);

        const res = await fetch('/bella_vista/manager/dashboard.php', {
          method: 'POST',
          body: formData
        });
        const data = await res.json();

        if (!data.success) {
          if (statusEl) {
            statusEl.textContent = data.message || 'Unable to verify room availability.';
            statusEl.className = 'text-xs text-rose-500 mt-1';
          }
          return;
        }

        const availableIds = new Set((data.available_room_ids || []).map(Number));
        const currentSelected = roomSelect.value;
        let firstAvailableVal = '';
        let availableCount = 0;

        Array.from(roomSelect.options).forEach(opt => {
          if (!opt.value) return;
          const rId = Number(opt.value);
          const baseLabel = opt.dataset.label || opt.textContent;

          if (availableIds.has(rId)) {
            opt.hidden = false;
            opt.disabled = false;
            opt.textContent = baseLabel;
            opt.className = '';
            availableCount++;
            if (!firstAvailableVal) firstAvailableVal = opt.value;
          } else {
            opt.hidden = false;
            opt.disabled = true;
            opt.textContent = `${baseLabel} — (Booked / Unavailable on selected dates)`;
            opt.className = 'text-slate-400 bg-slate-100';
          }
        });

        if (currentSelected && !availableIds.has(Number(currentSelected))) {
          roomSelect.value = firstAvailableVal;
          onWalkinRoomChange(false);
        } else if (!currentSelected && firstAvailableVal) {
          roomSelect.value = firstAvailableVal;
          onWalkinRoomChange(false);
        } else {
          calcWalkin();
        }

        if (statusEl) {
          if (availableCount === 0) {
            statusEl.textContent = 'Fully booked on selected dates.';
            statusEl.className = 'text-xs text-rose-500 font-bold mt-1';
          } else {
            statusEl.textContent = `${availableCount} room(s) available for selected dates.`;
            statusEl.className = 'text-xs text-emerald-600 dark:text-emerald-400 font-semibold mt-1';
          }
        }
      } catch (err) {
        if (statusEl) {
          statusEl.textContent = 'Network error checking availability.';
          statusEl.className = 'text-xs text-rose-500 mt-1';
        }
      }
    }

    function onWalkinRoomChange(shouldReloadAvail = false) {
      const roomSelect = document.getElementById('wi_room_id');
      const guestsEl = document.getElementById('wi_guests');
      const extraEl = document.getElementById('wi_extra_pax');
      if (!roomSelect || !guestsEl || !extraEl) return;

      const opt = roomSelect.options[roomSelect.selectedIndex];
      const type = (opt?.dataset?.type || 'standard').toLowerCase();
      const rule = WALKIN_PAX_RULES[type] || WALKIN_PAX_RULES.standard;

      if (type === 'family') {
        guestsEl.min = 1;
        guestsEl.max = 5;
        guestsEl.value = 5;
        extraEl.min = 0;
        extraEl.max = 0;
        extraEl.value = 0;
        extraEl.disabled = true;
        extraEl.classList.add('opacity-50', 'cursor-not-allowed');
      } else {
        extraEl.disabled = false;
        extraEl.classList.remove('opacity-50', 'cursor-not-allowed');
        guestsEl.min = 1;
        guestsEl.max = rule.baseCap;
        extraEl.min = 0;
        extraEl.max = rule.maxExtra;

        if (parseInt(guestsEl.value || '0', 10) > rule.baseCap) {
          guestsEl.value = rule.defaultGuests;
        }
        if (parseInt(extraEl.value || '0', 10) > rule.maxExtra) {
          extraEl.value = 0;
        }
      }

      enforceWalkinPaxRules(false);
      if (shouldReloadAvail) {
        loadWalkinAvailableRooms();
      }
    }

    function enforceWalkinPaxRules(triggerAvailReload = false) {
      const roomSelect = document.getElementById('wi_room_id');
      const guestsEl = document.getElementById('wi_guests');
      const extraEl = document.getElementById('wi_extra_pax');
      const ruleTextEl = document.getElementById('wi_pax_rule_text');
      const warnTextEl = document.getElementById('wi_pax_warn_text');
      if (!roomSelect || !guestsEl || !extraEl) return;

      const opt = roomSelect.options[roomSelect.selectedIndex];
      const type = (opt?.dataset?.type || '').toLowerCase();
      const rule = WALKIN_PAX_RULES[type] || WALKIN_PAX_RULES.standard;

      if (ruleTextEl) {
        ruleTextEl.textContent = opt && opt.value ? rule.label : 'Select a room to view capacity & extra pax rules.';
      }

      let g = parseInt(guestsEl.value || '1', 10);
      let e = parseInt(extraEl.value || '0', 10);
      let warning = '';

      if (isNaN(g) || g < 1) g = 1;
      if (isNaN(e) || e < 0) e = 0;

      if (type === 'family') {
        if (g > 5) {
          g = 5;
          warning = 'Family Room max capacity is 5 guests.';
        }
        e = 0;
        extraEl.value = 0;
      } else {
        if (g > rule.baseCap) {
          g = rule.baseCap;
          warning = `Max base guests for ${type.toUpperCase()} is ${rule.baseCap}. Use Additional Pax for extra guests.`;
        }
        if (e > rule.maxExtra) {
          e = rule.maxExtra;
          warning = `Max additional pax for ${type.toUpperCase()} is ${rule.maxExtra}.`;
        }
        if (g + e > rule.maxCap) {
          e = Math.max(0, rule.maxCap - g);
          warning = `Total guests cannot exceed ${rule.maxCap} pax.`;
        }
      }

      guestsEl.value = g;
      extraEl.value = e;

      if (warnTextEl) {
        if (warning) {
          warnTextEl.textContent = warning;
          warnTextEl.classList.remove('hidden');
        } else {
          warnTextEl.textContent = '';
          warnTextEl.classList.add('hidden');
        }
      }

      calcWalkin();
      if (triggerAvailReload) {
        loadWalkinAvailableRooms();
      }
    }

    function calcWalkin() {
      const roomSelect = document.getElementById('wi_room_id');
      const ci = document.getElementById('wi_checkin')?.value;
      const co = document.getElementById('wi_checkout')?.value;
      const extraPax = parseInt(document.getElementById('wi_extra_pax')?.value || '0', 10);

      let nights = 1;
      if (ci && co && co > ci) {
        const d1 = new Date(ci);
        const d2 = new Date(co);
        nights = Math.max(1, Math.round((d2 - d1) / (1000 * 60 * 60 * 24)));
      }

      const opt = roomSelect?.options[roomSelect.selectedIndex];
      const rate = parseFloat(opt?.dataset?.rate || '0');
      const type = (opt?.dataset?.type || 'standard').toLowerCase();
      const rule = WALKIN_PAX_RULES[type] || WALKIN_PAX_RULES.standard;

      const extraTotal = extraPax * rule.extraRate * nights;
      const grandTotal = (rate * nights) + extraTotal;

      const nightsEl = document.getElementById('wi_nights_display');
      const extraEl = document.getElementById('wi_extra_display');
      const totalEl = document.getElementById('wi_total_display');

      if (nightsEl) nightsEl.textContent = nights;
      if (extraEl) extraEl.textContent = '₱' + extraTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
      if (totalEl) totalEl.textContent = '₱' + grandTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
    }

    function openMgrPanel(panelId) {
      document.querySelectorAll('.mgr-panel').forEach(el => el.classList.add('hidden'));
      document.getElementById(panelId)?.classList.remove('hidden');

      document.querySelectorAll('.mgr-tab-btn').forEach(btn => {
        btn.classList.remove('mgr-active-pill');
      });
      const activeBtn = document.getElementById('tabBtn-' + panelId);
      if (activeBtn) {
        activeBtn.classList.add('mgr-active-pill');
      }
      localStorage.setItem('bv_mgr_active_tab', panelId);

      if (panelId === 'panelWalkin') {
        initWalkinDates();
        onWalkinRoomChange(false);
      }
    }

    const urlTab   = new URLSearchParams(window.location.search).get('tab');
    const savedTab = urlTab || localStorage.getItem('bv_mgr_active_tab');
    if (savedTab && document.getElementById(savedTab)) openMgrPanel(savedTab);
    function openMgrQrModal(ref, guestName, amountDue, bookingId = 0) {
      document.getElementById('mgrQrGuestInfo').textContent = `${ref} • ${guestName}`;
      document.getElementById('mgrQrDueHighlight').textContent = amountDue > 0
        ? `Total Fine / Balance Due: ₱${Number(amountDue).toLocaleString('en-US', { minimumFractionDigits: 2 })}`
        : 'Scan Official QR to Settle Fine or Balance';

      const form = document.getElementById('mgrSettleQrForm');
      if (bookingId > 0) {
        document.getElementById('mgrQrBookingId').value = bookingId;
        form.classList.remove('hidden');
      } else {
        form.classList.add('hidden');
      }

      const m = document.getElementById('mgrQrSettlementModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
    }

    function closeMgrQrModal() {
      const m = document.getElementById('mgrQrSettlementModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    function openNotifyStaffModal(bookingRef, guestName, roomCode, stage = 'due_checkout') {
      document.getElementById('nsBookingRef').value = bookingRef;
      document.getElementById('nsGuestName').value  = guestName;
      document.getElementById('nsRoomCode').value   = roomCode;
      document.getElementById('nsGuestLabel').textContent = guestName;
      document.getElementById('nsRoomLabel').textContent  = roomCode;
      document.getElementById('nsRefLabel').textContent   = bookingRef;
      document.getElementById('nsStageSelect').value      = stage;
      document.getElementById('nsFeedbackMsg').classList.add('hidden');
      updateNotifyStaffTemplate();

      const m = document.getElementById('notifyStaffModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
    }

    function closeNotifyStaffModal() {
      const m = document.getElementById('notifyStaffModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    function updateNotifyStaffTemplate() {
      const stage     = document.getElementById('nsStageSelect').value;
      const guestName = document.getElementById('nsGuestName').value;
      const roomCode  = document.getElementById('nsRoomCode').value;
      const ref       = document.getElementById('nsBookingRef').value;
      const titleEl   = document.getElementById('nsTitleInput');
      const bodyEl    = document.getElementById('nsBodyInput');

      if (stage === 'due_checkout') {
        titleEl.value = `TIME FOR CHECK-OUT: ${roomCode} — ${guestName}`;
        bodyEl.value  = `Guest ${guestName} (${ref}) in ${roomCode} is scheduled for Check-Out today. Please inspect the room for any Damage / No Smoking policy violations and prepare to shift ${roomCode} to Vacant Dirty (VD) once guest departs.`;
      } else if (stage === 'checked_in') {
        titleEl.value = `CHECKED-IN ACTIVE: ${roomCode} — ${guestName}`;
        bodyEl.value  = `Guest ${guestName} (${ref}) is now CHECKED IN at ${roomCode}. Room status is Occupied Clean (OC). Please provide in-stay housekeeping/concierge support and hold room lifecycle turnover until check-out.`;
      } else {
        titleEl.value = `CHECKED-OUT COMPLETED: ${roomCode} — ${guestName}`;
        bodyEl.value  = `Guest ${guestName} (${ref}) has officially CHECKED OUT of ${roomCode}. Please update ${roomCode} lifecycle from Vacant Dirty (VD) -> Cleaning -> Inspection (VC) -> Vacant & Ready (VR/VCI).`;
      }
    }

    function lockNotifiedButton(ref) {
      if (!ref) return;
      document.querySelectorAll(`[data-notify-ref="${CSS.escape(ref)}"]`).forEach(btnEl => {
        btnEl.disabled = true;
        btnEl.textContent = btnEl.textContent.includes(':')
          ? btnEl.textContent.replace(/^Notify Staff:/, ' Notified:')
          : ' Notified';
        btnEl.className = btnEl.classList.contains('w-full')
          ? 'block w-full bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 border border-emerald-500/40 cursor-not-allowed px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow transition'
          : 'bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 border border-emerald-500/40 cursor-not-allowed px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow transition';
      });
    }

    (function restoreSessionNotifiedButtons() {
      const notifiedList = JSON.parse(sessionStorage.getItem('bv_mgr_notified_refs') || '[]');
      notifiedList.forEach(ref => lockNotifiedButton(ref));
    })();

    async function submitNotifyStaffForm(e) {
      e.preventDefault();
      const btn = document.getElementById('nsSubmitBtn');
      const msg = document.getElementById('nsFeedbackMsg');
      const bookingRef = document.getElementById('nsBookingRef').value;

      btn.disabled = true;
      btn.textContent = 'Sending Alert...';

      const body = new URLSearchParams({
        action: 'manager_send_notif',
        booking_ref: bookingRef,
        title: document.getElementById('nsTitleInput').value,
        body: document.getElementById('nsBodyInput').value
      });

      try {
        const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
        const data = await res.json();
        msg.classList.remove('hidden');
        if (data.error) {
          msg.className = 'text-sm font-bold text-rose-500';
          msg.textContent = data.error;
        } else {
          const notifiedList = JSON.parse(sessionStorage.getItem('bv_mgr_notified_refs') || '[]');
          if (!notifiedList.includes(bookingRef)) {
            notifiedList.push(bookingRef);
            sessionStorage.setItem('bv_mgr_notified_refs', JSON.stringify(notifiedList));
          }
          lockNotifiedButton(bookingRef);

          msg.className = 'text-sm font-bold text-emerald-500';
          msg.textContent = 'Staff notified. Guest Name and Room alert is now live on Front Desk Dashboard.';
          setTimeout(() => closeNotifyStaffModal(), 1100);
        }
      } catch (err) {
        msg.classList.remove('hidden');
        msg.className = 'text-sm font-bold text-rose-500';
        msg.textContent = 'Network error. Please try again.';
      } finally {
        btn.disabled = false;
        btn.textContent = 'Send Alert to Staff →';
      }
    }

    function openCancelModal(bookingId, ref, downpayment, checkInDate = '') {
      document.getElementById('cancelBookingId').value = bookingId;
      document.getElementById('cancelModalRef').textContent = ref;

      const statusSelect = document.querySelector('#cancelModal select[name="refund_status"]');
      let refundVal = Number(downpayment || 0);
      if (statusSelect) statusSelect.value = 'refunded';

      if (checkInDate) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const ci = new Date(checkInDate + 'T00:00:00');
        const daysPrior = Math.round((ci - today) / (1000 * 60 * 60 * 24));
        if (daysPrior < 3) {
          refundVal = 0;
          if (statusSelect) statusSelect.value = 'non_refundable';
          document.getElementById('cancelModalRef').textContent = `${ref} • ${daysPrior} day(s) prior (< 3 days = Non-Refundable)`;
        }
      }

      document.getElementById('cancelRefundAmount').value = refundVal.toFixed(2);
      const m = document.getElementById('cancelModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
    }
    function closeCancelModal() {
      const m = document.getElementById('cancelModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    function openMgrConfirmModal(action, bookingId, title, message) {
      document.getElementById('mgrConfirmAction').value      = action;
      document.getElementById('mgrConfirmBookingId').value   = bookingId;
      document.getElementById('mgrConfirmTitle').textContent   = title;
      document.getElementById('mgrConfirmMessage').textContent = message;

      const pwdWrap  = document.getElementById('mgrConfirmPasswordWrap');
      const pwdInput = document.getElementById('mgrConfirmPassword');
      const needsPwd = (action === 'approve_fine' || action === 'reject_fine');

      if (pwdWrap && pwdInput) {
        pwdInput.value = '';
        if (needsPwd) {
          pwdWrap.classList.remove('hidden');
          pwdInput.required = true;
          setTimeout(() => pwdInput.focus(), 100);
        } else {
          pwdWrap.classList.add('hidden');
          pwdInput.required = false;
        }
      }

      const m = document.getElementById('mgrConfirmModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
    }

    function closeMgrConfirmModal() {
      const m = document.getElementById('mgrConfirmModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }
    function openForwardRepairModal(repairId, roomCode) {
      document.getElementById('fwdRepairIdInput').value = repairId;
      const noteField = document.getElementById('repNote_' + repairId);
      document.getElementById('fwdRepairNotesInput').value = noteField ? noteField.value.trim() : '';
      document.getElementById('fwdRepairDesc').textContent =
        `Enter your Manager password to confirm and forward the major repair request for ${roomCode} to the Owner.`;

      const pwdInput = document.getElementById('fwdRepairPassword');
      if (pwdInput) {
        pwdInput.type = 'password';
        pwdInput.value = '';
        const toggleBtn = pwdInput.nextElementSibling;
        if (toggleBtn) toggleBtn.textContent = 'Show';
      }

      const m = document.getElementById('mgrForwardRepairModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
      setTimeout(() => pwdInput?.focus(), 100);
    }

    function closeForwardRepairModal() {
      const m = document.getElementById('mgrForwardRepairModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    let lastMgrCheckoutSignature = null;
    async function syncManagerLiveState() {
      try {
        const [res, msgRes] = await Promise.all([
          fetch('/bella_vista/public/realtime_api.php?action=manager_dashboard_state&t=' + Date.now(), { cache: 'no-store' }),
          fetch('/bella_vista/public/realtime_api.php?action=manager_messages_state&t=' + Date.now(), { cache: 'no-store' })
        ]);
        const data = await res.json();
        const msgData = await msgRes.json();
        if (!data.success) return;

        const qrAlerts = (msgData.notifications || []).filter(n =>
          Number(n.is_read) === 0 &&
          (String(n.title || '').includes('QR Fine/Balance Payment') || String(n.body || '').includes('QR payment Ref'))
        );

        const sig = (data.checkout_signature || '') + '|' + qrAlerts.map(x => x.notif_id).join(',');
        if (lastMgrCheckoutSignature !== null && lastMgrCheckoutSignature !== sig) {
          const hasOpenModal = ['mgrConfirmModal', 'mgrForwardRepairModal', 'notifyStaffModal', 'cancelModal', 'mgrQrSettlementModal', 'mgrOfficialReceiptModal', 'mgrResultModal', 'mgrSchedulePopupModal']
            .some(id => {
              const el = document.getElementById(id);
              return el && !el.classList.contains('hidden');
            });
          const isTyping = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName);

          if (!hasOpenModal && !isTyping) {
            sessionStorage.setItem('bv_mgr_scroll_y', String(window.scrollY));
            window.location.reload();
          }
        }
        lastMgrCheckoutSignature = sig;
      } catch (e) {}
    }

    window.addEventListener('DOMContentLoaded', () => {
      const savedY = sessionStorage.getItem('bv_mgr_scroll_y');
      if (savedY !== null) {
        window.scrollTo({ top: parseInt(savedY, 10), behavior: 'instant' });
        sessionStorage.removeItem('bv_mgr_scroll_y');
      }
    });

    syncManagerLiveState();
    setInterval(syncManagerLiveState, 3000);
  </script>
</body>
</html>