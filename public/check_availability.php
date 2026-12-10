<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json');
require '../config/db.php';

$logged_in_email   = trim($_SESSION['guest_email'] ?? '');
$check_in          = $_GET['check_in'] ?? '';
$check_out         = $_GET['check_out'] ?? '';
$base_guests       = max(1, (int)($_GET['base_guests'] ?? $_GET['guests'] ?? 1));
$additional_guests = max(0, (int)($_GET['additional_guests'] ?? 0));
$guests            = $base_guests + $additional_guests;

date_default_timezone_set('Asia/Manila');
$earliest_checkin = ((int)date('G') >= 14) ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');

if (!$check_in || !$check_out || $check_out <= $check_in) {
    echo json_encode(['error' => 'Check-out date must be after check-in date.']);
    exit;
}
if ($check_in < date('Y-m-d')) {
    echo json_encode(['error' => 'Past dates cannot be selected.']);
    exit;
}
if ($check_in < $earliest_checkin) {
    echo json_encode(['error' => 'Same-day check-in closes at 2:00 PM. Please select tomorrow or a later date.']);
    exit;
}

if ($base_guests < 1 || $base_guests > 40 || $additional_guests > 20 || $guests > 60) {
    echo json_encode(['error' => 'Guest count exceeded the maximum allowed capacity (max 40 base + 20 additional).']);
    exit;
}

$nights = max(1, (int)(new DateTime($check_in))->diff(new DateTime($check_out))->days);
$dp_percent = (int)($pdo->query("SELECT downpayment_percent FROM payment_settings WHERE setting_id = 1")->fetchColumn() ?: 50);

$stmt = $pdo->prepare("
    SELECT r.*,
      (
        SELECT COUNT(*) FROM bookings b
        WHERE b.room_id = r.room_id
          AND b.status IN ('pending_verification', 'confirmed', 'checked_in')
          AND (b.check_in < ? AND b.check_out > ?)
      ) AS conflict_count,
      (
        SELECT COUNT(*) FROM bookings b2
        WHERE b2.room_id = r.room_id
          AND LOWER(b2.guest_email) = LOWER(?)
          AND b2.status IN ('pending_verification', 'confirmed', 'checked_in')
          AND (b2.check_in < ? AND b2.check_out > ?)
      ) AS own_booking_count
    FROM rooms r
    WHERE r.max_capacity >= ?
    ORDER BY r.base_rate ASC, r.room_code ASC
");
$stmt->execute([$check_out, $check_in, $logged_in_email, $check_out, $check_in, $base_guests]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$results = [];
foreach ($rows as $r) {
    $typeLower = strtolower($r['room_type']);
    $baseRate  = (float)$r['base_rate'];
    $baseCap   = (int)$r['base_capacity'];
    $maxCap    = (int)$r['max_capacity'];
    $extraRate = (float)$r['extra_person_rate'];
    $maxAdd    = 2;

    if (str_contains($typeLower, 'standard')) {
        $baseCap   = 2;
        $maxCap    = 3;
        $maxAdd    = 1; // +1 max additional guest (2 + 1 = 3 pax max)
        $extraRate = 1000.00;
    } elseif (str_contains($typeLower, 'family')) {
        $baseCap   = 5;
        $maxCap    = 5;
        $maxAdd    = 0; // Fixed up to 5 pax (No extra pax allowed)
        $extraRate = 0.00;
    } elseif (str_contains($typeLower, 'vip')) {
        $baseCap   = 2;
        $maxCap    = 4;
        $maxAdd    = 2; // +2 max additional guests (2 + 2 = 4 pax max)
        $extraRate = 1500.00;
    } elseif (str_contains($typeLower, 'event') || str_contains($typeLower, 'hall')) {
        $baseCap   = 30;
        $maxCap    = 40;
        $maxAdd    = 10; // +10 max additional guests (30 + 10 = 40 pax max)
        $extraRate = 500.00;
    }

    if ($base_guests > $maxCap || $additional_guests > $maxAdd || $guests > $maxCap) {
        continue;
    }

   // Sa VIP 1 & VIP 2 (at iba pang rooms), bilangin ang sobra sa base capacity O ang inilagay sa Additional Guests box
  $extra_pax = max($additional_guests, max(0, $guests - $baseCap));
  $extra_cost_per_night = $extra_pax * $extraRate;
  $extra_pax_total      = $extra_cost_per_night * $nights;
    $base_total           = $baseRate * $nights;
    $grand_total          = $base_total + $extra_pax_total;
    $downpayment          = round($grand_total * ($dp_percent / 100), 2);
    $balance              = max(0, $grand_total - $downpayment);
    $roomStatusRaw        = strtolower(trim((string)($r['status'] ?? 'available')));
    $is_maintenance       = in_array($roomStatusRaw, ['maintenance', 'under_maintenance', 'major_repair', 'out_of_order'], true);
    $is_booked            = ((int)$r['conflict_count'] > 0);

    $extra_note = $extra_pax > 0
        ? "Base ({$baseCap} pax) + {$extra_pax} Extra Pax × ₱" . number_format($extraRate) . "/night = +₱" . number_format($extra_pax_total)
        : "Included: up to {$baseCap} pax (No extra pax fee)";

    $results[] = [
        'room_id'           => (int)$r['room_id'],
        'room_code'         => $r['room_code'],
        'room_type'         => $r['room_type'],
        'description'       => $r['description'] ?? '',
        'base_capacity'     => $baseCap,
        'max_capacity'      => $maxCap,
        'max_additional'    => $maxAdd,
        'base_rate'         => $baseRate,
        'extra_person_rate' => $extraRate,
        'nights'            => $nights,
        'num_guests'        => $guests,
        'extra_pax'         => $extra_pax,
        'extra_fee'         => $extra_pax_total,
        'extra_pax_total'   => $extra_pax_total,
        'base_total'        => $base_total,
        'grand_total'       => $grand_total,
        'downpayment'       => $downpayment,
        'balance'           => $balance,
        'dp_percent'        => $dp_percent,
        'extra_note'        => $extra_note,
        'is_maintenance'    => $is_maintenance,
        'is_booked'         => $is_booked,
        'is_available'      => (!$is_booked && !$is_maintenance),
        'booked_by_me'      => ((int)($r['own_booking_count'] ?? 0) > 0),
        'status_label'      => $is_maintenance ? 'UNDER MAINTENANCE' : ($is_booked ? 'BOOKED' : 'AVAILABLE')
    ];
}

echo json_encode(['rooms' => $results]);