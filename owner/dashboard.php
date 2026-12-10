<?php
require '../config/session.php';
startRoleSession('owner');
if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    header("Location: ../public/staff_login.php");
    exit;
}
require '../config/db.php';
require_once '../config/vault_helper.php';
require_once '../config/owner_report_period.php';
require_once '../config/security_deposit.php';
ensureSecurityDepositSchema($pdo);

// === HANDLE OWNER MAJOR REPAIR APPROVALS (TRIGGERS 'UNDER MAINTENANCE' ON WEBSITE) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['owner_repair_action'])) {
    $repAct     = $_POST['owner_repair_action'];
    $repair_id  = (int)($_POST['repair_id'] ?? 0);
    $ownerNotes = trim($_POST['owner_notes'] ?? 'Approved by Owner. Room placed Under Maintenance.');
    $ownerId    = $_SESSION['owner_id'] ?? null;

    if ($repAct === 'approve_major_repair' && $repair_id > 0) {
        $authPwd = $_POST['auth_password'] ?? '';
        $ownStmt = $pdo->prepare("SELECT COALESCE(NULLIF(password, ''), password_hash) AS pwd FROM users WHERE user_id = ? AND LOWER(role) = 'owner' LIMIT 1");
        $ownStmt->execute([(int)$ownerId]);
        $ownRow  = $ownStmt->fetch(PDO::FETCH_ASSOC);

        if (!$ownRow || (!password_verify($authPwd, (string)$ownRow['pwd']) && !hash_equals((string)$ownRow['pwd'], (string)$authPwd))) {
            header("Location: /bella_vista/owner/dashboard.php?error=" . urlencode("Incorrect Owner password. Major repair approval was cancelled."));
            exit;
        }

        $repStmt = $pdo->prepare("SELECT * FROM major_repair_requests WHERE repair_id = ? AND status = 'pending_owner' LIMIT 1");
        $repStmt->execute([$repair_id]);
        $rep = $repStmt->fetch(PDO::FETCH_ASSOC);

        if ($rep) {
            $pdo->prepare("
                UPDATE major_repair_requests
                SET status = 'approved_maintenance',
                    owner_id = ?,
                    owner_notes = ?,
                    owner_approved_at = NOW()
                WHERE repair_id = ?
            ")->execute([$ownerId, $ownerNotes, $repair_id]);

            // TSAKA PA LANG i-lock ang room bilang 'maintenance' para ma-disable sa index.php at guest_home.php
            $pdo->prepare("
                UPDATE rooms
                SET status = 'maintenance',
                    housekeeping_status = 'OOO',
                    housekeeping_notes = ?,
                    housekeeping_updated_at = NOW()
                WHERE room_id = ?
            ")->execute(["Under Maintenance (Owner Approved): " . $rep['issue_description'], $rep['room_id']]);

            header("Location: /bella_vista/owner/dashboard.php?msg=" . urlencode("{$rep['room_code']} is now APPROVED for Major Repair and locked as UNDER MAINTENANCE on index.php & guest_home.php."));
            exit;
        }
    } elseif ($repAct === 'complete_major_repair' && $repair_id > 0) {
        $repStmt = $pdo->prepare("SELECT * FROM major_repair_requests WHERE repair_id = ? AND status = 'approved_maintenance' LIMIT 1");
        $repStmt->execute([$repair_id]);
        $rep = $repStmt->fetch(PDO::FETCH_ASSOC);

        if ($rep) {
            $pdo->prepare("UPDATE major_repair_requests SET status = 'resolved', resolved_at = NOW() WHERE repair_id = ?")->execute([$repair_id]);
            $pdo->prepare("UPDATE rooms SET status = 'available', housekeeping_status = 'VR', housekeeping_notes = 'Major repair completed. Vacant & Ready (VR).', housekeeping_updated_at = NOW() WHERE room_id = ?")->execute([$rep['room_id']]);

            header("Location: /bella_vista/owner/dashboard.php?msg=" . urlencode("{$rep['room_code']} repair completed and is now AVAILABLE again."));
            exit;
        }
    }
}

// === HANDLE OWNER TIER-2 HIGH-VALUE FINE APPROVAL / WAIVER (> ₱5,000.00) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['owner_fine_action'])) {
    $fineAct    = $_POST['owner_fine_action'];
    $booking_id = (int)($_POST['booking_id'] ?? 0);
    $authPwd    = $_POST['auth_password'] ?? '';
    $ownerNote  = trim($_POST['owner_fine_note'] ?? '');

    $ownStmt = $pdo->prepare("SELECT COALESCE(NULLIF(password, ''), password_hash) AS pwd FROM users WHERE user_id = ? AND LOWER(role) = 'owner' LIMIT 1");
    $ownStmt->execute([(int)$_SESSION['owner_id']]);
    $ownRow  = $ownStmt->fetch(PDO::FETCH_ASSOC);

    if (!$ownRow || (!password_verify($authPwd, (string)$ownRow['pwd']) && $authPwd !== (string)$ownRow['pwd'])) {
        header("Location: /bella_vista/owner/dashboard.php?error=" . urlencode("Incorrect Owner authentication password. High-value fine action cancelled."));
        exit;
    }

    $bStmt = $pdo->prepare("
        SELECT b.booking_id, b.booking_ref, b.guest_name, b.damage_fee, b.smoking_fine, r.room_id, r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.booking_id = ? LIMIT 1
    ");
    $bStmt->execute([$booking_id]);
    $bk = $bStmt->fetch(PDO::FETCH_ASSOC);

    if ($bk) {
        $rawFineTotal = (float)$bk['damage_fee'] + (float)$bk['smoking_fine'];
        $fmtAmt       = number_format($rawFineTotal, 2);

        try {
            $pdo->exec("ALTER TABLE bookings MODIFY COLUMN inspection_status VARCHAR(50) NOT NULL DEFAULT 'not_inspected'");
        } catch (Throwable $ignore) {}

        if ($fineAct === 'approve_tier2_fine') {
            $noteTag = $ownerNote !== '' ? " — {$ownerNote}" : '';
            $pdo->prepare("
                UPDATE bookings
                SET fine_approved = 1,
                    fine_settled = 0,
                    inspection_status = 'approved',
                    inspection_notes = CONCAT(COALESCE(inspection_notes, ''), ' [Owner Approved Tier-2 Fine (> ₱5,000): ₱{$fmtAmt}{$noteTag}]')
                WHERE booking_id = ?
            ")->execute([$booking_id]);

            $pdo->prepare("
                UPDATE rooms
                SET housekeeping_notes = ?, housekeeping_updated_at = NOW()
                WHERE room_id = ?
            ")->execute(["Owner APPROVED Tier-2 Damage/Violation Fine (₱{$fmtAmt}).", $bk['room_id']]);

            try {
                $pdo->prepare("
                    INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                    VALUES ('front_desk', ?, ?, ?, 0)
                ")->execute([
                    $bk['booking_ref'],
                    "Owner Approved High-Value Fine: {$bk['room_code']}",
                    "Owner APPROVED the Tier-2 ₱{$fmtAmt} damage/violation fine for {$bk['guest_name']} ({$bk['booking_ref']} in {$bk['room_code']}). Added to guest check-out bill."
                ]);
            } catch (Throwable $ignore) {}

            header("Location: /bella_vista/owner/dashboard.php?msg=" . urlencode("Tier-2 Fine of ₱{$fmtAmt} for {$bk['booking_ref']} ({$bk['room_code']}) APPROVED and added to guest Check-Out bill."));
            exit;
        } elseif ($fineAct === 'reject_tier2_fine') {
            $noteTag = $ownerNote !== '' ? " — {$ownerNote}" : '';
            $pdo->prepare("
                UPDATE bookings
                SET damage_fee = 0.00,
                    smoking_fine = 0.00,
                    fine_approved = 0,
                    fine_settled = 1,
                    inspection_status = 'rejected',
                    policy_violated = NULL,
                    inspection_notes = CONCAT(COALESCE(inspection_notes, ''), ' [Owner Waived/Rejected Tier-2 Fine (> ₱5,000): ₱{$fmtAmt}{$noteTag}]')
                WHERE booking_id = ?
            ")->execute([$booking_id]);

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
                "Owner Waived/Rejected Tier-2 Damage Fine (₱{$fmtAmt}). Room reverted to Vacant & Dirty (VD).",
                $bk['room_id']
            ]);

            try {
                $pdo->prepare("
                    INSERT INTO staff_notifications (target_role, booking_ref, title, body, is_read)
                    VALUES ('front_desk', ?, ?, ?, 0)
                ")->execute([
                    $bk['booking_ref'],
                    "Owner Waived High-Value Fine: {$bk['room_code']}",
                    "Owner WAIVED/REJECTED the Tier-2 ₱{$fmtAmt} damage/violation fine for {$bk['guest_name']} ({$bk['booking_ref']} in {$bk['room_code']}). No fine charged."
                ]);
            } catch (Throwable $ignore) {}

            header("Location: /bella_vista/owner/dashboard.php?msg=" . urlencode("Tier-2 Fine of ₱{$fmtAmt} for {$bk['booking_ref']} was WAIVED/REJECTED. Front Desk Staff notified."));
            exit;
        }
    }
}

// === HANDLE OWNER USER & VAULT ACTIONS ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['owner_user_action'])) {
    $act       = $_POST['owner_user_action'];
    $targetUid = (int)($_POST['target_user_id'] ?? 0);

    if ($targetUid > 0) {
        if ($act === 'update_role') {
            $newRole = $_POST['new_role'] ?? 'guest';
            if (in_array($newRole, ['guest', 'staff', 'manager', 'owner'], true)) {
                changeRoleUser($pdo, $targetUid, $newRole);
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&msg=" . urlencode("User Authority Role updated to " . strtoupper($newRole) . "."));
                exit;
            }
        } elseif ($act === 'reset_vault_password') {
            $newPass = trim($_POST['new_password'] ?? '');
            if (strlen($newPass) >= 4) {
                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                updateRoleUser($pdo, $targetUid, [
                    'password' => $newHash,
                    'password_hash' => $newHash,
                    'password_vault' => null
                ]);
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&msg=" . urlencode("User password updated securely."));
                exit;
            } else {
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&error=" . urlencode("New password must be at least 4 characters."));
                exit;
            }
        } elseif ($act === 'delete_user') {
            $authPwd = $_POST['auth_password'] ?? '';
            $ownerStmt = $pdo->prepare("SELECT COALESCE(NULLIF(password, ''), password_hash) AS pwd FROM users WHERE user_id = ? AND LOWER(role) = 'owner' LIMIT 1");
            $ownerStmt->execute([(int)$_SESSION['owner_id']]);
            $ownerRow = $ownerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$ownerRow || (!password_verify($authPwd, (string)$ownerRow['pwd']) && $authPwd !== (string)$ownerRow['pwd'])) {
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&error=" . urlencode("Incorrect Owner authentication password. User account was not removed."));
                exit;
            }

            if ($targetUid !== (int)$_SESSION['owner_id']) {
                deleteRoleUser($pdo, $targetUid, ['guest']);
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&msg=" . urlencode("Website user account deleted."));
                exit;
            } else {
                header("Location: /bella_vista/owner/dashboard.php?tab=usersVault&error=" . urlencode("You cannot delete your own active Owner account."));
                exit;
            }
        }
    }
}

// === 1. REPORT PERIOD FILTER ===
$reportPeriod = getOwnerReportPeriod($_GET);
$period = $reportPeriod['period'];
$periodLabel = $reportPeriod['label'];

$activeTab = $_GET['tab'] ?? 'analytics';
$validTabs = ['analytics', 'leaderboard', 'vipGuests', 'usersVault', 'paymentAudit'];
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'analytics';
}

$bookingDateWhere = "";
$reviewDateWhere  = "";
$curYear = (int)(new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y');

if ($reportPeriod['start'] instanceof DateTimeImmutable && $reportPeriod['end'] instanceof DateTimeImmutable) {
    $startSql = $pdo->quote($reportPeriod['start']->format('Y-m-d H:i:s'));
    $endSql = $pdo->quote($reportPeriod['end']->format('Y-m-d H:i:s'));
    $bookingDateWhere = " AND b.created_at >= {$startSql} AND b.created_at < {$endSql}";
    $reviewDateWhere = " WHERE created_at >= {$startSql} AND created_at < {$endSql}";
}

// === 2. TOP KPI METRICS (NET OF APPROVED CANCELLATION REFUNDS + APPROVED FINES) ===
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

$unread_mgr_msgs = 0;
try {
    $unread_mgr_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE recipient_role = 'owner' AND is_read = 0")->fetchColumn();
} catch (PDOException $e) {
    $unread_mgr_msgs = 0;
}

// === 3. REVENUE SERIES FOR THE SELECTED REPORT PERIOD ===
$reportGroup = $period === 'year' ? 'MONTH(created_at)' : ($period === 'all' ? 'YEAR(created_at)' : 'DATE(created_at)');
$reportSeriesStmt = $pdo->query("
    SELECT {$reportGroup} AS bucket,
           COALESCE(SUM(CASE WHEN status IN ('confirmed', 'checked_in', 'checked_out') THEN (
               grand_total + CASE WHEN COALESCE(fine_approved, 0) = 1 THEN (COALESCE(damage_fee, 0) + COALESCE(smoking_fine, 0)) ELSE 0 END
           ) ELSE 0 END), 0)
           - COALESCE(SUM(CASE WHEN status = 'cancelled' AND refund_status = 'refunded' THEN refund_amount ELSE 0 END), 0) AS rev,
           COALESCE(SUM(CASE WHEN payment_verified = 1 AND status IN ('confirmed', 'checked_in', 'checked_out') THEN (
               downpayment + CASE
                   WHEN COALESCE(fine_paid_amount, 0) > 0 THEN COALESCE(fine_paid_amount, 0)
                   WHEN COALESCE(fine_approved, 0) = 1 AND COALESCE(fine_settled, 0) = 1 THEN (COALESCE(damage_fee, 0) + COALESCE(smoking_fine, 0))
                   ELSE 0
               END
           ) ELSE 0 END), 0)
           - COALESCE(SUM(CASE WHEN status = 'cancelled' AND refund_status = 'refunded' THEN refund_amount ELSE 0 END), 0) AS dp
    FROM bookings b
    WHERE 1=1 {$bookingDateWhere}
    GROUP BY bucket
    ORDER BY bucket ASC
");
$seriesByBucket = [];
foreach ($reportSeriesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $seriesByBucket[(string)$row['bucket']] = [
        'revenue' => max(0, (float)$row['rev']),
        'collected' => max(0, (float)$row['dp']),
    ];
}

$reportLabels = [];
$reportRevenueArr = [];
$reportCollectedArr = [];
if ($period === 'year') {
    for ($monthIndex = 1; $monthIndex <= 12; $monthIndex++) {
        $reportLabels[] = date('M', mktime(0, 0, 0, $monthIndex, 1));
        $bucket = (string)$monthIndex;
        $reportRevenueArr[] = $seriesByBucket[$bucket]['revenue'] ?? 0;
        $reportCollectedArr[] = $seriesByBucket[$bucket]['collected'] ?? 0;
    }
} elseif ($period === 'all') {
    foreach ($seriesByBucket as $yearBucket => $series) {
        $reportLabels[] = $yearBucket;
        $reportRevenueArr[] = $series['revenue'];
        $reportCollectedArr[] = $series['collected'];
    }
} else {
    for ($day = $reportPeriod['start']; $day < $reportPeriod['end']; $day = $day->modify('+1 day')) {
        $bucket = $day->format('Y-m-d');
        $reportLabels[] = $day->format('M j');
        $reportRevenueArr[] = $seriesByBucket[$bucket]['revenue'] ?? 0;
        $reportCollectedArr[] = $seriesByBucket[$bucket]['collected'] ?? 0;
    }
}

// === 4. REVENUE & BOOKINGS BY ROOM TYPE ===
$catStmt = $pdo->query("
    SELECT r.room_type,
           COUNT(b.booking_id) AS total_bookings,
           COALESCE(SUM(b.grand_total), 0) AS total_rev
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.status IN ('confirmed', 'checked_in', 'checked_out') {$bookingDateWhere}
    GROUP BY r.room_type
    ORDER BY total_rev DESC
");
$categoryBreakdown = $catStmt->fetchAll(PDO::FETCH_ASSOC);

// === 5. RESERVATION STATUS DISTRIBUTION ===
$statusStmt = $pdo->query("
    SELECT b.status, COUNT(*) AS cnt
    FROM bookings b
    WHERE 1=1 {$bookingDateWhere}
    GROUP BY b.status
");
$statusBreakdown = $statusStmt->fetchAll(PDO::FETCH_ASSOC);

// === 6. BEST-SELLING INDIVIDUAL ROOMS / VENUES LEADERBOARD ===
$bestSellerStmt = $pdo->query("
    SELECT r.room_code, r.room_type,
           COUNT(b.booking_id) AS bookings_count,
           COALESCE(SUM(b.grand_total), 0) AS revenue_generated
    FROM rooms r
    LEFT JOIN bookings b
      ON b.room_id = r.room_id
     AND b.status IN ('confirmed', 'checked_in', 'checked_out') {$bookingDateWhere}
    GROUP BY r.room_id, r.room_code, r.room_type
    ORDER BY revenue_generated DESC, bookings_count DESC
");
$bestSellerRooms = $bestSellerStmt->fetchAll(PDO::FETCH_ASSOC);
$topSeller = $bestSellerRooms[0] ?? null;

// === 7. HIGHEST STAR RATINGS PER SUITE CATEGORY ===
$topRatedCategories = [];
$recentReviews = [];
try {
    $revStmt = $pdo->query("
        SELECT room_category,
               ROUND(AVG(rating), 2) AS avg_rating,
               COUNT(*) AS review_count
        FROM room_reviews
        {$reviewDateWhere}
        GROUP BY room_category
        ORDER BY avg_rating DESC, review_count DESC
    ");
    $topRatedCategories = $revStmt->fetchAll(PDO::FETCH_ASSOC);

    $recRevStmt = $pdo->query("
        SELECT guest_name, room_category, rating, comment, created_at
        FROM room_reviews
        {$reviewDateWhere}
        ORDER BY created_at DESC
        LIMIT 4
    ");
    $recentReviews = $recRevStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $topRatedCategories = [];
    $recentReviews = [];
}

// === 8. TOP REPEAT GUESTS TRACKER ===
$vipGuests = $pdo->query("
    SELECT b.guest_name, b.guest_email,
           COUNT(*) AS stays,
           COALESCE(SUM(b.grand_total), 0) AS total_spent
    FROM bookings b
    WHERE b.status IN ('confirmed', 'checked_in', 'checked_out') {$bookingDateWhere}
    GROUP BY b.guest_email, b.guest_name
    ORDER BY total_spent DESC, stays DESC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

// === 9. RECENT PAYMENT, CANCELLATION & REFUND AUDIT ===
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

// === 10. ALL REGISTERED GUEST / WEBSITE USERS & PASSWORD VAULT ===
$all_website_users = $pdo->query("
    SELECT user_id, full_name, email, phone, role, password_vault
    FROM users
    WHERE LOWER(role) = 'guest'
    ORDER BY user_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$total_website_users = count($all_website_users);

$ownerRepairQueue = [];
try {
    $ownerRepairQueue = $pdo->query("
        SELECT * FROM major_repair_requests
        WHERE status IN ('pending_owner', 'approved_maintenance')
        ORDER BY FIELD(status, 'pending_owner', 'approved_maintenance'), created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignore) {}

// === TIER-2 ESCALATED HIGH-VALUE FINES (> ₱5,000.00) AWAITING OWNER APPROVAL ===
$tier2PendingFines = [];
try {
    $tier2PendingFines = $pdo->query("
        SELECT b.booking_id, b.booking_ref, b.guest_name, b.damage_fee, b.smoking_fine,
               b.policy_violated, b.inspection_notes, b.damage_proof_path, r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE COALESCE(b.fine_approved, 0) = 0
          AND COALESCE(b.inspection_status, '') != 'rejected'
          AND (COALESCE(b.damage_fee, 0) + COALESCE(b.smoking_fine, 0)) > 5000.00
        ORDER BY b.booking_id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignore) {}

if (($_GET['export'] ?? '') === 'csv') {
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to open the report download stream.');
    }

    $filenamePeriod = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $periodLabel), '-'));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bella-vista-owner-charts-' . $filenamePeriod . '.csv"');
    header('Cache-Control: no-store');
    fwrite($output, "\xEF\xBB\xBF");

    $safeCsvText = static function ($value): string {
        $text = (string)$value;
        return preg_match('/^\s*[=+\-@]/u', $text) ? "'" . $text : $text;
    };

    fputcsv($output, ['Monthly Revenue & Downpayments', $periodLabel]);
    fputcsv($output, ['Period', 'Confirmed Revenue (PHP)', 'Verified Downpayments (PHP)']);
    foreach ($reportLabels as $index => $label) {
        fputcsv($output, [
            $safeCsvText($label),
            (float)$reportRevenueArr[$index],
            (float)$reportCollectedArr[$index],
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['Revenue Share by Suite Category', $periodLabel]);
    fputcsv($output, ['Suite Category', 'Revenue (PHP)']);
    foreach ($categoryBreakdown as $row) {
        fputcsv($output, [
            $safeCsvText($row['room_type']),
            (float)$row['total_rev'],
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['Reservation Status Split', $periodLabel]);
    fputcsv($output, ['Reservation Status', 'Bookings']);
    foreach ($statusBreakdown as $row) {
        fputcsv($output, [
            $safeCsvText(strtoupper(str_replace('_', ' ', (string)$row['status']))),
            (int)$row['cnt'],
        ]);
    }
    fclose($output);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Owner Executive Dashboard | Bella Vista Hotel & Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    /* DEEP ROYAL AUBERGINE / IMPERIAL VIOLET-PLUM SHADE (#5E0670) — OWNER PORTAL */
    :root {
      --bg-primary: #F9F5FB;
      --bg-secondary: #EFE5F4;
      --bg-card: #FFFFFF;
      --text-primary: #220629;
      --text-secondary: #4D2159;
      --text-muted: #7C5287;
      --accent-primary: #5E0670;
      --accent-secondary: #7A0C91;
      --accent-gold: #6E0882;
      --border-subtle: rgba(94, 6, 112, 0.16);
      --nav-bg: rgba(25, 4, 31, 0.97);
    }

    [data-theme="dark"] {
      --bg-primary: #130517;
      --bg-secondary: #1D0922;
      --bg-card: #240C2B;
      --text-primary: #FAF3FC;
      --text-secondary: #DFC3E8;
      --text-muted: #AC84B8;
      --accent-primary: #DFB0ED;
      --accent-secondary: #B95ED1;
      --accent-gold: #E9C6F5;
      --border-subtle: rgba(223, 176, 237, 0.20);
      --nav-bg: rgba(18, 3, 22, 0.98);
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 15px;
      line-height: 1.6;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.35s ease, color 0.35s ease;
    }
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    ::-webkit-scrollbar { width: 8px; }
    ::-webkit-scrollbar-track { background: #130517; }
    ::-webkit-scrollbar-thumb { background: linear-gradient(180deg, #870CA1, #460354); border-radius: 99px; }

    .owner-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: border-color 0.3s ease, box-shadow 0.3s ease, background-color 0.3s ease;
    }
    /* Rich Royal Aubergine Gradient matching reference swatch */
    .owner-hero-gradient {
      background: linear-gradient(125deg, #32023D 0%, #570569 48%, #77098F 82%, #440352 100%);
    }
    .owner-table-head {
      background: linear-gradient(90deg, #380245 0%, #5B066E 55%, #75098C 100%);
    }
    .owner-gold-pill {
      background: linear-gradient(90deg, #E2B8F0 0%, #F5E3FA 100%);
      color: #2B0236;
    }
    .owner-plum-btn {
      background: linear-gradient(90deg, #520463 0%, #77098F 100%);
      color: #F6E6FA;
    }
    .sidebar-nav-btn.active {
      background: linear-gradient(90deg, #500461 0%, #73088A 100%);
      color: #FAF0FC;
      border-color: rgba(226, 184, 240, 0.48);
      box-shadow: 0 8px 20px -6px rgba(35, 2, 43, 0.55);
    }
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- TOP COMMAND NAVIGATION BAR (DEEP ROYAL AUBERGINE SHADE) -->
  <nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-[#DFB0ED]/20">
   <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 h-24 flex items-center justify-between gap-3">
      <!-- Brand Identity -->
      <a href="/bella_vista/owner/dashboard.php" class="flex items-center gap-3.5 shrink-0 group">
        <div class="w-16 h-16 rounded-full border-2 border-[#DFB0ED]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#DFB0ED]/25 transition shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <span class="font-serif text-2xl sm:text-3xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
          <span class="text-xs uppercase tracking-[0.22em] text-[#DFB0ED] block mt-1">Owner Executive Portal</span>
        </div>
      </a>
      <!-- Center Pill Navigation -->
      <div class="hidden xl:flex items-center gap-2.5 text-xs uppercase tracking-[0.12em] font-bold">
        <a href="/bella_vista/owner/dashboard.php"
           class="owner-gold-pill px-4 py-2 rounded-full inline-flex items-center gap-2 shadow-sm">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>
          </svg>
          <span>Executive Desk</span>
        </a>

        <a href="/bella_vista/owner/manage_staff.php"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#DFB0ED]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/>
          </svg>
          <span>Manage Staff</span>
        </a>

        <a href="/bella_vista/owner/payment_settings.php"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#DFB0ED]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/>
          </svg>
          <span>QR Settings</span>
        </a>

        <a href="/bella_vista/owner/activity_logs.php"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#DFB0ED]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
          </svg>
          <span>Activity Logs</span>
        </a>

        <a href="/bella_vista/owner/messages.php"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#DFB0ED]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
          </svg>
          <span>Manager Messages</span>
          <span id="ownerUnreadMgrBadge" class="<?= $unread_mgr_msgs > 0 ? '' : 'hidden' ?> px-2 py-0.5 rounded-full bg-[#E9C6F5] text-[#2B0236] text-xs font-extrabold"><?= $unread_mgr_msgs ?></span>
        </a>
      </div>

      <!-- Right Controls -->
      <div class="flex items-center gap-2.5 shrink-0">
        <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
                class="px-3.5 py-2 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 text-xs font-semibold flex items-center gap-1.5 transition">
          <svg class="w-4 h-4 text-[#E9C6F5]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>
          </svg>
          <span id="themeIcon">Light</span>
          <span id="themeLabel" class="hidden sm:inline">Mode</span>
        </button>

        <a href="/bella_vista/owner/logout.php"
           class="px-4 py-2 rounded-full border border-rose-300/45 bg-rose-500/20 hover:bg-rose-500/35 text-rose-100 hover:text-white text-xs font-bold uppercase tracking-wider transition">
          Logout
        </a>
      </div>
    </div>
  </nav>

  <!-- EXECUTIVE HERO BANNER WITH ROYAL AUBERGINE GRADIENT -->
  <header class="owner-hero-gradient text-white border-b border-[#DFB0ED]/25">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 py-9 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">
      <div class="flex items-center gap-5">
        <div class="w-20 h-20 rounded-full border-2 border-[#DFB0ED]/80 flex items-center justify-center bg-white/15 overflow-hidden p-1 shadow-xl shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E9C6F5] font-bold mb-1.5">
            <span class="w-2 h-2 rounded-full bg-[#E9C6F5] animate-pulse"></span>
            Owner Governance &bull; Executive Intelligence Desk (<?= htmlspecialchars($periodLabel) ?>)
          </div>
          <h1 class="text-3xl md:text-5xl font-bold leading-tight">
            Owner <span class="italic font-medium text-[#E9C6F5]">Executive</span> Dashboard
          </h1>
          <p class="text-sm text-[#ECD5F5] mt-1.5 max-w-2xl">
            Oversee resort-wide revenue performance, best-selling suites, guest star ratings, registered website users, password vault security, and financial audit logs.
          </p>
        </div>
      </div>

      <div class="flex flex-col sm:items-end gap-3">
        <div class="inline-flex items-center gap-2 rounded-full border border-[#DFB0ED]/35 bg-black/15 px-3.5 py-1.5 text-[10px] font-bold uppercase tracking-[0.16em] text-[#ECD5F5]">
          <span class="h-1.5 w-1.5 rounded-full bg-[#E9C6F5]"></span>
          Owner Portal
        </div>
      </div>
    </div>
  </header>

  <main class="max-w-[1480px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8 flex-1">

    <?php
      $own_success = trim($_GET['msg'] ?? $_GET['success'] ?? '');
      $own_error   = trim($_GET['error'] ?? '');
    ?>
    <?php if ($own_success !== '' || $own_error !== ''): ?>
      <div id="ownCenterNotifModal" class="fixed inset-0 z-[110] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
        <div class="relative w-full max-w-md rounded-3xl shadow-2xl border <?= $own_success !== '' ? 'border-[#DFB0ED]/50 bg-[#1F0A24] text-white' : 'border-rose-400/50 bg-rose-950 text-white' ?> p-7 text-center space-y-4">
          <div class="w-12 h-12 mx-auto rounded-full flex items-center justify-center <?= $own_success !== '' ? 'bg-[#77098F]/35 border border-[#DFB0ED] text-[#E9C6F5]' : 'bg-rose-500/20 border border-rose-400 text-rose-300' ?>">
            <?php if ($own_success !== ''): ?>
              <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <?php else: ?>
              <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <?php endif; ?>
          </div>
          <span class="block text-xs uppercase tracking-[0.24em] font-bold <?= $own_success !== '' ? 'text-[#E9C6F5]' : 'text-rose-300' ?>">
            <?= $own_success !== '' ? 'Executive Action Complete' : 'Executive Alert' ?>
          </span>
          <p class="text-sm font-semibold leading-relaxed">
            <?= htmlspecialchars($own_success !== '' ? $own_success : $own_error) ?>
          </p>
          <button type="button" onclick="document.getElementById('ownCenterNotifModal').remove()"
                  class="owner-gold-pill font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
            Acknowledge
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- OWNER MAJOR REPAIR APPROVALS & ACTIVE MAINTENANCE QUEUE -->
    <?php if (!empty($ownerRepairQueue)): ?>
      <div class="owner-card rounded-3xl border-2 border-amber-400/60 p-6 shadow-xl space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Executive Facility Control</span>
            <h2 class="text-2xl font-bold mt-0.5">Major Repair Approvals &amp; Under Maintenance Rooms</h2>
          </div>
          <span class="owner-gold-pill px-3.5 py-1 rounded-full text-xs font-extrabold uppercase"><?= count($ownerRepairQueue) ?> Item(s)</span>
        </div>

        <div class="space-y-3">
          <?php foreach ($ownerRepairQueue as $rep): ?>
            <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-col lg:flex-row lg:items-center justify-between gap-3">
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <span style="color: var(--accent-primary);" class="font-mono font-bold text-base"><?= htmlspecialchars($rep['room_code']) ?></span>
                  <?php if ($rep['status'] === 'pending_owner'): ?>
                    <span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-amber-400 text-[#2B0236]">Pending Your Approval (Still Bookable Online)</span>
                  <?php else: ?>
                    <span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-rose-600 text-white">Under Maintenance (Blocked on Website)</span>
                  <?php endif; ?>
                </div>
                <p class="text-xs mt-1"><strong>Staff Issue:</strong> <?= htmlspecialchars($rep['issue_description']) ?></p>
                <?php if (!empty($rep['manager_notes'])): ?>
                  <p style="color: var(--text-secondary);" class="text-xs mt-0.5"><strong>Manager Verification Note:</strong> <?= htmlspecialchars($rep['manager_notes']) ?></p>
                <?php endif; ?>
              </div>

              <?php if ($rep['status'] === 'pending_owner'): ?>
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                  <input type="text" id="ownerRepNote_<?= (int)$rep['repair_id'] ?>" placeholder="Owner approval note..."
                         style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                         class="border rounded-xl px-3.5 py-2 text-xs">
                  <button type="button"
                          onclick="openOwnerRepairAuthModal(<?= (int)$rep['repair_id'] ?>, '<?= htmlspecialchars($rep['room_code'], ENT_QUOTES) ?>')"
                          class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-5 py-2 rounded-full text-xs uppercase tracking-wider shadow whitespace-nowrap">
                    Approve &amp; Set Under Maintenance
                  </button>
                </div>
              <?php elseif ($rep['status'] === 'approved_maintenance'): ?>
                <form method="POST">
                  <input type="hidden" name="owner_repair_action" value="complete_major_repair">
                  <input type="hidden" name="repair_id" value="<?= (int)$rep['repair_id'] ?>">
                  <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-5 py-2 rounded-full text-xs uppercase tracking-wider shadow whitespace-nowrap">
                    ✓ Repair Completed (Re-open Room)
                  </button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>


    <!-- TIER-2 ESCALATED HIGH-VALUE FINES (> ₱5,000.00) QUEUE -->
    <?php if (!empty($tier2PendingFines)): ?>
      <div class="owner-card rounded-3xl border-2 border-rose-500/70 p-6 shadow-xl space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <span class="text-xs uppercase tracking-[0.22em] font-extrabold text-rose-400">Tier-2 Executive Escalation (&gt; &#8369;5,000.00)</span>
            <h2 class="text-2xl font-bold mt-0.5">High-Value Damage &amp; Violation Fines Awaiting Owner Decision</h2>
          </div>
          <span class="px-3.5 py-1 rounded-full text-xs font-extrabold uppercase bg-rose-600 text-white"><?= count($tier2PendingFines) ?> Escalated</span>
        </div>

        <div class="space-y-3">
          <?php foreach ($tier2PendingFines as $t2): ?>
            <?php $t2Total = (float)$t2['damage_fee'] + (float)$t2['smoking_fine']; ?>
            <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-col lg:flex-row lg:items-center justify-between gap-4">
              <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                  <span style="color: var(--accent-primary);" class="font-mono font-bold text-base"><?= htmlspecialchars($t2['booking_ref']) ?></span>
                  <span class="font-bold text-sm">&bull; <?= htmlspecialchars($t2['room_code']) ?> (<?= htmlspecialchars($t2['guest_name']) ?>)</span>
                  <span class="px-3 py-0.5 rounded-full text-xs font-extrabold bg-rose-500/20 text-rose-400 border border-rose-500/40">
                    Fine Amount: &#8369;<?= number_format($t2Total, 2) ?>
                  </span>
                </div>
                <?php if (!empty($t2['policy_violated'])): ?>
                  <p class="text-xs"><strong>Violation:</strong> <?= htmlspecialchars($t2['policy_violated']) ?></p>
                <?php endif; ?>
                <?php if (!empty($t2['inspection_notes'])): ?>
                  <p style="color: var(--text-secondary);" class="text-xs"><strong>Staff Notes:</strong> <?= htmlspecialchars($t2['inspection_notes']) ?></p>
                <?php endif; ?>
                <?php if (!empty($t2['damage_proof_path'])): ?>
                  <a href="/bella_vista/<?= htmlspecialchars($t2['damage_proof_path']) ?>" target="_blank"
                     style="color: var(--accent-gold);" class="inline-block text-xs underline font-bold mt-1">
                    View Damage Proof Photo
                  </a>
                <?php endif; ?>
              </div>

              <div class="flex flex-wrap items-center gap-2 shrink-0">
                <button type="button"
                        onclick="openOwnerTier2FineModal('approve_tier2_fine', <?= (int)$t2['booking_id'] ?>, '<?= htmlspecialchars($t2['booking_ref'], ENT_QUOTES) ?>', '<?= htmlspecialchars($t2['guest_name'], ENT_QUOTES) ?>', <?= $t2Total ?>)"
                        class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider shadow">
                  Approve Fine (&#8369;<?= number_format($t2Total, 2) ?>)
                </button>
                <button type="button"
                        onclick="openOwnerTier2FineModal('reject_tier2_fine', <?= (int)$t2['booking_id'] ?>, '<?= htmlspecialchars($t2['booking_ref'], ENT_QUOTES) ?>', '<?= htmlspecialchars($t2['guest_name'], ENT_QUOTES) ?>', <?= $t2Total ?>)"
                        class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider shadow">
                  Waive / Reject Fine
                </button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- 5 EXECUTIVE KPI SUMMARY CARDS -->
    <div class="grid sm:grid-cols-2 lg:grid-cols-5 gap-4">
      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#7A0C91]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Confirmed Revenue</p>
        <p id="kpiTotalRev" style="color: var(--accent-gold);" class="font-serif text-3xl font-bold mt-1">&#8369;<?= number_format($total_revenue, 2) ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5"><?= htmlspecialchars($periodLabel) ?></p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-emerald-500/80">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Verified Downpayments</p>
        <p id="kpiCollectedDp" class="font-serif text-3xl font-bold text-emerald-400 mt-1">&#8369;<?= number_format($collected_dp, 2) ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Collected via QR</p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#B95ED1]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Balance Due at Desk</p>
        <p id="kpiCollectibleBal" style="color: var(--accent-primary);" class="font-serif text-3xl font-bold mt-1">&#8369;<?= number_format($collectible_balance, 2) ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Receivable on Check-In</p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#5E0670]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Active Reservations</p>
        <p id="kpiActiveBookings" class="font-serif text-3xl font-bold mt-1"><?= $active_bookings ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Confirmed &amp; Checked-In</p>
      </div>

      <button type="button" onclick="switchOwnerTab('usersVault')" class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#DFB0ED] text-left hover:border-[#DFB0ED] transition">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Registered Guest Users</p>
        <p style="color: var(--accent-gold);" class="font-serif text-3xl font-bold mt-1"><?= $total_website_users ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Click to open Password Vault</p>
      </button>
    </div>

    <!-- LEFT SIDEBAR + RIGHT WORKSPACE COMMAND LAYOUT -->
    <div class="grid lg:grid-cols-12 gap-6 items-start">

      <!-- LEFT STICKY COMMAND SIDEBAR -->
      <aside class="lg:col-span-3 owner-card rounded-3xl p-5 shadow-lg lg:sticky lg:top-24 space-y-6">
        <div>
          <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.2em] font-bold px-3 mb-2.5">
            Executive Intelligence
          </p>
          <div class="space-y-1.5">
            <button type="button" data-tab-btn="analytics" onclick="switchOwnerTab('analytics')"
                    class="sidebar-nav-btn <?= $activeTab === 'analytics' ? 'active' : '' ?> w-full flex items-center justify-between px-3.5 py-3 rounded-2xl border border-transparent text-left text-sm font-semibold hover:bg-white/5 transition">
              <span class="flex items-center gap-3">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                </svg>
                <span>Revenue &amp; Charts</span>
              </span>
              <span class="text-xs font-bold opacity-75"><?= $curYear ?></span>
            </button>

            <button type="button" data-tab-btn="leaderboard" onclick="switchOwnerTab('leaderboard')"
                    class="sidebar-nav-btn <?= $activeTab === 'leaderboard' ? 'active' : '' ?> w-full flex items-center justify-between px-3.5 py-3 rounded-2xl border border-transparent text-left text-sm font-semibold hover:bg-white/5 transition">
              <span class="flex items-center gap-3">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/>
                </svg>
                <span>Best Sellers &amp; Ratings</span>
              </span>
              <span class="text-xs font-bold opacity-75"><?= count($bestSellerRooms) ?></span>
            </button>

            <button type="button" data-tab-btn="vipGuests" onclick="switchOwnerTab('vipGuests')"
                    class="sidebar-nav-btn <?= $activeTab === 'vipGuests' ? 'active' : '' ?> w-full flex items-center justify-between px-3.5 py-3 rounded-2xl border border-transparent text-left text-sm font-semibold hover:bg-white/5 transition">
              <span class="flex items-center gap-3">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/>
                </svg>
                <span>VIP Repeat Guests</span>
              </span>
              <span class="text-xs font-bold opacity-75"><?= count($vipGuests) ?></span>
            </button>
          </div>
        </div>

        <div style="border-color: var(--border-subtle);" class="pt-4 border-t">
          <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.2em] font-bold px-3 mb-2.5">
            Security &amp; Audit
          </p>
          <div class="space-y-1.5">
            <button type="button" data-tab-btn="usersVault" onclick="switchOwnerTab('usersVault')"
                    class="sidebar-nav-btn <?= $activeTab === 'usersVault' ? 'active' : '' ?> w-full flex items-center justify-between px-3.5 py-3 rounded-2xl border border-transparent text-left text-sm font-semibold hover:bg-white/5 transition">
              <span class="flex items-center gap-3">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                </svg>
                <span>Users &amp; Password Vault</span>
              </span>
              <span class="px-2 py-0.5 rounded-full bg-[#E9C6F5] text-[#2B0236] text-xs font-extrabold"><?= $total_website_users ?></span>
            </button>

            <button type="button" data-tab-btn="paymentAudit" onclick="switchOwnerTab('paymentAudit')"
                    class="sidebar-nav-btn <?= $activeTab === 'paymentAudit' ? 'active' : '' ?> w-full flex items-center justify-between px-3.5 py-3 rounded-2xl border border-transparent text-left text-sm font-semibold hover:bg-white/5 transition">
              <span class="flex items-center gap-3">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
                </svg>
                <span>Payment Audit Trail</span>
              </span>
              <span class="text-xs font-bold opacity-75"><?= count($recent_payments) ?></span>
            </button>
          </div>
        </div>

        <div style="border-color: var(--border-subtle);" class="pt-4 border-t">
          <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.2em] font-bold px-3 mb-2.5">
            Administrative Portals
          </p>
          <div class="space-y-1.5 text-sm font-semibold">
            <a href="/bella_vista/owner/manage_staff.php"
               class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-2xl hover:bg-white/5 transition">
              <span>Manage Staff &amp; Managers</span>
              <span style="color: var(--accent-gold);" class="text-xs font-bold">&rarr;</span>
            </a>
            <a href="/bella_vista/owner/payment_settings.php"
               class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-2xl hover:bg-white/5 transition">
              <span>QR Payment Settings</span>
              <span style="color: var(--accent-gold);" class="text-xs font-bold">&rarr;</span>
            </a>
            <a href="/bella_vista/owner/activity_logs.php"
               class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-2xl hover:bg-white/5 transition">
              <span>System Activity Logs</span>
              <span style="color: var(--accent-gold);" class="text-xs font-bold">&rarr;</span>
            </a>
          </div>
        </div>
      </aside>

      <!-- RIGHT WORKSPACE PANEL AREA -->
      <div class="lg:col-span-9 space-y-6">

        <!-- TAB 1: REVENUE & VISUAL ANALYTICS -->
        <section id="tabPanel_analytics" class="owner-tab-panel <?= $activeTab === 'analytics' ? '' : 'hidden' ?> space-y-6">
          <div class="owner-card rounded-3xl shadow-lg overflow-hidden">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap items-center justify-between gap-3">
              <div>
                <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Financial Performance</span>
                <h2 class="text-3xl font-bold mt-0.5">Revenue &amp; Financial Analytics</h2>
                <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Confirmed stay earnings and verified downpayments for <?= htmlspecialchars($periodLabel) ?></p>
              </div>
              <form method="GET" aria-label="Owner report filters" class="flex flex-wrap items-center gap-2 rounded-xl border border-white/15 bg-black/20 p-2.5">
                <input type="hidden" name="tab" value="analytics">
                <label for="ownerReportPeriod" class="sr-only">Report period</label>
                <select id="ownerReportPeriod" name="period" onchange="toggleOwnerReportInputs()"
                        class="rounded-lg border border-white/20 bg-[#2D1037] px-3 py-2 text-xs font-semibold text-white">
                  <option value="year" <?= $period === 'year' ? 'selected' : '' ?>>Yearly</option>
                  <option value="month" <?= $period === 'month' ? 'selected' : '' ?>>Monthly</option>
                  <option value="week" <?= $period === 'week' ? 'selected' : '' ?>>Weekly</option>
                  <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>All Time</option>
                </select>
                <div id="ownerReportYearField" class="<?= $period === 'year' ? '' : 'hidden' ?>">
                  <label for="ownerReportYear" class="sr-only">Year</label>
                  <input id="ownerReportYear" type="number" name="year" min="2000" max="<?= $curYear ?>" value="<?= (int)$reportPeriod['year'] ?>"
                         class="w-20 rounded-lg border border-white/20 bg-[#2D1037] px-2.5 py-2 text-xs font-semibold text-white">
                </div>
                <div id="ownerReportMonthField" class="<?= $period === 'month' ? '' : 'hidden' ?>">
                  <label for="ownerReportMonth" class="sr-only">Month</label>
                  <input id="ownerReportMonth" type="month" name="month" value="<?= htmlspecialchars($reportPeriod['month']) ?>"
                         class="rounded-lg border border-white/20 bg-[#2D1037] px-2.5 py-2 text-xs font-semibold text-white">
                </div>
                <div id="ownerReportWeekField" class="<?= $period === 'week' ? '' : 'hidden' ?>">
                  <label for="ownerReportWeek" class="sr-only">Week</label>
                  <input id="ownerReportWeek" type="week" name="week" value="<?= htmlspecialchars($reportPeriod['week']) ?>"
                         class="rounded-lg border border-white/20 bg-[#2D1037] px-2.5 py-2 text-xs font-semibold text-white">
                </div>
                <button type="submit" class="owner-gold-pill rounded-lg px-3.5 py-2 text-xs font-bold shadow transition hover:opacity-90">
                  Apply
                </button>
                <button type="submit" name="export" value="csv" aria-label="Download chart data CSV" title="Download chart data CSV"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-white/25 bg-white/10 px-3 py-2 text-xs font-bold text-white transition hover:bg-white/20">
                  <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0l4-4m-4 4l-4-4M5 17v3h14v-3"/>
                  </svg>
                  CSV
                </button>
              </form>
            </div>

            <div class="p-6 grid lg:grid-cols-12 gap-6">
              <div class="lg:col-span-12">
                <h3 class="text-lg font-bold mb-2">
                  <?= $period === 'year' ? 'Monthly' : (($period === 'month' || $period === 'week') ? 'Daily' : 'Yearly') ?>
                  Revenue &amp; Downpayments
                </h3>
                <div class="h-72">
                  <canvas id="monthlyRevenueBarChart"></canvas>
                </div>
              </div>

              <div class="lg:col-span-6 pt-4 border-t border-[var(--border-subtle)]">
                <h3 class="text-lg font-bold mb-1">Revenue Share by Suite Category</h3>
                <p style="color: var(--text-muted);" class="text-xs mb-3">Earnings distribution (<?= htmlspecialchars($periodLabel) ?>)</p>
                <div class="h-64 flex items-center justify-center">
                  <canvas id="categoryPieChart"></canvas>
                </div>
              </div>

              <div class="lg:col-span-6 pt-4 border-t border-[var(--border-subtle)]">
                <h3 class="text-lg font-bold mb-1">Reservation Status Split</h3>
                <p style="color: var(--text-muted);" class="text-xs mb-3">Confirmed vs. Pending &amp; Cancelled bookings</p>
                <div class="h-64 flex items-center justify-center">
                  <canvas id="statusPieChart"></canvas>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- TAB 2: BEST SELLERS & HIGHEST STAR RATINGS -->
        <section id="tabPanel_leaderboard" class="owner-tab-panel <?= $activeTab === 'leaderboard' ? '' : 'hidden' ?> space-y-6">
          <div class="owner-card rounded-3xl shadow-lg overflow-hidden">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap items-center justify-between gap-2">
              <div>
                <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Top Performers</span>
                <h2 class="text-3xl font-bold mt-0.5">Best-Selling Rooms &amp; Venues (<?= htmlspecialchars($periodLabel) ?>)</h2>
                <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Ranked by confirmed revenue generated and total booking volume</p>
              </div>
              <?php if ($topSeller && (float)$topSeller['revenue_generated'] > 0): ?>
                <span class="owner-gold-pill px-4 py-1.5 rounded-full text-xs font-extrabold shadow-sm">
                  Rank #1 Top Earner: <?= htmlspecialchars($topSeller['room_code']) ?>
                </span>
              <?php endif; ?>
            </div>

            <div class="p-6 space-y-4">
              <?php $maxRoomRev = max(1, (float)($bestSellerRooms[0]['revenue_generated'] ?? 1)); ?>
              <?php foreach ($bestSellerRooms as $idx => $rm): ?>
                <?php
                  $rev  = (float)$rm['revenue_generated'];
                  $cnt  = (int)$rm['bookings_count'];
                  $pct  = min(100, round(($rev / $maxRoomRev) * 100));
                ?>
                <div class="space-y-1.5">
                  <div class="flex items-center justify-between text-xs">
                    <div class="flex items-center gap-2.5">
                      <span style="color: var(--accent-gold);" class="font-bold uppercase tracking-wider">Rank #<?= $idx + 1 ?></span>
                      <span class="font-bold text-sm"><?= htmlspecialchars($rm['room_code']) ?></span>
                      <span style="color: var(--text-muted);">&bull; <?= htmlspecialchars($rm['room_type']) ?></span>
                    </div>
                    <div class="text-right">
                      <span style="color: var(--accent-gold);" class="font-bold text-sm">&#8369;<?= number_format($rev, 0) ?></span>
                      <span style="color: var(--text-muted);" class="ml-1.5">(<?= $cnt ?> <?= $cnt === 1 ? 'booking' : 'bookings' ?>)</span>
                    </div>
                  </div>
                  <div style="background-color: var(--bg-secondary);" class="w-full h-2.5 rounded-full overflow-hidden">
                    <div class="h-full rounded-full <?= $idx === 0 ? 'bg-gradient-to-r from-[#7A0C91] to-[#DFB0ED]' : 'bg-gradient-to-r from-[#520463] to-[#A63CC2]' ?>" style="width: <?= $pct ?>%"></div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="owner-card rounded-3xl shadow-lg overflow-hidden">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b">
              <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Guest Satisfaction</span>
              <h2 class="text-3xl font-bold mt-0.5">Highest Star-Rated Suites &amp; Guest Reviews</h2>
            </div>

            <div class="p-6 space-y-4">
              <?php if (empty($topRatedCategories)): ?>
                <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle); color: var(--text-muted);"
                     class="text-center py-8 text-xs rounded-2xl border border-dashed">
                  No guest star ratings recorded for <?= htmlspecialchars($periodLabel) ?> yet.
                </div>
              <?php else: ?>
                <div class="grid sm:grid-cols-2 gap-4">
                  <?php foreach ($topRatedCategories as $i => $tr): ?>
                    <?php
                      $catLabel  = ucfirst($tr['room_category']) . ($tr['room_category'] === 'event' ? ' Hall' : ' Suite');
                      $avg       = (float)$tr['avg_rating'];
                      $fullStars = (int)round($avg);
                      $starsStr  = str_repeat('&#9733;', $fullStars) . str_repeat('&#9734;', max(0, 5 - $fullStars));
                    ?>
                    <div style="background-color: var(--bg-secondary); border-color: <?= $i === 0 ? 'var(--accent-gold)' : 'var(--border-subtle)' ?>;"
                         class="p-4 rounded-2xl border flex items-center justify-between">
                      <div>
                        <div class="flex items-center gap-2">
                          <span class="font-bold text-sm"><?= htmlspecialchars($catLabel) ?></span>
                          <?php if ($i === 0): ?>
                            <span class="owner-gold-pill px-2.5 py-0.5 rounded-full text-xs font-extrabold uppercase">Guest Favorite</span>
                          <?php endif; ?>
                        </div>
                        <p style="color: var(--accent-gold);" class="text-sm leading-tight mt-0.5"><?= $starsStr ?></p>
                      </div>
                      <div class="text-right">
                        <p class="font-serif text-2xl font-bold"><?= number_format($avg, 1) ?> <span style="color: var(--text-muted);" class="text-xs font-sans font-normal">/ 5.0</span></p>
                        <p style="color: var(--text-muted);" class="text-xs"><?= (int)$tr['review_count'] ?> <?= (int)$tr['review_count'] === 1 ? 'review' : 'reviews' ?></p>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <?php if (!empty($recentReviews)): ?>
                <div style="border-color: var(--border-subtle);" class="pt-4 border-t space-y-2.5">
                  <p style="color: var(--text-muted);" class="text-xs font-bold uppercase tracking-wider">Latest Guest Feedback</p>
                  <div class="grid sm:grid-cols-2 gap-3">
                    <?php foreach ($recentReviews as $rr): ?>
                      <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="text-xs p-3.5 rounded-xl border">
                        <div class="flex justify-between font-semibold">
                          <span><?= htmlspecialchars($rr['guest_name']) ?> (<?= htmlspecialchars(ucfirst($rr['room_category'])) ?>)</span>
                          <span style="color: var(--accent-gold);"><?= str_repeat('&#9733;', (int)$rr['rating']) ?></span>
                        </div>
                        <p style="color: var(--text-secondary);" class="mt-1 line-clamp-2">"<?= htmlspecialchars($rr['comment']) ?>"</p>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </section>

        <!-- TAB 3: VIP REPEAT GUESTS TRACKER -->
        <section id="tabPanel_vipGuests" class="owner-tab-panel <?= $activeTab === 'vipGuests' ? '' : 'hidden' ?>">
          <div class="owner-card rounded-3xl shadow-lg overflow-hidden">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b flex items-center justify-between">
              <div>
                <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Loyalty Insights</span>
                <h2 class="text-3xl font-bold mt-0.5">Top Repeat Guests &amp; Highest Spenders (<?= htmlspecialchars($periodLabel) ?>)</h2>
                <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Identify loyal guests for VIP perks and repeat-stay privileges</p>
              </div>
              <span class="owner-gold-pill px-3.5 py-1 rounded-full text-xs font-extrabold"><?= count($vipGuests) ?> VIP Profiles</span>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-sm">
                <thead class="owner-table-head text-white text-xs uppercase tracking-wider">
                  <tr>
                    <th class="p-4">Rank</th>
                    <th class="p-4">Guest Name</th>
                    <th class="p-4">Email</th>
                    <th class="p-4">Confirmed Stays</th>
                    <th class="p-4">Total Spend</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border-subtle)]">
                  <?php if (empty($vipGuests)): ?>
                    <tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">No confirmed guest stays for this period yet.</td></tr>
                  <?php else: ?>
                    <?php foreach ($vipGuests as $k => $vg): ?>
                      <tr>
                        <td style="color: var(--accent-gold);" class="p-4 font-bold">#<?= $k + 1 ?></td>
                        <td class="p-4 font-semibold"><?= htmlspecialchars($vg['guest_name']) ?></td>
                        <td style="color: var(--text-muted);" class="p-4 text-xs"><?= htmlspecialchars($vg['guest_email']) ?></td>
                        <td class="p-4">
                          <span style="background-color: var(--bg-secondary); color: var(--accent-primary); border-color: var(--border-subtle);"
                                class="px-3 py-1 rounded-full text-xs font-bold border">
                            <?= (int)$vg['stays'] ?> <?= (int)$vg['stays'] === 1 ? 'Stay' : 'Stays' ?>
                          </span>
                        </td>
                        <td style="color: var(--accent-gold);" class="p-4 font-serif text-lg font-bold">&#8369;<?= number_format((float)$vg['total_spent'], 2) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- TAB 4: REGISTERED WEBSITE USERS & PASSWORD VAULT -->
        <section id="tabPanel_usersVault" class="owner-tab-panel <?= $activeTab === 'usersVault' ? '' : 'hidden' ?>">
          <div class="owner-card rounded-3xl shadow-lg overflow-hidden border border-[#DFB0ED]/25">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
              <div>
                <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Owner Authority Directory</span>
                <h2 class="text-3xl font-bold mt-0.5">Registered Website Users &amp; Password Vault</h2>
                <p style="color: var(--text-secondary);" class="text-xs mt-0.5">
                  Owner authentication password is required to unlock the encrypted Password Vault.
                </p>
              </div>

              <div class="flex flex-wrap items-center gap-2.5">
                <input type="text" id="ownerUserSearchInput" oninput="filterOwnerUsersTable()"
                       placeholder="Search Name, Email, Phone..."
                       style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                       class="border rounded-full px-4 py-2 text-xs w-60 focus:outline-none focus:border-[#DFB0ED]">
                <span class="owner-gold-pill px-4 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider">
                  <?= $total_website_users ?> Users
                </span>
              </div>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-left text-sm" id="ownerUsersTable">
                <thead class="owner-table-head text-white text-xs uppercase tracking-wider">
                  <tr>
                    <th class="p-4">Full Name</th>
                    <th class="p-4">Email</th>
                    <th class="p-4">Phone</th>
                    <th class="p-4">Authority Role</th>
                    <th class="p-4">Password Vault</th>
                    <th class="p-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border-subtle)]">
                  <?php if (empty($all_website_users)): ?>
                    <tr>
                      <td colspan="6" style="color: var(--text-muted);" class="p-6 text-center text-sm">No registered website users yet.</td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($all_website_users as $wu): ?>
                      <?php $wRole = strtolower($wu['role'] ?? 'guest'); ?>
                      <tr class="owner-user-row hover:bg-white/5 transition">
                        <td class="p-4 font-bold"><?= htmlspecialchars($wu['full_name']) ?></td>
                        <td style="color: var(--text-secondary);" class="p-4 text-xs font-medium"><?= htmlspecialchars($wu['email']) ?></td>
                        <td class="p-4 text-xs font-mono"><?= htmlspecialchars($wu['phone'] ?: '—') ?></td>
                        <td class="p-4">
                          <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                            <?= htmlspecialchars($wRole) ?>
                          </span>
                        </td>
                        <td class="p-4">
                          <span style="background-color: var(--bg-secondary); border-color: var(--border-subtle); color: var(--text-muted);"
                                class="inline-block font-mono text-xs px-3 py-1.5 rounded-lg border">
                            Protected &bull; Hidden
                          </span>
                        </td>
                        <td class="p-4 text-right">
                          <button type="button"
                                  onclick="openOwnerRemoveUserModal(<?= (int)$wu['user_id'] ?>, '<?= htmlspecialchars($wu['full_name'], ENT_QUOTES) ?>')"
                                  class="border border-rose-400/45 bg-rose-500/10 hover:bg-rose-600 text-rose-400 hover:text-white px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider transition">
                            Remove
                          </button>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- TAB 5: RECENT PAYMENT & RESERVATION AUDIT -->
        <section id="tabPanel_paymentAudit" class="owner-tab-panel <?= $activeTab === 'paymentAudit' ? '' : 'hidden' ?>">
          <div class="owner-card rounded-3xl shadow-lg overflow-hidden">
            <div style="border-color: var(--border-subtle);" class="p-6 border-b flex items-center justify-between">
              <div>
                <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Financial Verification</span>
                <h2 class="text-3xl font-bold mt-0.5">Recent Payment &amp; Reservation Audit</h2>
                <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Live overview of guest downpayment references, verification timestamps, and uploaded receipts.</p>
              </div>
              <span class="owner-gold-pill px-3.5 py-1 rounded-full text-xs font-extrabold"><?= count($recent_payments) ?> Records</span>
            </div>
            <div class="overflow-x-auto">
              <table class="w-full text-left text-sm">
                <thead class="owner-table-head text-white text-xs uppercase tracking-wider">
                  <tr>
                    <th class="p-4">Booking Ref</th>
                    <th class="p-4">Guest &amp; Room</th>
                    <th class="p-4">Payment Method &amp; Ref</th>
                    <th class="p-4">Downpayment</th>
                    <th class="p-4">Verification Audit</th>
                    <th class="p-4">Proof</th>
                  </tr>
                </thead>
                <tbody id="ownerAuditTableBody" class="divide-y divide-[var(--border-subtle)]">
                  <?php if (empty($recent_payments)): ?>
                    <tr><td colspan="6" style="color: var(--text-muted);" class="p-6 text-center">No booking payment records yet.</td></tr>
                  <?php else: ?>
                    <?php foreach ($recent_payments as $rp): ?>
                      <?php
                        $isCancelled   = ($rp['status'] === 'cancelled');
                        $isRefApproved = ($isCancelled && ($rp['refund_status'] ?? '') === 'refunded' && (float)($rp['refund_amount'] ?? 0) > 0);
                        $rpFineTotal   = ((int)($rp['fine_approved'] ?? 0) === 1) ? ((float)($rp['damage_fee'] ?? 0) + (float)($rp['smoking_fine'] ?? 0)) : 0.0;
                        $rpFinePaid    = ((int)($rp['fine_settled'] ?? 0) === 1);
                      ?>
                      <tr>
                        <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold"><?= htmlspecialchars($rp['booking_ref']) ?></td>
                        <td class="p-4">
                          <div class="font-semibold"><?= htmlspecialchars($rp['guest_name']) ?></div>
                          <div style="color: var(--text-muted);" class="text-xs"><?= htmlspecialchars($rp['room_code']) ?></div>
                        </td>
                        <td class="p-4 text-xs">
                          <div class="font-bold"><?= htmlspecialchars($rp['payment_method'] ?? 'GCash QR') ?></div>
                          <div style="color: var(--accent-gold);" class="font-mono">Ref: <?= htmlspecialchars($rp['payment_ref_no']) ?></div>
                          <?php if (!empty($rp['fine_payment_ref_no'])): ?>
                            <div class="font-mono text-amber-300 mt-0.5">Fine Ref: <?= htmlspecialchars($rp['fine_payment_ref_no']) ?></div>
                          <?php endif; ?>
                        </td>
                        <td class="p-4 font-bold <?= $isRefApproved ? 'text-rose-400' : 'text-emerald-400' ?>">
                          &#8369;<?= number_format((float)$rp['downpayment'], 2) ?>
                          <?php if ($rpFineTotal > 0): ?>
                            <span class="block text-[11px] font-extrabold <?= $rpFinePaid ? 'text-emerald-300' : 'text-amber-300' ?>">
                              + Fine: &#8369;<?= number_format($rpFineTotal, 2) ?> (<?= $rpFinePaid ? 'PAID' : 'UNPAID' ?>)
                            </span>
                          <?php endif; ?>
                          <?php if ($isRefApproved): ?>
                            <span class="block text-[11px] font-extrabold text-rose-400">Deducted Refund: -&#8369;<?= number_format((float)$rp['refund_amount'], 2) ?></span>
                          <?php endif; ?>
                        </td>
                        <td class="p-4 text-xs">
                          <?php if ($isRefApproved): ?>
                            <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-rose-500/20 text-rose-400">Cancelled &bull; Refund Approved</span>
                          <?php elseif ($isCancelled): ?>
                            <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-stone-500/20 text-stone-300">Cancelled &bull; Non-Refundable</span>
                          <?php elseif (!empty($rp['payment_verified'])): ?>
                            <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/15 text-emerald-400">Verified</span>
                            <?php if (!empty($rp['verified_at'])): ?>
                              <div style="color: var(--text-muted);" class="text-xs mt-1"><?= htmlspecialchars($rp['verified_at']) ?></div>
                            <?php endif; ?>
                          <?php else: ?>
                            <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-amber-500/15 text-amber-400">Pending Verification</span>
                          <?php endif; ?>
                        </td>
                        <td class="p-4 text-xs">
                          <?php if (!empty($rp['payment_proof_path'])): ?>
                            <a href="/bella_vista/<?= htmlspecialchars($rp['payment_proof_path']) ?>" target="_blank"
                               style="color: var(--accent-primary);"
                               class="underline font-semibold hover:opacity-80">View Receipt</a>
                          <?php else: ?>
                            <span style="color: var(--text-muted);" class="italic">None</span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </section>

      </div>
    </div>

  </main>

  <!-- Royal Aubergine Footer -->
  <footer class="bg-[#130517] text-white/80 border-t border-[#DFB0ED]/15 mt-12">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
      <div class="flex items-center gap-3.5">
        <div class="w-14 h-14 rounded-full border-2 border-[#DFB0ED]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-md shrink-0">
          <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <span class="font-serif text-lg sm:text-xl font-bold tracking-[0.16em] text-white">BELLA VISTA &bull; OWNER EXECUTIVE PORTAL</span>
      </div>
      <p class="text-[#AC84B8]">&copy; <?= date('Y') ?> Bella Vista Hotel &amp; Events Place. Executive Governance Suite.</p>
    </div>
  </footer>

  <!-- OWNER PASSWORD VAULT AUTHENTICATION MODAL -->
  <div id="ownerVaultVerifyModal" class="hidden fixed inset-0 z-[115] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold block">Owner Security Verification</span>
          <h3 class="font-serif text-xl font-bold">Unlock Password Vault</h3>
        </div>
        <button type="button" onclick="closeOwnerVaultModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form id="ownerVaultVerifyForm" class="p-6 space-y-4 text-sm">
        <input type="hidden" id="ownerVaultUserId">
        <p class="text-xs opacity-85">
          Enter your <strong>Owner Authentication Password</strong> to reveal the stored password of <strong id="ownerVaultUserName" class="text-[#DFB0ED]"></strong>.
        </p>
        <div id="ownerVaultErrorBox" class="hidden p-3 rounded-xl bg-rose-500/20 border border-rose-500 text-rose-400 text-xs font-bold"></div>
        <div>
          <label class="block text-xs font-bold uppercase mb-1">Owner Authentication Password *</label>
          <div class="relative">
            <input type="password" id="ownerVaultAuthPwd" required placeholder="Enter your Owner password"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-2.5 pr-14 text-sm">
            <button type="button" onclick="const i=document.getElementById('ownerVaultAuthPwd'); i.type=i.type==='password'?'text':'password'; this.textContent=i.type==='password'?'Show':'Hide';"
                    class="absolute inset-y-0 right-0 px-3.5 text-xs font-bold opacity-70 hover:opacity-100">
              Show
            </button>
          </div>
        </div>
        <div id="ownerVaultSuccessBox" class="hidden p-3.5 rounded-2xl bg-emerald-500/15 border border-emerald-500/40">
          <span class="text-xs uppercase font-bold text-emerald-400 block">Decrypted User Password</span>
          <span id="ownerVaultRevealedPwd" class="font-mono text-base font-extrabold select-all"></span>
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" onclick="closeOwnerVaultModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Close</button>
          <button type="submit" class="owner-gold-pill px-5 py-2 rounded-full text-xs font-extrabold uppercase">
            Verify &amp; Reveal
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- OWNER REMOVE USER AUTHENTICATION MODAL -->
  <div id="ownerRemoveUserModal" class="hidden fixed inset-0 z-[115] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-rose-300 font-bold block">Owner Security Verification</span>
          <h3 class="font-serif text-xl font-bold">Remove Website User</h3>
        </div>
        <button type="button" onclick="closeOwnerRemoveUserModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form method="POST" class="p-6 space-y-4 text-sm">
        <input type="hidden" name="owner_user_action" value="delete_user">
        <input type="hidden" name="target_user_id" id="ownerRemoveUserId">
        <p class="text-xs opacity-85">
          Enter your <strong>Owner Authentication Password</strong> to permanently remove <strong id="ownerRemoveUserName" class="text-[#DFB0ED]"></strong>.
        </p>
        <div>
          <label class="block text-xs font-bold uppercase mb-1">Owner Authentication Password *</label>
          <div class="relative">
            <input type="password" name="auth_password" id="ownerRemoveAuthPwd" required placeholder="Enter your Owner password"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-2.5 pr-14 text-sm">
            <button type="button" onclick="const i=document.getElementById('ownerRemoveAuthPwd'); i.type=i.type==='password'?'text':'password'; this.textContent=i.type==='password'?'Show':'Hide';"
                    class="absolute inset-y-0 right-0 px-3.5 text-xs font-bold opacity-70 hover:opacity-100">
              Show
            </button>
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" onclick="closeOwnerRemoveUserModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
          <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white px-5 py-2 rounded-full text-xs font-extrabold uppercase">
            Verify &amp; Remove
          </button>
        </div>
      </form>
    </div>
  </div>

 

  <!-- OWNER TIER-2 FINE AUTHENTICATION MODAL -->
  <div id="ownerTier2FineModal" class="hidden fixed inset-0 z-[115] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold block">Tier-2 Executive Authorization</span>
          <h3 id="ownerTier2ModalTitle" class="font-serif text-xl font-bold">Authorize High-Value Fine</h3>
        </div>
        <button type="button" onclick="closeOwnerTier2FineModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form method="POST" class="p-6 space-y-4 text-sm">
        <input type="hidden" name="owner_fine_action" id="ownerTier2ActionInput">
        <input type="hidden" name="booking_id" id="ownerTier2BookingIdInput">
        <p id="ownerTier2DescText" class="text-xs opacity-90 leading-relaxed"></p>
        <div>
          <label class="block text-xs font-bold uppercase mb-1">Executive Remark (Optional)</label>
          <input type="text" name="owner_fine_note" placeholder="e.g., Verified damaged glass table via photo proof"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-2 text-xs">
        </div>
        <div>
          <label class="block text-xs font-bold uppercase mb-1">Owner Authentication Password *</label>
          <input type="password" name="auth_password" id="ownerTier2AuthPwd" required placeholder="Enter your Owner password"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-2.5 text-sm">
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" onclick="closeOwnerTier2FineModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
          <button type="submit" id="ownerTier2SubmitBtn" class="owner-gold-pill px-5 py-2 rounded-full text-xs font-extrabold uppercase">
            Confirm Decision
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- OWNER MAJOR REPAIR PASSWORD MODAL -->
  <div id="ownerRepairAuthModal" class="hidden fixed inset-0 z-[115] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl border max-w-md w-full overflow-hidden shadow-2xl">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold block">Owner Security Verification</span>
          <h3 class="font-serif text-xl font-bold">Approve &amp; Set Under Maintenance</h3>
        </div>
        <button type="button" onclick="closeOwnerRepairAuthModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <form method="POST" class="p-6 space-y-4 text-sm">
        <input type="hidden" name="owner_repair_action" value="approve_major_repair">
        <input type="hidden" name="repair_id" id="ownerRepIdInput">
        <input type="hidden" name="owner_notes" id="ownerRepNotesInput">
        <p id="ownerRepDescText" class="text-xs opacity-90 leading-relaxed"></p>
        <div>
          <label class="block text-xs font-bold uppercase mb-1">Owner Authentication Password *</label>
          <div class="relative">
            <input type="password" name="auth_password" id="ownerRepAuthPwd" required placeholder="Enter your Owner password"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-2.5 pr-14 text-sm">
            <button type="button" onclick="const i=document.getElementById('ownerRepAuthPwd'); i.type=i.type==='password'?'text':'password'; this.textContent=i.type==='password'?'Show':'Hide';"
                    class="absolute inset-y-0 right-0 px-3.5 text-xs font-bold opacity-70 hover:opacity-100">
              Show
            </button>
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" onclick="closeOwnerRepairAuthModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
          <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white px-5 py-2 rounded-full text-xs font-extrabold uppercase">
            Confirm &amp; Set Maintenance
          </button>
        </div>
      </form>
    </div>
  </div>
  <!-- Global Center Floating Notification Container -->
  <div id="bvLiveCenterModal" class="hidden fixed inset-0 z-[110] items-center justify-center bg-black/75 backdrop-blur-sm p-4">
    <div class="relative w-full max-w-md bg-[#1F0A24] text-white border border-[#DFB0ED]/45 rounded-3xl shadow-2xl p-7 text-center space-y-4">
      <div class="w-16 h-16 mx-auto rounded-full border-2 border-[#DFB0ED]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg">
        <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
      </div>
      <span id="bvLiveModalTag" class="block text-xs uppercase tracking-[0.24em] text-[#E9C6F5] font-bold">Owner Executive Alert</span>
      <h3 id="bvLiveModalTitle" class="font-serif text-2xl font-bold"></h3>
      <p id="bvLiveModalBody" class="text-sm text-[#ECD5F5] leading-relaxed whitespace-pre-line"></p>
      <div id="bvLiveModalActions" class="pt-2 flex justify-center gap-2.5"></div>
    </div>
  </div>

  <script>
    // === SIDEBAR TAB SWITCHER ===
    function switchOwnerTab(tabKey) {
      document.querySelectorAll('.owner-tab-panel').forEach(p => p.classList.add('hidden'));
      const target = document.getElementById('tabPanel_' + tabKey);
      if (target) target.classList.remove('hidden');

      document.querySelectorAll('.sidebar-nav-btn').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-tab-btn') === tabKey);
      });

      const url = new URL(window.location.href);
      url.searchParams.set('tab', tabKey);
      window.history.replaceState({}, '', url.toString());
    }

    // === OWNER PASSWORD VAULT & USERS TABLE SCRIPTS ===
    function filterOwnerUsersTable() {
      const q = (document.getElementById('ownerUserSearchInput')?.value || '').toLowerCase();
      document.querySelectorAll('#ownerUsersTable .owner-user-row').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
      });
    }

    function openOwnerVaultModal(userId, fullName) {
      document.getElementById('ownerVaultUserId').value = userId;
      document.getElementById('ownerVaultUserName').textContent = fullName;
      document.getElementById('ownerVaultAuthPwd').value = '';
      document.getElementById('ownerVaultErrorBox').classList.add('hidden');
      document.getElementById('ownerVaultSuccessBox').classList.add('hidden');
      const m = document.getElementById('ownerVaultVerifyModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
      setTimeout(() => document.getElementById('ownerVaultAuthPwd').focus(), 100);
    }

    function closeOwnerVaultModal() {
      const m = document.getElementById('ownerVaultVerifyModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    document.getElementById('ownerVaultVerifyForm').addEventListener('submit', async function (e) {
      e.preventDefault();
      const userId  = document.getElementById('ownerVaultUserId').value;
      const authPwd = document.getElementById('ownerVaultAuthPwd').value;
      const errBox  = document.getElementById('ownerVaultErrorBox');
      const okBox   = document.getElementById('ownerVaultSuccessBox');

      const fd = new FormData();
      fd.append('target_user_id', userId);
      fd.append('auth_password', authPwd);

      const res  = await fetch('/bella_vista/owner/reveal_vault_password.php', { method: 'POST', body: fd });
      const data = await res.json();

      if (data.success) {
        errBox.classList.add('hidden');
        okBox.classList.remove('hidden');
        document.getElementById('ownerVaultRevealedPwd').textContent = data.password;
        const rowSpan = document.getElementById('vaultDisplay_' + userId);
        if (rowSpan) rowSpan.textContent = data.password;
      } else {
        okBox.classList.add('hidden');
        errBox.textContent = data.message || 'Authentication failed.';
        errBox.classList.remove('hidden');
      }
    });

    function openOwnerRemoveUserModal(userId, fullName) {
      document.getElementById('ownerRemoveUserId').value = userId;
      document.getElementById('ownerRemoveUserName').textContent = fullName;
      document.getElementById('ownerRemoveAuthPwd').value = '';
      const m = document.getElementById('ownerRemoveUserModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
      setTimeout(() => document.getElementById('ownerRemoveAuthPwd').focus(), 100);
    }

    function closeOwnerRemoveUserModal() {
      const m = document.getElementById('ownerRemoveUserModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

    function openOwnerTier2FineModal(action, bookingId, bookingRef, guestName, amount) {
      document.getElementById('ownerTier2ActionInput').value = action;
      document.getElementById('ownerTier2BookingIdInput').value = bookingId;
      document.getElementById('ownerTier2AuthPwd').value = '';
      const fmtAmt = '₱' + Number(amount || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const isApprove = (action === 'approve_tier2_fine');
      document.getElementById('ownerTier2ModalTitle').textContent = isApprove ? 'Approve Tier-2 Fine (> ₱5,000)' : 'Waive / Reject Tier-2 Fine';
      document.getElementById('ownerTier2DescText').textContent = isApprove
        ? `Confirm approval of ${fmtAmt} fine for ${guestName} (${bookingRef})? This will charge the guest on Check-Out and reflect in Confirmed Revenue.`
        : `Confirm waiving/rejecting the ${fmtAmt} fine for ${guestName} (${bookingRef})? The fine will be cleared to ₱0.00.`;
      const btn = document.getElementById('ownerTier2SubmitBtn');
      btn.className = isApprove
        ? 'bg-emerald-600 hover:bg-emerald-700 text-white px-5 py-2 rounded-full text-xs font-extrabold uppercase'
        : 'bg-rose-600 hover:bg-rose-700 text-white px-5 py-2 rounded-full text-xs font-extrabold uppercase';
      btn.textContent = isApprove ? 'Approve Fine' : 'Waive / Reject';
      const m = document.getElementById('ownerTier2FineModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
      setTimeout(() => document.getElementById('ownerTier2AuthPwd').focus(), 100);
    }

    function closeOwnerTier2FineModal() {
      const m = document.getElementById('ownerTier2FineModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }

function openOwnerRepairAuthModal(repairId, roomCode) {
      document.getElementById('ownerRepIdInput').value = repairId;
      const noteEl = document.getElementById('ownerRepNote_' + repairId);
      document.getElementById('ownerRepNotesInput').value = noteEl ? noteEl.value.trim() : '';
      document.getElementById('ownerRepDescText').textContent =
        `Enter your Owner password to approve major repair and lock ${roomCode} as Under Maintenance.`;
      const pwdEl = document.getElementById('ownerRepAuthPwd');
      if (pwdEl) {
        pwdEl.type = 'password';
        pwdEl.value = '';
      }
      const m = document.getElementById('ownerRepairAuthModal');
      m.classList.remove('hidden');
      m.classList.add('flex');
      setTimeout(() => pwdEl?.focus(), 100);
    }

    function closeOwnerRepairAuthModal() {
      const m = document.getElementById('ownerRepairAuthModal');
      m.classList.add('hidden');
      m.classList.remove('flex');
    }
    function toggleOwnerReportInputs() {
      const period = document.getElementById('ownerReportPeriod').value;
      document.getElementById('ownerReportYearField').classList.toggle('hidden', period !== 'year');
      document.getElementById('ownerReportMonthField').classList.toggle('hidden', period !== 'month');
      document.getElementById('ownerReportWeekField').classList.toggle('hidden', period !== 'week');
    }

    // === THEME SWITCHER ===
    function applyBvTheme(theme) {
      document.documentElement.setAttribute('data-theme', theme);
      localStorage.setItem('bv_owner_theme', theme);
      const icon = document.getElementById('themeIcon');
      const label = document.getElementById('themeLabel');
      if (icon && label) {
        icon.textContent = theme === 'dark' ? 'Light' : 'Dark';
        label.textContent = 'Mode';
      }
      updateChartThemeColors(theme);
    }
    function toggleBvTheme() {
      const current = document.documentElement.getAttribute('data-theme') || 'dark';
      applyBvTheme(current === 'dark' ? 'light' : 'dark');
    }

    // === REPORT CHARTS ===
    const reportLabels = <?= json_encode($reportLabels) ?>;
    const reportRevenueData = <?= json_encode($reportRevenueArr) ?>;
    const reportCollectedData = <?= json_encode($reportCollectedArr) ?>;

    const barChart = new Chart(document.getElementById('monthlyRevenueBarChart'), {
      type: 'bar',
      data: {
        labels: reportLabels,
        datasets: [
          {
            label: 'Confirmed Revenue (PHP)',
            data: reportRevenueData,
            backgroundColor: '#7A0C91',
            borderRadius: 6
          },
          {
            label: 'Verified Downpayments (PHP)',
            data: reportCollectedData,
            backgroundColor: '#DFB0ED',
            borderRadius: 6
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } }
        },
        scales: {
          y: {
            beginAtZero: true,
            ticks: {
              font: { size: 12 },
              callback: (v) => 'PHP ' + Number(v).toLocaleString()
            }
          },
          x: { ticks: { font: { size: 12 } } }
        }
      }
    });

    const catLabels = <?= json_encode(array_column($categoryBreakdown, 'room_type')) ?>;
    const catValues = <?= json_encode(array_map('floatval', array_column($categoryBreakdown, 'total_rev'))) ?>;

    const catChart = new Chart(document.getElementById('categoryPieChart'), {
      type: 'doughnut',
      data: {
        labels: catLabels.length ? catLabels : ['No Data'],
        datasets: [{
          data: catValues.length ? catValues : [1],
          backgroundColor: catValues.length
            ? ['#610673', '#DFB0ED', '#A63CC2', '#440352', '#E9C6F5']
            : ['#7C5287'],
          borderWidth: 2,
          borderColor: 'transparent'
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '58%',
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } }
        }
      }
    });

    const statusRaw    = <?= json_encode($statusBreakdown) ?>;
    const statusLabels = statusRaw.map(s => s.status.replace('_', ' ').toUpperCase());
    const statusCounts = statusRaw.map(s => Number(s.cnt));
    const statusColors = statusRaw.map(s => {
      if (s.status === 'confirmed') return '#4ADE80';
      if (s.status === 'checked_in') return '#B95ED1';
      if (s.status === 'checked_out') return '#E9C6F5';
      if (s.status === 'pending_verification') return '#FBBF24';
      return '#FB7185';
    });

    const statusChart = new Chart(document.getElementById('statusPieChart'), {
      type: 'pie',
      data: {
        labels: statusLabels.length ? statusLabels : ['No Data'],
        datasets: [{
          data: statusCounts.length ? statusCounts : [1],
          backgroundColor: statusCounts.length ? statusColors : ['#7C5287'],
          borderWidth: 2,
          borderColor: 'transparent'
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } }
        }
      }
    });

    function updateChartThemeColors(theme) {
      const textColor = theme === 'dark' ? '#DFC3E8' : '#4D2159';
      const gridColor = theme === 'dark' ? 'rgba(223, 176, 237, 0.14)' : 'rgba(94, 6, 112, 0.12)';

      [barChart, catChart, statusChart].forEach(ch => {
        if (!ch) return;
        ch.options.plugins.legend.labels.color = textColor;
        if (ch.options.scales?.x) {
          ch.options.scales.x.ticks.color = textColor;
          ch.options.scales.x.grid.color = gridColor;
        }
        if (ch.options.scales?.y) {
          ch.options.scales.y.ticks.color = textColor;
          ch.options.scales.y.grid.color = gridColor;
        }
        ch.update();
      });
    }

    applyBvTheme(localStorage.getItem('bv_owner_theme') || 'dark');

    function showCenterPopup(title, body, ctaHref = '', ctaLabel = 'View Details') {
      const modal = document.getElementById('bvLiveCenterModal');
      if (!modal) return;
      document.getElementById('bvLiveModalTitle').textContent = title;
      document.getElementById('bvLiveModalBody').textContent  = body;

      const actions = document.getElementById('bvLiveModalActions');
      actions.innerHTML = ctaHref
        ? `<a href="${ctaHref}" onclick="closeCenterPopup()" class="owner-gold-pill font-bold px-5 py-2.5 rounded-full text-xs uppercase tracking-wider">${ctaLabel}</a>
           <button type="button" onclick="closeCenterPopup()" class="border border-white/25 px-5 py-2.5 rounded-full text-xs font-semibold">Close</button>`
        : `<button type="button" onclick="closeCenterPopup()" class="owner-gold-pill font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider">Acknowledge</button>`;

      modal.classList.remove('hidden');
      modal.classList.add('flex');
    }

    function closeCenterPopup() {
      const modal = document.getElementById('bvLiveCenterModal');
      if (!modal) return;
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }

    function escHtml(str) {
      return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }
    function fmtMoney(num) {
      return '₱' + Number(num || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    let lastOwnerMsgCount = null;
    const reportQuery = <?= json_encode(http_build_query([
      'period' => $reportPeriod['period'],
      'year' => $reportPeriod['year'],
      'month' => $reportPeriod['month'],
      'week' => $reportPeriod['week'],
    ])) ?>;

    async function pollOwnerLiveState() {
      try {
        const [dashRes, omRes] = await Promise.all([
          fetch('/bella_vista/public/realtime_api.php?action=owner_dashboard_state&' + reportQuery + '&t=' + Date.now(), { cache: 'no-store' }),
          fetch('/bella_vista/public/realtime_api.php?action=om_messages_state&portal=owner&t=' + Date.now(), { cache: 'no-store' })
        ]);

        const dash = await dashRes.json();
        const omData = await omRes.json();

        if (dash.success) {
          document.getElementById('kpiTotalRev').textContent = fmtMoney(dash.total_revenue);
          document.getElementById('kpiCollectedDp').textContent = fmtMoney(dash.collected_dp);
          document.getElementById('kpiCollectibleBal').textContent = fmtMoney(dash.collectible_balance);
          document.getElementById('kpiActiveBookings').textContent = dash.active_bookings;

          const badge = document.getElementById('ownerUnreadMgrBadge');
          if (badge) {
            if (Number(dash.unread_mgr_msgs) > 0) {
              badge.textContent = dash.unread_mgr_msgs;
              badge.classList.remove('hidden');
            } else {
              badge.classList.add('hidden');
            }
          }

          const tbody = document.getElementById('ownerAuditTableBody');
          if (tbody && Array.isArray(dash.recent_payments)) {
            if (dash.recent_payments.length === 0) {
              tbody.innerHTML = '<tr><td colspan="6" style="color: var(--text-muted);" class="p-6 text-center">No booking payment records yet.</td></tr>';
            } else {
              tbody.innerHTML = dash.recent_payments.map(rp => {
                const fineTotal = Number(rp.fine_approved) === 1 ? (Number(rp.damage_fee || 0) + Number(rp.smoking_fine || 0)) : 0;
                const finePaid  = Number(rp.fine_settled) === 1;
                return `
                <tr>
                  <td style="color: var(--accent-primary);" class="p-4 font-mono font-bold">${escHtml(rp.booking_ref)}</td>
                  <td class="p-4">
                    <div class="font-semibold">${escHtml(rp.guest_name)}</div>
                    <div style="color: var(--text-muted);" class="text-xs">${escHtml(rp.room_code)}</div>
                  </td>
                  <td class="p-4 text-xs">
                    <div class="font-bold">${escHtml(rp.payment_method || 'GCash QR')}</div>
                    <div style="color: var(--accent-gold);" class="font-mono">Ref: ${escHtml(rp.payment_ref_no)}</div>${rp.fine_payment_ref_no ? `<div class="font-mono text-amber-300 mt-0.5">Fine Ref: ${escHtml(rp.fine_payment_ref_no)}</div>` : ''}
                  </td>
                  <td class="p-4 font-bold text-emerald-400">
                    ${fmtMoney(rp.downpayment)}${fineTotal > 0 ? `<span class="block text-[11px] font-extrabold ${finePaid ? 'text-emerald-300' : 'text-amber-300'}">+ Fine: ${fmtMoney(fineTotal)} (${finePaid ? 'PAID' : 'UNPAID'})</span>` : ''}
                  </td>
                  <td class="p-4 text-xs">
                    ${Number(rp.payment_verified)
                      ? `<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/15 text-emerald-400">Verified</span>
                         ${rp.verified_at ? `<div style="color: var(--text-muted);" class="text-xs mt-1">${escHtml(rp.verified_at)}</div>` : ''}`
                      : `<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-amber-500/15 text-amber-400">Pending Verification</span>`
                    }
                  </td>
                  <td class="p-4 text-xs">
                    ${rp.payment_proof_path
                      ? `<a href="/bella_vista/${escHtml(rp.payment_proof_path)}" target="_blank" style="color: var(--accent-primary);" class="underline font-semibold hover:opacity-80">View Receipt</a>`
                      : `<span style="color: var(--text-muted);" class="italic">None</span>`
                    }
                  </td>
                </tr>
              `;
              }).join('');
            }
          }
        }

        if (omData.success) {
          const unreadFromMgr = (omData.messages || []).filter(m => m.recipient_role === 'owner' && Number(m.is_read) === 0);
          if (lastOwnerMsgCount !== null && unreadFromMgr.length > lastOwnerMsgCount) {
            const latest = unreadFromMgr[0];
            showCenterPopup(
              'New Message from Manager: ' + latest.subject,
              latest.message,
              '/bella_vista/owner/messages.php',
              'Open Manager Messages'
            );
          }
          lastOwnerMsgCount = unreadFromMgr.length;
        }
      } catch (e) {}
    }

    pollOwnerLiveState();
    setInterval(pollOwnerLiveState, 3500);
  </script>
</body>
</html>