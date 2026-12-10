<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['guest_email'])) {
    header("Location: /bella_vista/public/index.php");
    exit;
}

require '../config/db.php';
require '../config/filipino_food_menu.php';

// Verify that the guest account still exists in users table (in case removed by Owner)
$chkUserStmt = $pdo->prepare("SELECT user_id FROM users WHERE LOWER(email) = LOWER(?) AND LOWER(role) = 'guest' LIMIT 1");
$chkUserStmt->execute([trim($_SESSION['guest_email'])]);
if (!$chkUserStmt->fetchColumn()) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header("Location: /bella_vista/public/index.php");
    exit;
}

$guest_email = $_SESSION['guest_email'];
$guest_name  = $_SESSION['guest_name'] ?? '';
$pinoyFoodMenu = bellavistaFilipinoFoodMenu();

unset($_SESSION['guest_lookup']);

// Load Official QR Settings for Check-Out Fine / Balance QR Re-payment
$payment = [];
try {
    $pStmt = $pdo->query("SELECT * FROM payment_settings LIMIT 1");
    if ($pStmt) $payment = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$qr_path = (!empty($payment['qr_image_path']) && file_exists(__DIR__ . '/../' . $payment['qr_image_path']))
    ? '../' . $payment['qr_image_path']
    : 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' . urlencode('BELLA-VISTA-HOTEL|' . ($payment['account_number'] ?? '0917-888-2021'));

$success     = '';
$error       = '';
$booking     = null;
$my_requests = [];

// 1. Load ALL Bookings of the logged-in guest (including Room Status for Live Tracking)
$ref_filter = trim($_GET['ref'] ?? $_POST['booking_ref'] ?? '');

$allStmt = $pdo->prepare("
    SELECT b.*, r.room_code, r.room_type, r.housekeeping_status
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.guest_email = ?
    ORDER BY b.created_at DESC, b.booking_id DESC
");
$allStmt->execute([$guest_email]);
$all_bookings = $allStmt->fetchAll(PDO::FETCH_ASSOC);
$cancelled_bookings = array_values(array_filter($all_bookings, fn($x) => strtolower(trim($x['status'])) === 'cancelled'));

$booking = null;
if ($ref_filter !== '') {
    foreach ($all_bookings as $ab) {
        if (strcasecmp($ab['booking_ref'], $ref_filter) === 0) {
            $booking = $ab;
            break;
        }
    }
}
if (!$booking) {
    foreach ($all_bookings as $ab) {
        if (in_array(strtolower(trim($ab['status'])), ['checked_in', 'confirmed'], true)) {
            $booking = $ab;
            break;
        }
    }
}
if (!$booking && !empty($all_bookings)) {
    $booking = $all_bookings[0];
}

$search_query         = $ref_filter !== '' ? $ref_filter : ($booking['booking_ref'] ?? '');
$booking_status       = strtolower(trim($booking['status'] ?? ''));
$can_use_service_desk = !empty($booking) && in_array($booking_status, ['confirmed', 'checked_in'], true);

// 2. Handle Filipino food order submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_request') {
    $rawBookingRef = $_POST['booking_ref'] ?? '';
    $booking_ref = is_string($rawBookingRef) ? trim($rawBookingRef) : '';
    $submittedOrder = $_POST['order'] ?? [];
    $rawRemovalNote = $_POST['remove_note'] ?? '';
    $removalNote = is_string($rawRemovalNote) ? trim($rawRemovalNote) : '';

    $verifyStmt = $pdo->prepare("SELECT guest_name, status FROM bookings WHERE booking_ref = ? AND guest_email = ? LIMIT 1");
    $verifyStmt->execute([$booking_ref, $guest_email]);
    $verifiedBooking = $verifyStmt->fetch(PDO::FETCH_ASSOC);
    $dbStatus = strtolower(trim((string)($verifiedBooking['status'] ?? '')));

    if (!$booking_ref || !in_array($dbStatus, ['confirmed', 'checked_in'], true)) {
        $error = "Food orders are only available once your reservation is Confirmed by Management.";
    } elseif (!is_array($submittedOrder) || !is_string($rawRemovalNote)) {
        $error = "Please submit a valid food order.";
    } else {
        $orderResult = buildBellavistaFilipinoFoodOrder($submittedOrder, $removalNote);
        if ($orderResult['error'] !== '') {
            $error = $orderResult['error'];
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO guest_messages (booking_ref, guest_name, guest_email, subject, message)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $booking_ref,
                $verifiedBooking['guest_name'],
                $guest_email,
                'Guest Request: Filipino Food Order',
                $orderResult['details']
            ]);

            $success = "Your Filipino food order has been sent to Management for review before it is sent to Front Desk.";
        }
    }
}

// 3. Load Sent Requests History
$stmt = $pdo->prepare("
    SELECT * FROM guest_messages
    WHERE guest_email = ?
    ORDER BY created_at DESC
");
$stmt->execute([$guest_email]);
$my_requests = $stmt->fetchAll();

// 4. Load Checked-Out stays + Active stays with Manager-Approved Fines
$histStmt = $pdo->prepare("
    SELECT b.*, r.room_code, r.room_type
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE LOWER(TRIM(b.guest_email)) = LOWER(TRIM(?))
      AND (
        LOWER(TRIM(b.status)) = 'checked_out'
        OR (
          LOWER(TRIM(b.status)) = 'checked_in'
          AND b.fine_approved = 1
          AND (COALESCE(b.damage_fee, 0) + COALESCE(b.smoking_fine, 0)) > 0
        )
      )
    ORDER BY b.created_at DESC
");
$histStmt->execute([$guest_email]);
$checked_out_history = $histStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Member Dashboard & Live Tracking | Bella Vista Hotel & Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-primary: #FAF7F9;
      --bg-secondary: #F3EBF1;
      --bg-card: #FFFFFF;
      --text-primary: #261C24;
      --text-secondary: #5E5258;
      --text-muted: #8E8385;
      --accent-primary: #66315D;
      --accent-gold: #B89047;
      --border-subtle: rgba(142, 131, 133, 0.22);
      --nav-bg: rgba(24, 6, 40, 0.88);
    }

    [data-theme="dark"] {
      --bg-primary: #1E0733;
      --bg-secondary: #290C41;
      --bg-card: #2A103E;
      --text-primary: #F8F2FC;
      --text-secondary: #DECBE9;
      --text-muted: #B69AC9;
      --accent-primary: #CA9BF7;
      --accent-gold: #E2BE72;
      --border-subtle: rgba(202, 155, 247, 0.20);
      --nav-bg: rgba(18, 4, 32, 0.94);
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.4s ease, color 0.4s ease;
    }
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    .luxury-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.35s ease, border-color 0.35s ease, background-color 0.4s ease;
    }
    .guest-active-pill {
      background: linear-gradient(90deg, #4D1C35 0%, #66315D 100%);
      color: #FFFFFF;
      box-shadow: 0 8px 20px -6px rgba(102, 49, 93, 0.48);
    }
    .food-order-item {
      transition: border-color 0.2s ease, transform 0.2s ease;
    }
    .food-order-item:hover {
      border-color: var(--accent-primary) !important;
      transform: translateY(-1px);
    }

    /* === 4-STEP PIN-MARKER TRACKING STEPPER === */
    .bv-stepper {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      position: relative;
      min-width: 260px;
      max-width: 320px;
      padding: 4px 0;
    }
    .bv-step {
      position: relative;
      flex: 1;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      z-index: 1;
    }
    /* Connecting line between circles */
    .bv-step:not(:last-child)::after {
      content: '';
      position: absolute;
      top: 15px;
      left: 50%;
      width: 100%;
      height: 3px;
      background-color: rgba(142, 131, 133, 0.30);
      z-index: -1;
      transition: background-color 0.3s ease;
    }
    .bv-step.is-done:not(:last-child)::after {
      background: linear-gradient(90deg, #E11D48, #BE123C);
    }
    /* Step Circle (Done & Upcoming) */
    .bv-step-circle {
      width: 32px;
      height: 32px;
      border-radius: 9999px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 12px;
      font-weight: 800;
      border: 3px solid rgba(142, 131, 133, 0.35);
      background-color: #E5E7EB;
      color: #6B7280;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
      transition: all 0.3s ease;
    }
    .bv-step.is-done .bv-step-circle {
      border-color: #E11D48;
      background-color: #F9FAFB;
      color: #E11D48;
    }
    /* Active Teardrop Location-Pin Marker (like Step 3 in reference) */
    .bv-step.is-active .bv-step-circle {
      width: 34px;
      height: 34px;
      border-radius: 50% 50% 50% 0;
      transform: rotate(-45deg);
      border: 2.5px solid #FFFFFF;
      background: linear-gradient(135deg, #F43F5E 0%, #BE123C 100%);
      color: #FFFFFF;
      box-shadow: 0 6px 14px rgba(225, 29, 72, 0.45);
      margin-top: -2px;
    }
    .bv-step.is-active .bv-step-circle span {
      transform: rotate(45deg);
      display: inline-block;
    }
    /* Step Label below marker */
    .bv-step-label {
      margin-top: 7px;
      font-size: 9.5px;
      line-height: 1.15;
      font-weight: 700;
      letter-spacing: 0.02em;
      color: var(--text-muted);
      max-width: 68px;
    }
    .bv-step.is-done .bv-step-label {
      color: var(--text-secondary);
    }
    .bv-step.is-active .bv-step-label {
      color: #F43F5E;
      font-weight: 800;
    }

    @media print {
      body * {
        visibility: hidden !important;
      }
      #digitalReceiptModal, #digitalReceiptModal * {
        visibility: visible !important;
      }
      #digitalReceiptModal {
        position: fixed !important;
        inset: 0 !important;
        background: #FFFFFF !important;
        padding: 0 !important;
      }
      .no-print-receipt {
        display: none !important;
      }
    }

    /* FIX: Siguraduhing napipindot ang lahat ng buttons/links at hindi nahaharangan ng hidden overlays o chat widget */
    .hidden {
      display: none !important;
      pointer-events: none !important;
    }
    main, aside, .guest-panel, .guest-tab-btn, button, a, input, select, textarea {
      position: relative;
      z-index: 10;
    }
    nav {
      z-index: 50 !important;
    }
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- Member Glass Navigation -->
  <nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 h-24 flex items-center justify-between">
      <a href="/bella_vista/public/guest_home.php" class="flex items-center gap-3.5 group">
        <div class="w-16 h-16 rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#C5A059]/25 transition shrink-0">
          <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <span class="font-serif text-2xl sm:text-3xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
          <span class="text-[10px] uppercase tracking-[0.28em] text-[#C5A059] block mt-1">Member Sanctuary</span>
        </div>
      </a>

      <div class="hidden lg:flex items-center gap-7 text-[11px] uppercase tracking-[0.18em] font-semibold text-white/90">
        <a href="/bella_vista/public/guest_home.php" class="hover:text-[#CA9BF7] transition">Home &amp; Rooms</a>
        <button type="button" onclick="openGuestPanel('liveTrackStatusSection')" class="uppercase tracking-[0.18em] hover:text-[#CA9BF7] transition">Track Status</button>
        <button type="button" onclick="openGuestPanel('activeReservationSection')" class="uppercase tracking-[0.18em] hover:text-[#CA9BF7] transition">Reservations</button>
        <button type="button" onclick="openGuestPanel('checkOutHistorySection')" class="uppercase tracking-[0.18em] hover:text-[#CA9BF7] transition">Check-Out &amp; Fines</button>
        <button type="button" onclick="openGuestPanel('notificationsSection')" class="uppercase tracking-[0.18em] hover:text-[#CA9BF7] transition">Alerts</button>
      </div>

      <div class="flex items-center gap-2.5 text-sm font-medium">
        <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
                class="px-3.5 py-2 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 text-xs font-semibold flex items-center gap-1.5 transition">
          <span id="themeIcon">🌙</span>
          <span id="themeLabel" class="hidden sm:inline">Dark</span>
        </button>

        <button type="button" id="bvTopNotifBtn" onclick="openNotificationsFromBell()"
                class="relative w-9 h-9 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 flex items-center justify-center transition cursor-pointer"
                title="Notifications & Waitlist Alerts">
          <svg class="w-4 h-4 text-[#E2BE72] pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
          </svg>
          <span id="bvNotifBadge"
                class="hidden pointer-events-none absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center shadow">
            0
          </span>
        </button>

        <a href="/bella_vista/public/guest_home.php" class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] px-4 py-2 rounded-full hover:opacity-95 transition text-[11px] font-bold uppercase tracking-wider shadow-md">
          Book a Stay
        </a>

        <a href="/bella_vista/public/guest_logout.php"
           class="px-4 py-2 rounded-full border border-rose-400/50 bg-rose-500/15 hover:bg-rose-500/30 text-rose-200 hover:text-white text-[11px] font-bold uppercase tracking-wider transition shadow-sm">
          Logout
        </a>
      </div>
    </div>
  </nav>

  <!-- Editorial Member Header Banner -->
  <header class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-10 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">
      <div>
        <div class="inline-flex items-center gap-2 text-[11px] uppercase tracking-[0.26em] text-[#E2BE72] font-semibold mb-2">
          <span class="w-2 h-2 rounded-full bg-[#CA9BF7] animate-pulse"></span>
          Welcome Back, <?= htmlspecialchars($guest_name ?: $guest_email) ?>
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          Guest Services & <span class="italic font-medium text-[#E2BE72]">Live Status</span> Portal
        </h1>
        <p class="text-xs sm:text-sm text-white/80 mt-2 max-w-2xl">
          Track live reservation & room status stages updated by Front Desk, view exact guest count & pricing breakdown, and settle check-out fines via QR.
        </p>
      </div>

      <form method="GET" class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 bg-white/10 backdrop-blur-md p-2.5 rounded-2xl border border-white/15">
        <input type="text" name="ref" value="<?= htmlspecialchars($search_query) ?>"
               placeholder="Enter Booking Ref (e.g. BV-...)"
               class="bg-white/10 border border-white/20 text-white placeholder-white/60 rounded-xl px-4 py-2.5 text-sm w-full sm:w-64 focus:outline-none focus:border-[#CA9BF7]">
        <button type="submit"
                class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-5 py-2.5 rounded-xl text-xs uppercase tracking-wider hover:opacity-95 transition whitespace-nowrap">
          Find Booking
        </button>
      </form>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex-1">

    <?php if ($success || $error): ?>
      <div id="gdCenterNotifModal" class="fixed inset-0 z-[110] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
        <div class="relative w-full max-w-md rounded-3xl shadow-2xl border <?= $success ? 'border-[#CA9BF7]/50 bg-[#1E0733] text-white' : 'border-rose-400/50 bg-rose-950 text-white' ?> p-7 text-center space-y-4">
          <div class="w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl <?= $success ? 'bg-[#CA9BF7]/20 border border-[#CA9BF7] text-[#E2BE72]' : 'bg-rose-500/20 border border-rose-400 text-rose-300' ?>">
            <?= $success ? '✓' : '!' ?>
          </div>
          <span class="block text-[10px] uppercase tracking-[0.28em] font-bold <?= $success ? 'text-[#E2BE72]' : 'text-rose-300' ?>">
            <?= $success ? 'Food Order Sent for Review' : 'Action Required' ?>
          </span>
          <p class="text-sm font-semibold leading-relaxed">
            <?= htmlspecialchars($success ?: $error) ?>
          </p>
          <button type="button" onclick="document.getElementById('gdCenterNotifModal').remove()"
                  class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
            OK
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- SIDEBAR NAVIGATION & ACTIVE MEMBER WORKSPACE -->
    <div class="grid lg:grid-cols-12 gap-6 items-start">

      <!-- Left Sticky Navigation Panel with Labels -->
      <aside class="lg:col-span-3 luxury-card rounded-3xl shadow-xl p-4 space-y-2 lg:sticky lg:top-28">
        <p style="color: var(--text-muted);" class="px-3 pt-1 pb-1.5 text-[11px] font-bold uppercase tracking-[0.2em]">Member Portal Menu</p>

        <button type="button" onclick="openGuestPanel('liveTrackStatusSection')" id="gTabBtn-liveTrackStatusSection"
                class="guest-tab-btn guest-active-pill w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            <span>Track Live Status</span>
          </span>
          <span class="px-2 py-0.5 rounded-full bg-emerald-400 text-[#1E0733] text-[10px] font-extrabold">LIVE</span>
        </button>

        <button type="button" onclick="openGuestPanel('activeReservationSection')" id="gTabBtn-activeReservationSection"
                class="guest-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            <span>My Reservations</span>
          </span>
          <span style="background-color: var(--bg-secondary); color: var(--accent-primary);" class="px-2.5 py-0.5 rounded-full text-xs font-bold"><?= count($all_bookings) ?></span>
        </button>

        <?php if ($can_use_service_desk): ?>
          <button type="button" onclick="openGuestPanel('conciergeServiceSection')" id="gTabBtn-conciergeServiceSection"
                  class="guest-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M18.364 5.636l-3.536 3.536m0 5.656l3.536 3.536M9.172 9.172L5.636 5.636m3.536 9.192l-3.536 3.536M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-5 0a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
              <span>Filipino Food Menu</span>
            </span>
          </button>
        <?php endif; ?>

        <button type="button" onclick="openGuestPanel('checkOutHistorySection')" id="gTabBtn-checkOutHistorySection"
                class="guest-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition hover:bg-black/5">
          <span class="flex items-center gap-2.5">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span>Check-Out &amp; Fines</span>
          </span>
          <span id="checkOutTabBadge" class="text-xs font-bold opacity-80"><?= count($checked_out_history) ?></span>
        </button>

        <div style="border-color: var(--border-subtle);" class="pt-3 mt-2 border-t space-y-1.5">
          <p style="color: var(--text-muted);" class="px-3 pb-1 text-[11px] font-bold uppercase tracking-[0.2em]">Policies &amp; Logs</p>

          <button type="button" onclick="openGuestPanel('cancellationPolicyBox')" id="gTabBtn-cancellationPolicyBox"
                  class="guest-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              <span>Cancellation &amp; Refunds</span>
            </span>
            <span class="text-xs font-bold opacity-80"><?= count($cancelled_bookings) ?></span>
          </button>

          <button type="button" onclick="openGuestPanel('notificationsSection')" id="gTabBtn-notificationsSection"
                  class="guest-tab-btn w-full flex items-center justify-between px-4 py-3 rounded-2xl text-left text-xs sm:text-sm font-semibold transition hover:bg-black/5">
            <span class="flex items-center gap-2.5">
              <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
              <span>Alerts &amp; Request Log</span>
            </span>
            <span class="text-xs font-bold opacity-80"><?= count($my_requests) ?></span>
          </button>
        </div>
      </aside>

      <!-- Right Active Content Panels -->
      <div class="lg:col-span-9 space-y-6">

    <!-- =========================================================
         1. TRACK STATUS (ACTIVE RESERVATION) — LIVE TABLE UPDATED BY FRONT DESK
    ========================================================== -->
    <section id="liveTrackStatusSection" class="guest-panel luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-7 py-5 flex flex-wrap justify-between items-center gap-3">
        <div>
          <span class="text-[10px] uppercase tracking-[0.25em] text-[#CA9BF7] font-bold">Updated Live By Front Desk</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Track Status — Live Reservation & Room Matrix</h2>
          <p class="text-xs text-white/80 mt-0.5">Real-time tracking of your booking stage, room status code, guest count, and key front desk action.</p>
        </div>
        <span class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider bg-white/10 border border-white/20">
          <span class="w-2 h-2 rounded-full bg-emerald-400 animate-ping"></span> Live Front Desk Sync
        </span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Booking & Guest Count</th>
              <th class="p-4">Tracking Stage</th>
              <th class="p-4">Reservation Status</th>
              <th class="p-4">Corresponding Room Status</th>
              <th class="p-4">Key Action</th>
            </tr>
          </thead>
          <tbody id="liveTrackingTableBody" class="divide-y divide-[var(--border-subtle)] text-xs sm:text-sm">
            <?php if (empty($all_bookings)): ?>
              <tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center">No bookings to track yet.</td></tr>
            <?php else: ?>
              <?php
                $stepperLabels = [
                  1 => 'Pending',
                  2 => 'Booking Confirmed',
                  3 => 'Checked-In',
                  4 => 'Checked-Out'
                ];
              ?>
              <?php foreach ($all_bookings as $tb): ?>
                <?php
                  $st = strtolower(trim($tb['status']));
                  $hk = $tb['housekeeping_status'] ?? 'VR';
                  $numG = max(1, (int)($tb['num_guests'] ?? 1));
                  if ($st === 'pending_verification') {
                      $tStep  = 1;
                      $rStat  = 'Tentative / Pending';
                      $rmCode = 'Any (Inventory Hold)';
                      $kAct   = 'Awaiting payment, deposit, or booking approval; room is temporarily held.';
                  } elseif ($st === 'confirmed') {
                      $tStep  = 2;
                      $rStat  = 'Confirmed / Reserved';
                      $rmCode = in_array($hk, ['VR', 'VC']) ? 'VR / VCI' : $hk;
                      $kAct   = 'Payment or guarantee is verified; system blocks a specific room or room type.';
                  } elseif ($st === 'checked_in') {
                      $tStep  = 3;
                      $rStat  = 'Due In / Arrival → Checked In';
                      $rmCode = 'VR / VCI → Occupied Clean (OC)';
                      $kAct   = 'Front desk verifies guest ID, collects payment, issues keys, and updates room to Occupied.';
                  } elseif ($st === 'checked_out') {
                      $tStep  = 4;
                      $rStat  = 'Due Out → Checked Out';
                      $rmCode = 'OC / OD → Vacant Dirty (VD)';
                      $kAct   = 'Guest settles the bill and returns keys; system alerts Housekeeping to clean the room.';
                  } else {
                      $tStep  = 0;
                      $rStat  = 'Cancelled';
                      $rmCode = $hk;
                      $kAct   = 'Reservation released back to inventory.';
                  }
                ?>
                <tr>
                  <td class="p-4">
                    <span style="color: var(--accent-primary);" class="font-mono font-bold block"><?= htmlspecialchars($tb['booking_ref']) ?></span>
                    <span class="font-semibold text-xs"><?= htmlspecialchars($tb['room_code']) ?> • 👥 <?= $numG ?> Guest(s)</span>
                  </td>
                  <td class="p-4">
                    <?php if ($tStep === 0): ?>
                      <span class="px-3 py-1 rounded-full text-xs font-extrabold uppercase bg-rose-500/20 text-rose-500">Cancelled</span>
                    <?php else: ?>
                      <div class="bv-stepper" aria-label="Booking Tracking Progress">
                        <?php foreach ($stepperLabels as $stepNum => $stepLabel): ?>
                          <?php
                            $stepState = ($stepNum < $tStep) ? 'is-done' : (($stepNum === $tStep) ? 'is-active' : '');
                          ?>
                          <div class="bv-step <?= $stepState ?>">
                            <div class="bv-step-circle"><span><?= $stepNum ?></span></div>
                            <span class="bv-step-label"><?= htmlspecialchars($stepLabel) ?></span>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td class="p-4 font-bold text-xs"><?= htmlspecialchars($rStat) ?></td>
                  <td class="p-4 font-mono font-bold text-xs"><?= htmlspecialchars($rmCode) ?></td>
                  <td style="color: var(--text-secondary);" class="p-4 text-xs max-w-sm"><?= htmlspecialchars($kAct) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- =========================================================
         2. ALL BOOKED RESERVATIONS (WITH GUEST NUMBER & EMPHASIZED PRICE BREAKDOWN)
    ========================================================== -->
    <section id="activeReservationSection" class="guest-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-7 py-5 flex flex-wrap justify-between items-center gap-3">
        <div>
          <span class="text-[10px] uppercase tracking-[0.25em] text-[#CA9BF7] font-bold">My Reservations Registry</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">All Booked Reservations</h2>
        </div>
        <span class="px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733]">
          <?= count($all_bookings) ?> Total <?= count($all_bookings) === 1 ? 'Booking' : 'Bookings' ?>
        </span>
      </div>

      <div id="liveAllBookingsBox" class="p-6 space-y-5">
        <?php if (empty($all_bookings)): ?>
          <p style="color: var(--text-muted);" class="text-sm text-center py-6">
            You have no reservations yet. <a href="/bella_vista/public/guest_home.php#booking" class="underline font-bold text-[#CA9BF7]">Book a stay now →</a>
          </p>
        <?php else: ?>
          <?php foreach ($all_bookings as $bItem): ?>
            <?php
              $st         = strtolower(trim($bItem['status']));
              $daysBefore = (int)(new DateTime(date('Y-m-d')))->diff(new DateTime(date('Y-m-d', strtotime($bItem['check_in']))))->format('%r%a');
              $canCancel  = in_array($st, ['pending_verification', 'confirmed'], true) && $daysBefore >= 3;
              $isSelected   = ($booking && (int)$booking['booking_id'] === (int)$bItem['booking_id']);
              $fineApproved = ((int)($bItem['fine_approved'] ?? 0)) === 1;
              $dmgFine      = $fineApproved ? (float)($bItem['damage_fee'] ?? 0) : 0.00;
              $fineSettled  = ((int)($bItem['fine_settled'] ?? 0)) === 1 || !empty($bItem['fine_payment_proof_path']);
              $numGuests    = max(1, (int)($bItem['num_guests'] ?? 1));
              $extraPax   = (int)($bItem['extra_pax_count'] ?? 0);
              $extraFee   = (float)($bItem['extra_pax_fee'] ?? 0);
              $grandTotal = (float)$bItem['grand_total'];
              $dpPaid     = (float)$bItem['downpayment'];
              $balDue     = max(0, $grandTotal - $dpPaid) + ($fineSettled ? 0 : $dmgFine);

              $badgeClass = match ($st) {
                'pending_verification' => 'bg-amber-400 text-[#1E0733]',
                'confirmed'            => 'bg-emerald-400 text-[#1E0733]',
                'checked_in'           => 'bg-sky-400 text-[#1E0733]',
                'cancelled'            => 'bg-rose-500 text-white',
                default                => 'bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733]'
              };
            ?>
            <div style="background-color: var(--bg-secondary); border-color: <?= $isSelected ? '#CA9BF7' : 'var(--border-subtle)' ?>;"
                 class="rounded-2xl border <?= $isSelected ? 'ring-2 ring-[#CA9BF7]/50' : '' ?> overflow-hidden transition">
              <div class="px-5 py-3.5 border-b border-[var(--border-subtle)] flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2.5">
                  <span style="color: var(--accent-primary);" class="font-mono font-bold text-sm"><?= htmlspecialchars($bItem['booking_ref']) ?></span>
                  <span class="text-xs font-semibold">• <?= htmlspecialchars($bItem['room_code']) ?> (<?= htmlspecialchars($bItem['room_type']) ?>)</span>
                  <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#66315D] text-white">
                    👥 <?= $numGuests ?> Guest(s)
                  </span>
                </div>
                <span class="px-3 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider <?= $badgeClass ?>">
                  <?= htmlspecialchars(str_replace('_', ' ', $bItem['status'])) ?>
                </span>
              </div>

              <div class="p-5 grid sm:grid-cols-2 lg:grid-cols-4 gap-4 text-xs">
                <div>
                  <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">Guest Name & Count</p>
                  <p class="font-semibold text-sm mt-0.5"><?= htmlspecialchars($bItem['guest_name']) ?></p>
                  <p class="font-bold text-xs mt-0.5" style="color: var(--accent-primary);">
                    <?= $numGuests ?> Pax Total <?= $extraPax > 0 ? "(+{$extraPax} Extra Pax)" : '' ?>
                  </p>
                </div>
                <div>
                  <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">Stay Dates</p>
                  <p class="font-semibold text-sm mt-0.5"><?= htmlspecialchars($bItem['check_in']) ?> → <?= htmlspecialchars($bItem['check_out']) ?></p>
                </div>
                <div class="p-3 rounded-xl border border-[#C5A059]/45 bg-[#C5A059]/10">
                  <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">Price & Downpayment Emphasis</p>
                  <p style="color: var(--accent-gold);" class="font-serif text-xl font-bold">
                    Total: ₱<?= number_format($grandTotal, 2) ?>
                  </p>
                  <?php if ($extraPax > 0): ?>
                    <p class="text-[11px] font-bold text-amber-500">Includes +₱<?= number_format($extraFee, 2) ?> Extra Pax Fee</p>
                  <?php endif; ?>
                  <p class="text-[11px] font-semibold mt-0.5">
                    Downpayment: <strong>₱<?= number_format($dpPaid, 2) ?></strong> • Balance: <strong class="<?= $balDue > 0 ? 'text-rose-500' : 'text-emerald-500' ?>">₱<?= number_format($balDue, 2) ?></strong>
                  </p>
                </div>
                <div class="flex flex-wrap items-center justify-start lg:justify-end gap-2">
                  <?php if ($st !== 'cancelled'): ?>
                    <?php
                      $receiptPayload = htmlspecialchars(json_encode([
                        'booking_ref'    => $bItem['booking_ref'],
                        'guest_name'     => $bItem['guest_name'],
                        'guest_email'    => $bItem['guest_email'],
                        'guest_phone'    => $bItem['guest_phone'] ?? '',
                        'room_code'      => $bItem['room_code'],
                        'room_type'      => $bItem['room_type'],
                        'num_guests'     => $numGuests,
                        'extra_pax'      => $extraPax,
                        'extra_fee'      => $extraFee,
                        'check_in'       => $bItem['check_in'],
                        'check_out'      => $bItem['check_out'],
                        'grand_total'    => $grandTotal,
                        'downpayment'    => $dpPaid,
                        'damage_fee'     => $dmgFine,
                        'fine_settled'   => $fineSettled ? 1 : 0,
                        'balance_due'    => $balDue,
                        'payment_ref_no' => $bItem['payment_ref_no'] ?? 'N/A',
                        'status'         => $st,
                        'created_at'     => $bItem['created_at'] ?? ''
                      ]), ENT_QUOTES, 'UTF-8');
                    ?>
                    <button type="button"
                            onclick="openDigitalReceiptModal(<?= $receiptPayload ?>)"
                            class="bg-[#1E0733] border border-[#E2BE72] text-[#E2BE72] hover:bg-[#E2BE72] hover:text-[#1E0733] font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] shadow transition">
                      🧾 Digital Receipt
                    </button>
                  <?php endif; ?>
                  <?php if (($dmgFine > 0 && !$fineSettled) || ($st === 'checked_in' && $balDue > 0)): ?>
                    <button type="button"
                            onclick="openGuestQrFineModal(<?= (int)$bItem['booking_id'] ?>, '<?= htmlspecialchars($bItem['booking_ref'], ENT_QUOTES) ?>', <?= $balDue ?>, <?= $dmgFine ?>)"
                            class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] shadow">
                      Pay Fine / Balance via QR
                    </button>
                  <?php endif; ?>
                  <?php if (in_array($st, ['confirmed', 'checked_in'], true) && !$isSelected): ?>
                    <a href="?ref=<?= urlencode($bItem['booking_ref']) ?>#activeReservationSection"
                       class="px-3.5 py-1.5 rounded-full border border-[#CA9BF7] text-[#CA9BF7] font-bold text-[11px] hover:bg-[#CA9BF7] hover:text-[#1E0733] transition">
                      Use for Service Desk
                    </a>
                  <?php endif; ?>
                  <?php if ($canCancel): ?>
                    <button type="button"
                            onclick="cancelMyBooking(<?= (int)$bItem['booking_id'] ?>, '<?= htmlspecialchars($bItem['booking_ref'], ENT_QUOTES) ?>')"
                            class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] transition">
                      Cancel
                    </button>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Policy #3 (Damage Policy) & Policy #4 (No Smoking Policy ₱2,000 Fine) + Uploaded Photo Proof -->
              <?php if ($dmgFine > 0): ?>
                <div class="mx-5 mb-5 p-4 rounded-2xl bg-rose-500/15 border border-rose-500/40 text-xs space-y-2">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold uppercase tracking-wider text-rose-500">
                      ⚠ Fine for Destruction / Policy Violation: ₱<?= number_format($dmgFine, 2) ?>
                      <?= !empty($bItem['policy_violated']) ? ' (' . htmlspecialchars($bItem['policy_violated']) . ')' : '' ?>
                    </span>
                    <div class="flex items-center gap-3">
                      <?php if (!empty($bItem['damage_proof_path'])): ?>
                        <a href="/bella_vista/<?= htmlspecialchars($bItem['damage_proof_path']) ?>" target="_blank"
                           class="underline font-bold text-rose-400 hover:opacity-80">
                          📷 View Attached Photo Proof →
                        </a>
                      <?php endif; ?>
                      <?php if (!$fineSettled): ?>
                        <button type="button"
                                onclick="openGuestQrFineModal(<?= (int)$bItem['booking_id'] ?>, '<?= htmlspecialchars($bItem['booking_ref'], ENT_QUOTES) ?>', <?= $balDue ?>, <?= $dmgFine ?>)"
                                class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3.5 py-1 rounded-full text-[10px] uppercase tracking-wider">
                          Pay via QR Now →
                        </button>
                      <?php else: ?>
                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-600 text-white font-bold text-[10px] uppercase">✓ Fine Settled</span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <?php if (!empty($bItem['inspection_notes'])): ?>
                    <p style="color: var(--text-secondary);">Inspection Report: <?= htmlspecialchars($bItem['inspection_notes']) ?></p>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <div id="cancellationPolicyBox" class="guest-panel hidden space-y-6">
    <!-- =========================================================
         2B. CANCELLATION POLICY & REFUND ELIGIBILITY BOX
    ========================================================== -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-7 py-5 flex flex-wrap justify-between items-center gap-3">
        <div>
          <span class="text-[10px] uppercase tracking-[0.25em] text-[#E2BE72] font-bold">Official Resort Policy</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Cancellation Policy &amp; Refund Eligibility</h2>
        </div>
        <span class="px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider bg-rose-500/25 border border-rose-300/40 text-rose-100">
          3-Day Rule Enforced
        </span>
      </div>

      <div class="p-6 space-y-5">
        <div class="p-4 rounded-2xl border border-amber-500/40 bg-amber-500/10 text-xs sm:text-sm space-y-1.5">
          <p class="font-bold text-amber-600 dark:text-amber-300 uppercase tracking-wider text-xs">Cancellation Rule:</p>
          <p class="leading-relaxed">
            <strong>Cancellations made less than 3 days prior to the check-in date are strictly non-refundable.</strong>
            If you cancel <strong>3 or more days prior</strong> to check-in, you get an <strong>automatic full refund</strong> of your downpayment. Otherwise, <strong>it is not refundable</strong>.
          </p>
        </div>

        <?php
          $cancellableBookings = array_values(array_filter($all_bookings, fn($b) => in_array(strtolower(trim($b['status'])), ['pending_verification', 'confirmed'], true)));
        ?>
        <?php if (empty($cancellableBookings)): ?>
          <p style="color: var(--text-muted);" class="text-xs">No active reservations available for cancellation.</p>
        <?php else: ?>
          <div class="grid md:grid-cols-2 gap-4">
            <?php foreach ($cancellableBookings as $cb): ?>
              <?php
                $daysLeft = (int)(new DateTime(date('Y-m-d')))->diff(new DateTime(date('Y-m-d', strtotime($cb['check_in']))))->format('%r%a');
                $isRefOk  = ($daysLeft >= 3);
              ?>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-col justify-between gap-3">
                <div class="space-y-1">
                  <div class="flex items-center justify-between gap-2">
                    <span style="color: var(--accent-primary);" class="font-mono font-bold text-sm"><?= htmlspecialchars($cb['booking_ref']) ?></span>
                    <span class="px-3 py-0.5 rounded-full text-[11px] font-bold uppercase <?= $isRefOk ? 'bg-emerald-500/20 text-emerald-500' : 'bg-rose-500/20 text-rose-500' ?>">
                      <?= $isRefOk ? "Refundable ({$daysLeft} days left)" : "It is not refundable ({$daysLeft} day/s left)" ?>
                    </span>
                  </div>
                  <p class="text-xs font-semibold"><?= htmlspecialchars($cb['room_code']) ?> • Check-In: <strong><?= htmlspecialchars($cb['check_in']) ?></strong></p>
                  <p class="text-xs">
                    Paid Downpayment: <strong style="color: var(--accent-gold);">₱<?= number_format((float)$cb['downpayment'], 2) ?></strong>
                    —
                    <?php if ($isRefOk): ?>
                      <span class="text-emerald-500 font-bold">Automatic Refund: ₱<?= number_format((float)$cb['downpayment'], 2) ?></span>
                    <?php else: ?>
                      <span class="text-rose-500 font-bold">It is not refundable (&lt; 3 days prior)</span>
                    <?php endif; ?>
                  </p>
                </div>

                <div class="flex justify-end">
                  <button type="button"
                          onclick="cancelMyBooking(<?= (int)$cb['booking_id'] ?>, '<?= htmlspecialchars($cb['booking_ref'], ENT_QUOTES) ?>', <?= $daysLeft ?>, <?= (float)$cb['downpayment'] ?>)"
                          class="<?= $isRefOk ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700' ?> text-white font-bold px-4 py-2 rounded-full uppercase tracking-wider text-[11px] shadow transition">
                    <?= $isRefOk ? 'Cancel & Get Automatic Refund' : 'Cancel Booking (Not Refundable)' ?>
                  </button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <!-- =========================================================
         2C. CANCELLED BOOKINGS & REFUND APPROVAL STATUS BOX
    ========================================================== -->
    <section id="cancelledBookingsBox" class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b flex flex-wrap justify-between items-center gap-3">
        <div>
          <span style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Cancelled Reservations Ledger</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Cancelled Bookings &amp; Refund Status</h2>
        </div>
        <span class="px-4 py-1.5 rounded-full text-xs font-bold bg-rose-500/15 text-rose-500">
          <?= count($cancelled_bookings) ?> Cancelled
        </span>
      </div>

      <div class="p-6 space-y-4">
        <div class="p-3.5 rounded-2xl bg-[#1E0733] border border-[#E2BE72]/40 text-white text-xs leading-relaxed">
          <strong class="text-[#E2BE72] uppercase tracking-wider">Note on Cancellation Rule:</strong>
          Cancellations made less than 3 days prior to the check-in date are strictly non-refundable. Automatic refund applies only when cancelled at least 3 days before check-in.
        </div>

        <div id="liveCancelledBookingsList" class="space-y-3">
          <?php if (empty($cancelled_bookings)): ?>
            <p style="color: var(--text-muted);" class="text-xs text-center py-4">No cancelled bookings found.</p>
          <?php else: ?>
            <?php foreach ($cancelled_bookings as $can): ?>
              <?php
                $rStat = $can['refund_status'] ?? 'non_refundable';
                $rAmt  = (float)($can['refund_amount'] ?? 0);
                $isRefApproved = ($rStat === 'refunded' && $rAmt > 0);
                $isRefEligible = in_array($rStat, ['eligible_full', 'partial'], true);
              ?>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="p-4 rounded-2xl border flex flex-wrap items-center justify-between gap-4">
                <div class="space-y-1">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="font-mono font-bold text-sm text-rose-500"><?= htmlspecialchars($can['booking_ref']) ?></span>
                    <span class="text-xs font-semibold">• <?= htmlspecialchars($can['room_code']) ?> (Check-In: <?= htmlspecialchars($can['check_in']) ?>)</span>
                  </div>
                  <p style="color: var(--text-secondary);" class="text-xs"><?= htmlspecialchars($can['cancel_reason'] ?? 'Cancelled reservation') ?></p>
                  <p class="text-xs">
                    Downpayment Paid: <strong>₱<?= number_format((float)$can['downpayment'], 2) ?></strong> •
                    Refund Approved: <strong class="<?= $isRefApproved ? 'text-emerald-500' : 'text-rose-500' ?>">₱<?= number_format($rAmt, 2) ?></strong>
                  </p>
                </div>

                <div>
                  <?php if ($isRefApproved): ?>
                    <span class="px-4 py-1.5 rounded-full text-xs font-extrabold uppercase bg-emerald-500/20 text-emerald-500 border border-emerald-500/40">
                      ✓ Refund Approved (₱<?= number_format($rAmt, 2) ?>)
                    </span>
                  <?php elseif ($isRefEligible): ?>
                    <button type="button" onclick="claimMyRefund(<?= (int)$can['booking_id'] ?>, '<?= htmlspecialchars($can['booking_ref'], ENT_QUOTES) ?>')"
                            class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow">
                      Get Refund Now
                    </button>
                  <?php else: ?>
                    <span class="px-4 py-1.5 rounded-full text-xs font-extrabold uppercase bg-rose-500/20 text-rose-500 border border-rose-500/40">
                      ✕ Not Refundable (₱0.00)
                    </span>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </section>
    </div>

    <!-- =========================================================
         3. FILIPINO FOOD MENU
    ========================================================== -->
    <?php if ($can_use_service_desk): ?>
      <section id="conciergeServiceSection" class="guest-panel hidden luxury-card rounded-3xl shadow-xl overflow-hidden">
        <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b flex flex-wrap items-center justify-between gap-2">
          <div>
            <span style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">In-Stay Concierge</span>
            <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Filipino Food Menu</h2>
            <p style="color: var(--text-secondary);" class="text-xs mt-1">Choose quantities by meal. Management reviews orders before sending them to Front Desk.</p>
          </div>
        </div>

        <form method="POST" class="p-7 space-y-6 text-sm">
          <input type="hidden" name="action" value="submit_request">
          <input type="hidden" name="booking_ref" value="<?= htmlspecialchars($booking['booking_ref']) ?>">

          <p style="color: var(--text-muted);" class="text-xs">
            Reservation <?= htmlspecialchars($booking['booking_ref']) ?> · Room <?= htmlspecialchars($booking['room_code']) ?>.
            Set each quantity to 0 if you do not want that item.
          </p>

          <div class="grid lg:grid-cols-2 gap-4">
            <?php foreach ($pinoyFoodMenu as $category => $items): ?>
              <fieldset style="border-color: var(--border-subtle);" class="rounded-2xl border p-4">
                <legend style="color: var(--accent-primary);" class="px-2 font-bold"><?= htmlspecialchars($category) ?></legend>
                <div class="grid sm:grid-cols-2 gap-3">
                  <?php foreach ($items as $itemKey => $item): ?>
                    <label style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="food-order-item rounded-xl border p-3 flex flex-col justify-between gap-3">
                      <span>
                        <span class="block font-bold"><?= htmlspecialchars($item['name']) ?></span>
                        <span style="color: var(--text-muted);" class="block text-xs mt-0.5"><?= htmlspecialchars($item['description']) ?></span>
                      </span>
                      <span class="flex items-center justify-between gap-2">
                        <span style="color: var(--text-secondary);" class="text-xs font-semibold">Quantity</span>
                        <input type="number" name="order[<?= htmlspecialchars($itemKey) ?>]" min="0" max="20" value="0" inputmode="numeric" aria-label="Quantity of <?= htmlspecialchars($item['name']) ?>"
                               style="background-color: var(--bg-card); border-color: var(--border-subtle); color: var(--text-primary);"
                               class="w-20 rounded-lg border px-2 py-1.5 text-center font-bold">
                      </span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>
            <?php endforeach; ?>
          </div>

          <div>
            <label for="foodOrderRemovalNote" style="color: var(--text-secondary);" class="block text-[11px] font-bold uppercase tracking-wider mb-1.5">Notes for items to remove</label>
            <textarea id="foodOrderRemovalNote" name="remove_note" rows="3" maxlength="500"
                      placeholder="For example: no onions in the bistek; no bagoong in the pinakbet."
                      style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                      class="w-full border rounded-xl px-4 py-2.5 focus:outline-none focus:border-[#CA9BF7]"></textarea>
          </div>

          <div class="flex justify-end">
            <button type="submit"
                    class="bg-gradient-to-r from-[#66315D] to-[#4D1C35] hover:opacity-95 text-white font-bold px-7 py-3 rounded-full text-xs uppercase tracking-[0.18em] shadow-lg transition">
              Send Order for Manager Review
            </button>
          </div>
        </form>
      </section>
    <?php endif; ?>

    <!-- =========================================================
         4. CHECK-OUT PANEL & ARCHIVE (WITH DESTRUCTION FINE + PROOF + PAY VIA QR AGAIN)
    ========================================================== -->
    <section id="checkOutHistorySection" class="guest-panel hidden space-y-5">
      <div>
        <span style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Member Check-Out Panel</span>
        <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Check-Out History & Destruction Fine Settlement</h2>
        <p style="color: var(--text-secondary);" class="text-xs mt-1">View completed stays, guest count, final price breakdown, attached damage proofs, and settle any fines via QR.</p>
      </div>

      <div id="liveCheckOutCards" class="space-y-5">
        <?php if (empty($checked_out_history)): ?>
          <div class="luxury-card rounded-3xl p-6 text-sm text-center shadow-md" style="color: var(--text-muted);">
            No completed check-out history yet.
          </div>
        <?php else: ?>
          <?php foreach ($checked_out_history as $co): ?>
            <?php
              $coFineApproved = ((int)($co['fine_approved'] ?? 0)) === 1;
              $coCombinedFine = (float)($co['damage_fee'] ?? 0) + (float)($co['smoking_fine'] ?? 0);
              $coFinePaidAmt  = max(0.0, (float)($co['fine_paid_amount'] ?? 0));
              if ($coFinePaidAmt <= 0 && ((int)($co['fine_settled'] ?? 0) === 1) && $coCombinedFine > 0) {
                  $coFinePaidAmt = $coCombinedFine;
              }
              $coUnpaidFine   = $coFineApproved ? max(0.0, $coCombinedFine - $coFinePaidAmt) : 0.00;
              $coDmgFine      = $coFineApproved ? $coCombinedFine : 0.00;
              $coSettled      = ($coUnpaidFine <= 0.009 && ($coCombinedFine > 0 || ((int)($co['fine_settled'] ?? 0)) === 1));
              $coFinalTotal   = (float)$co['grand_total'] + $coDmgFine;
              $coGuests       = max(1, (int)($co['num_guests'] ?? 1));
            ?>
            <?php $isCoDone = strtolower(trim($co['status'])) === 'checked_out'; ?>
            <div class="luxury-card rounded-3xl shadow-lg overflow-hidden">
              <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-7 py-3.5 flex flex-wrap justify-between items-center gap-2 text-sm">
                <span class="font-bold"><?= $isCoDone ? 'Completed Stay' : 'Active Stay Billing' ?>: <?= htmlspecialchars($co['booking_ref']) ?> • 👥 <?= $coGuests ?> Guest(s)</span>
                <span class="px-3 py-0.5 rounded-full text-[11px] font-bold uppercase <?= $isCoDone ? 'bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733]' : 'bg-amber-400 text-[#1E0733]' ?>">
                  <?= $isCoDone ? 'CHECKED OUT' : 'FINE APPROVED • FOR CHECK-OUT' ?>
                </span>
              </div>
              <div class="p-6 grid sm:grid-cols-2 lg:grid-cols-4 gap-4 text-sm">
                <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                  <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Guest Name & Pax</p>
                  <p class="font-semibold mt-0.5"><?= htmlspecialchars($co['guest_name']) ?></p>
                  <p class="text-xs font-bold mt-0.5" style="color: var(--accent-primary);">👥 <?= $coGuests ?> Pax</p>
                </div>
                <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                  <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Assigned Room</p>
                  <p class="font-semibold mt-0.5"><?= htmlspecialchars($co['room_code']) ?></p>
                </div>
                <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                  <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Stay Dates</p>
                  <p class="font-semibold mt-0.5"><?= htmlspecialchars($co['check_in']) ?> → <?= htmlspecialchars($co['check_out']) ?></p>
                </div>
                <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                  <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Final Total Amount</p>
                  <p style="color: var(--accent-gold);" class="font-serif text-xl font-bold">₱<?= number_format($coFinalTotal, 2) ?></p>
                  <?php if ($coDmgFine > 0): ?>
                    <span class="block text-[10px] font-bold text-rose-500 mt-0.5">(Includes ₱<?= number_format($coDmgFine, 2) ?> Destruction / Policy Fine)</span>
                  <?php endif; ?>
                </div>
              </div>

              <?php if ($coDmgFine > 0): ?>
                <div class="mx-6 mb-5 p-4 rounded-2xl bg-rose-500/15 border border-rose-500/40 text-xs space-y-2">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-bold uppercase tracking-wider text-rose-500">
                      ⚠ Fine for Destruction / Policy Violation: ₱<?= number_format($coDmgFine, 2) ?>
                      <?= !empty($co['policy_violated']) ? ' (' . htmlspecialchars($co['policy_violated']) . ')' : '' ?>
                      <?php if ($coFinePaidAmt > 0): ?>
                        • Paid: ₱<?= number_format($coFinePaidAmt, 2) ?>
                      <?php endif; ?>
                      <?php if (!$coSettled && $coUnpaidFine > 0): ?>
                        • Remaining Due: ₱<?= number_format($coUnpaidFine, 2) ?>
                      <?php endif; ?>
                    </span>
                    <div class="flex items-center gap-3">
                      <?php if (!empty($co['damage_proof_path'])): ?>
                        <a href="/bella_vista/<?= htmlspecialchars($co['damage_proof_path']) ?>" target="_blank"
                           class="underline font-bold text-rose-400 hover:opacity-80">
                          📷 View Attached Photo Proof →
                        </a>
                      <?php endif; ?>
                      <?php if (!$coSettled): ?>
                        <button type="button"
                                onclick="openGuestQrFineModal(<?= (int)$co['booking_id'] ?>, '<?= htmlspecialchars($co['booking_ref'], ENT_QUOTES) ?>', <?= $coUnpaidFine ?>, <?= $coUnpaidFine ?>)"
                                class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-4 py-1.5 rounded-full text-[11px] uppercase tracking-wider shadow">
                          Pay Remaining Fine (₱<?= number_format($coUnpaidFine, 2) ?>) via QR →
                        </button>
                      <?php else: ?>
                        <span class="px-3 py-1 rounded-full bg-emerald-600 text-white font-bold text-[10px] uppercase">✓ Paid via QR</span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <?php if (!empty($co['inspection_notes'])): ?>
                    <p style="color: var(--text-secondary);">Inspection Report: <?= htmlspecialchars($co['inspection_notes']) ?></p>
                  <?php endif; ?>
                </div>
              <?php endif; ?>

              <?php
                $rt = strtolower($co['room_type'] ?? '');
                $revCat = str_contains($rt, 'family') ? 'family' : (str_contains($rt, 'vip') ? 'vip' : (str_contains($rt, 'event') ? 'event' : 'standard'));

                // 7-Day Review Window Check mula sa check_out date
                $coRefDate   = !empty($co['checked_out_at']) ? $co['checked_out_at'] : ($co['check_out'] . ' 23:59:59');
                $daysSinceCo = (time() - strtotime($coRefDate)) / 86400;
                $canReviewCo = $isCoDone && ($daysSinceCo >= -1 && $daysSinceCo <= 7);
              ?>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="px-7 py-3.5 border-t flex flex-wrap items-center justify-between gap-3 text-xs">
                <span style="color: var(--text-muted);">
                  Reservation status: <?= $isCoDone ? 'checked out' : 'for check-out' ?>
                  <?php if ($isCoDone && !$canReviewCo): ?>
                    • <span class="italic">7-day review window closed</span>
                  <?php endif; ?>
                </span>
                <div class="flex items-center gap-5">
                  <?php if ($canReviewCo): ?>
                    <a href="/bella_vista/public/guest_home.php?review_room=<?= $revCat ?>&room_code=<?= urlencode($co['room_code']) ?>&booking_ref=<?= urlencode($co['booking_ref']) ?>#reviews"
                       style="color: var(--accent-gold);"
                       class="font-bold underline hover:opacity-80">
                      ★ Rate &amp; Review Room (Within 7 Days)
                    </a>
                  <?php endif; ?>
                  <a href="/bella_vista/public/guest_home.php?room_id=<?= (int)$co['room_id'] ?>#booking"
                     style="color: var(--accent-primary);"
                     class="font-bold underline hover:opacity-80">
                    Book <?= htmlspecialchars($co['room_code']) ?> Again →
                  </a>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <div id="notificationsSection" class="guest-panel hidden space-y-6">
    <!-- Live Notifications & Waitlist Alerts -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b flex flex-wrap items-center justify-between gap-2">
        <div>
          <span style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Real-Time Updates</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Notifications & Waitlist Alerts</h2>
          <p style="color: var(--text-secondary);" class="text-xs mt-1">Instant alerts when a waitlisted room opens up or your reservation updates.</p>
        </div>
      </div>
      <div id="liveNotificationsList" style="border-color: var(--border-subtle);" class="divide-y divide-[var(--border-subtle)]">
        <p style="color: var(--text-muted);" class="p-6 text-sm text-center">Loading alerts...</p>
      </div>
    </section>

    <!-- Sent Requests Status Table -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b">
        <span style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Concierge Log</span>
        <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Your Requests &amp; Orders</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Date & Time</th>
              <th class="p-4">Request / Order</th>
              <th class="p-4">Details</th>
              <th class="p-4">Status</th>
            </tr>
          </thead>
          <tbody id="liveServiceHistory" class="divide-y divide-[var(--border-subtle)]">
            <?php if (empty($my_requests)): ?>
              <tr>
                <td colspan="4" style="color: var(--text-muted);" class="p-6 text-center">
                  No requests or orders yet.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($my_requests as $req): ?>
                <tr>
                  <td style="color: var(--text-muted);" class="p-4 text-xs"><?= htmlspecialchars($req['created_at']) ?></td>
                  <td style="color: var(--accent-primary);" class="p-4 font-bold"><?= htmlspecialchars($req['subject']) ?></td>
                  <td style="color: var(--text-secondary);" class="p-4 whitespace-pre-line"><?= htmlspecialchars($req['message']) ?></td>
                  <td class="p-4">
                    <?php $stStaff = $req['staff_status'] ?? ''; ?>
                    <?php if ($stStaff === 'delivered'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-emerald-600/25 text-emerald-400 border border-emerald-500/40">
                        Delivered
                      </span>
                    <?php elseif ($stStaff === 'on_the_way'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-sky-500/20 text-sky-400 border border-sky-500/40">
                        On the Way
                      </span>
                    <?php elseif ($stStaff === 'not_available'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-rose-500/20 text-rose-400 border border-rose-500/40">
                        Not Available
                      </span>
                    <?php elseif ($stStaff === 'replied'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-purple-500/20 text-purple-300 border border-purple-400/40">
                        Replied to Staff
                      </span>
                    <?php elseif ($req['status'] === 'forwarded'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-emerald-500/20 text-emerald-500">
                        Dispatched to Staff
                      </span>
                    <?php elseif ($req['status'] === 'read'): ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-sky-500/20 text-sky-400">
                        Seen by Manager
                      </span>
                    <?php else: ?>
                      <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-amber-500/20 text-amber-500">
                        Pending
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
    </div>
  </main>

  <!-- Luxury Footer -->
  <footer class="bg-[#160526] text-white/80 border-t border-white/10 mt-12">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-12 grid md:grid-cols-3 gap-10">
      <div class="space-y-3">
        <div class="flex items-center gap-3.5">
          <div class="w-16 h-16 rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg shrink-0">
            <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
          </div>
          <div>
            <span class="font-serif text-2xl font-bold tracking-[0.16em] text-white block leading-none">BELLA VISTA</span>
            <span class="text-[10px] uppercase tracking-[0.25em] text-[#C5A059] block mt-1">Hotel & Events Place</span>
          </div>
        </div>
        <p class="text-xs text-white/65 leading-relaxed">
          An eco-chic boutique sanctuary nestled at the foothills of the mountains—celebrated for warm Filipino hospitality, picturesque views, and top-tier service.
        </p>
      </div>
      <div class="text-xs space-y-2">
        <p class="text-[10px] uppercase tracking-[0.24em] text-[#CA9BF7] font-bold">Member Quick Links</p>
        <ul class="space-y-1.5 text-white/70">
          <li><a href="/bella_vista/public/guest_home.php" class="hover:text-[#CA9BF7]">Home & Suites</a></li>
          <li><a href="/bella_vista/public/guest_home.php#booking" class="hover:text-[#CA9BF7]">Online Reservations</a></li>
          <li><a href="/bella_vista/public/contact_manager.php" class="hover:text-[#CA9BF7]">Contact Manager</a></li>
        </ul>
      </div>
      <div class="text-xs space-y-2">
        <p class="text-[10px] uppercase tracking-[0.24em] text-[#CA9BF7] font-bold">Stay Hours</p>
        <p class="text-white/70">Operating Days: Mon – Sun</p>
        <p class="text-white/70">Check-In: 2:00 PM • Check-Out: 12:00 NN</p>
      </div>
    </div>
    <div class="border-t border-white/10 py-4 text-center text-[11px] text-white/50">
      © <?= date('Y') ?> Bella Vista Hotel & Events Place. All Rights Reserved.
    </div>
  </footer>

  <!-- PAY DESTRUCTION FINE / CHECK-OUT BALANCE VIA QR MODAL -->
  <div id="guestQrFineModal" class="hidden fixed inset-0 z-[120] items-center justify-center bg-black/80 backdrop-blur-sm p-4 overflow-y-auto">
    <div class="relative w-full max-w-md bg-[#1E0733] text-white border-2 border-[#E2BE72] rounded-3xl shadow-2xl p-7 text-center space-y-4 my-6">
      <button type="button" onclick="closeGuestQrFineModal()"
              class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs">
        ✕
      </button>

      <span class="block text-[10px] uppercase tracking-[0.26em] text-[#CA9BF7] font-bold">Check-Out QR Settlement</span>
      <h3 class="font-serif text-2xl font-bold text-[#E2BE72]">Pay Fine / Balance via QR</h3>
      <p id="gQrRefLabel" class="text-xs font-mono text-white/80"></p>

      <div class="p-3 rounded-2xl bg-white/10 border border-[#E2BE72]/50">
        <span class="block text-[10px] uppercase tracking-wider text-white/75">Total Amount Due</span>
        <span id="gQrAmountLabel" class="font-serif text-3xl font-extrabold text-[#E2BE72]">₱0.00</span>
      </div>

      <div id="gQrProofPreviewBox" class="hidden p-3 rounded-2xl bg-rose-500/15 border border-rose-400/50 text-left space-y-2">
        <div class="flex items-center justify-between gap-2">
          <span class="text-[10px] font-bold uppercase tracking-wider text-rose-300">📷 Attached Violation / Damage Proof</span>
          <a id="gQrProofFullLink" href="#" target="_blank" class="text-[11px] font-bold underline text-[#E2BE72]">Open Full Photo →</a>
        </div>
        <p id="gQrProofNotes" class="text-[11px] text-white/80"></p>
        <img id="gQrProofImg" src="" alt="Damage Proof" class="w-full max-h-36 object-cover rounded-xl border border-white/20">
      </div>

      <img src="<?= htmlspecialchars($qr_path) ?>" alt="Official Payment QR" class="w-44 h-44 mx-auto rounded-2xl bg-white p-2 object-contain shadow-lg">
      <p class="text-xs font-bold"><?= htmlspecialchars($payment['account_name'] ?? 'Bella Vista Hotel & Events') ?> • <?= htmlspecialchars($payment['account_number'] ?? '0917-888-2021') ?></p>

      <form id="guestQrFineForm" onsubmit="submitGuestFineQrPayment(event)" class="text-left space-y-3 pt-1">
        <input type="hidden" id="gQrBookingId" name="booking_id">
        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-white/85 mb-1">GCash / Bank Reference Number</label>
          <input type="text" name="fine_payment_ref_no" id="gQrRefInput" required minlength="11" maxlength="13" inputmode="numeric" pattern="[0-9]{11,13}"
                 placeholder="Enter 11 to 13 digits"
                 oninput="this.value = this.value.replace(/\D/g, '').slice(0, 13);"
                 onpaste="setTimeout(() => { this.value = this.value.replace(/\D/g, '').slice(0, 13); }, 0);"
                 class="w-full bg-white/10 border border-white/25 rounded-xl px-3.5 py-2.5 text-sm text-white">
        </div>
        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-white/85 mb-1">Upload QR Payment Receipt Screenshot *</label>
          <input type="file" name="fine_payment_proof" id="gQrProofInput" required accept="image/jpeg,image/png,image/webp"
                 class="w-full bg-white/10 border border-white/25 rounded-xl px-3 py-2 text-xs text-white">
        </div>
        <p id="gQrStatusMsg" class="hidden text-xs font-semibold"></p>
        <button type="submit" id="gQrSubmitBtn"
                class="w-full bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold py-3 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
          Submit QR Payment Proof →
        </button>
      </form>
    </div>
  </div>

  <!-- DIGITAL CHECK-IN PASS & OFFICIAL RECEIPT MODAL (FOR FRONT DESK PRESENTATION) -->
  <div id="digitalReceiptModal" class="hidden fixed inset-0 z-[125] items-center justify-center bg-black/80 backdrop-blur-md p-4 overflow-y-auto">
    <div class="relative w-full max-w-lg bg-white text-[#1E0733] border-2 border-[#C5A059] rounded-3xl shadow-2xl overflow-hidden my-6">
      <!-- Top Luxury Header -->
      <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-6 py-5 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3.5">
          <div class="w-14 h-14 rounded-full border-2 border-[#E2BE72]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg shrink-0">
            <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
          </div>
          <div>
            <span class="text-[10px] uppercase tracking-[0.26em] text-[#E2BE72] font-bold block">Bella Vista Hotel & Events Place</span>
            <h3 class="font-serif text-2xl font-bold tracking-wide leading-tight">Digital Check-In Pass & Receipt</h3>
          </div>
        </div>
        <button type="button" onclick="closeDigitalReceiptModal()"
                class="no-print-receipt w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 text-white flex items-center justify-center text-xs shrink-0">
          ✕
        </button>
      </div>

      <!-- Ticket Perforation Banner + QR Code -->
      <div class="px-6 pt-5 pb-4 bg-[#FAF7F9] border-b border-dashed border-stone-300 flex flex-col sm:flex-row items-center justify-between gap-4">
        <div class="text-center sm:text-left space-y-1">
          <span class="text-[10px] uppercase tracking-widest text-stone-500 font-bold block">Booking Reference</span>
          <p id="drBookingRef" class="font-mono text-2xl font-extrabold text-[#66315D] tracking-wider">BV-0000</p>
          <span id="drStatusBadge" class="inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800">
            CONFIRMED
          </span>
          <p class="text-[11px] text-stone-500 pt-1">Present this pass & valid ID at the Front Desk upon arrival.</p>
        </div>
        <div class="shrink-0 bg-white p-2 rounded-2xl border border-stone-200 shadow-sm text-center">
          <img id="drQrImg" src="" alt="Check-In QR" class="w-24 h-24 object-contain mx-auto">
          <span class="block text-[9px] font-mono text-stone-400 mt-1">SCAN AT FRONT DESK</span>
        </div>
      </div>

      <!-- Guest & Stay Details -->
      <div class="p-6 space-y-4 text-xs">
        <div class="grid grid-cols-2 gap-3 bg-[#F3EBF1]/60 p-4 rounded-2xl border border-[#66315D]/15">
          <div>
            <span class="text-[10px] uppercase font-bold text-stone-500 block">Registered Guest</span>
            <p id="drGuestName" class="font-bold text-sm text-[#1E0733] mt-0.5">—</p>
            <p id="drGuestContact" class="text-[11px] text-stone-600 mt-0.5">—</p>
          </div>
          <div>
            <span class="text-[10px] uppercase font-bold text-stone-500 block">Assigned Suite / Venue</span>
            <p id="drRoomInfo" class="font-bold text-sm text-[#66315D] mt-0.5">—</p>
            <p id="drGuestCount" class="text-[11px] font-bold text-stone-700 mt-0.5">—</p>
          </div>
          <div>
            <span class="text-[10px] uppercase font-bold text-stone-500 block">Check-In Schedule</span>
            <p id="drCheckIn" class="font-bold text-stone-800 mt-0.5">—</p>
          </div>
          <div>
            <span class="text-[10px] uppercase font-bold text-stone-500 block">Check-Out Schedule</span>
            <p id="drCheckOut" class="font-bold text-stone-800 mt-0.5">—</p>
          </div>
        </div>

        <!-- Payment Breakdown -->
        <div class="border border-stone-200 rounded-2xl p-4 space-y-2">
          <p class="text-[10px] uppercase tracking-wider font-extrabold text-stone-500 border-b border-stone-200 pb-1.5">Official Payment Summary</p>
          <div class="flex justify-between">
            <span class="text-stone-600">Payment Reference No.:</span>
            <span id="drPayRef" class="font-mono font-bold text-stone-900">—</span>
          </div>
          <div class="flex justify-between">
            <span class="text-stone-600">Total Stay Amount:</span>
            <span id="drGrandTotal" class="font-bold text-stone-900">₱0.00</span>
          </div>
          <div id="drFineRow" class="hidden flex justify-between text-rose-600 font-semibold">
            <span>Policy / Damage Fee:</span>
            <span id="drFineAmt">₱0.00</span>
          </div>
          <div class="flex justify-between text-emerald-700 font-bold">
            <span>Downpayment Paid:</span>
            <span id="drDpPaid">- ₱0.00</span>
          </div>
          <div class="border-t border-dashed border-stone-300 pt-2 flex justify-between items-center">
            <span class="font-extrabold uppercase text-[11px] text-[#1E0733]">Remaining Balance Upon Check-In:</span>
            <span id="drBalanceDue" class="font-serif text-xl font-extrabold text-[#66315D]">₱0.00</span>
          </div>
        </div>

        <!-- Action Buttons -->
        <div class="no-print-receipt flex flex-col sm:flex-row gap-2.5 pt-1">
          <button type="button" onclick="window.print()"
                  class="flex-1 bg-gradient-to-r from-[#1E0733] to-[#66315D] text-white font-bold py-3 rounded-full text-xs uppercase tracking-wider shadow-md hover:opacity-95 transition">
            🖨️ Print / Save PDF Pass
          </button>
          <button type="button" onclick="closeDigitalReceiptModal()"
                  class="sm:w-1/3 border border-stone-300 text-stone-700 font-bold py-3 rounded-full text-xs uppercase tracking-wider hover:bg-stone-100 transition">
            Close
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- CUSTOM CENTER FLOATING CONFIRMATION & ALERT MODAL (NO BROWSER "localhost says") -->
  <div id="bvDashDialogModal" class="hidden fixed inset-0 z-[130] items-center justify-center bg-black/75 backdrop-blur-sm p-4">
    <div id="bvDashDialogBox" class="relative w-full max-w-md rounded-3xl shadow-2xl border border-[#CA9BF7]/50 bg-[#1E0733] text-white p-7 text-center space-y-4">
      <div id="bvDashDialogIcon" class="w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl bg-[#CA9BF7]/20 border border-[#CA9BF7] text-[#E2BE72]">
        !
      </div>
      <span id="bvDashDialogTag" class="block text-[10px] uppercase tracking-[0.28em] font-bold text-[#E2BE72]">
        Confirmation Required
      </span>
      <h3 id="bvDashDialogTitle" class="font-serif text-2xl font-bold text-white"></h3>
      <p id="bvDashDialogBody" class="text-xs sm:text-sm text-white/80 leading-relaxed"></p>
      <div id="bvDashDialogActions" class="flex flex-wrap items-center justify-center gap-3 pt-2"></div>
    </div>
  </div>

<script>
  var bvDashNotifSig = '';

function openGuestPanel(panelId) {
  document.querySelectorAll('.guest-panel').forEach(el => el.classList.add('hidden'));
  const target = document.getElementById(panelId);
  if (target) target.classList.remove('hidden');

  document.querySelectorAll('.guest-tab-btn').forEach(btn => {
    btn.classList.remove('guest-active-pill');
  });
  const activeBtn = document.getElementById('gTabBtn-' + panelId);
  if (activeBtn) {
    activeBtn.classList.add('guest-active-pill');
  }
  localStorage.setItem('bv_guest_active_tab', panelId);

  if (panelId === 'notificationsSection') {
    markDashboardNotifsSeen();
  }
}

function openNotificationsFromBell() {
  openGuestPanel('notificationsSection');
  history.replaceState(null, '', '#notificationsSection');
  const sec = document.getElementById('notificationsSection');
  if (sec) {
    sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
}

window.addEventListener('hashchange', () => {
  const hashTab = (window.location.hash || '').replace('#', '');
  if (hashTab && document.getElementById(hashTab)) {
    openGuestPanel(hashTab);
  }
});

const savedGuestTab = (window.location.hash || '').replace('#', '') || localStorage.getItem('bv_guest_active_tab');
if (savedGuestTab && document.getElementById(savedGuestTab)) {
  openGuestPanel(savedGuestTab);
}
// === THEME SWITCHER ===
function applyBvTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  localStorage.setItem('bv_theme', theme);
  const icon = document.getElementById('themeIcon');
  const label = document.getElementById('themeLabel');
  if (icon && label) {
    if (theme === 'dark') {
      icon.textContent = '☀️';
      label.textContent = 'Light';
    } else {
      icon.textContent = '🌙';
      label.textContent = 'Dark';
    }
  }
}
function toggleBvTheme() {
  const current = document.documentElement.getAttribute('data-theme') || 'light';
  applyBvTheme(current === 'dark' ? 'light' : 'dark');
}
applyBvTheme(localStorage.getItem('bv_theme') || 'light');

function openDigitalReceiptModal(data) {
  if (!data) return;
  const st = String(data.status || '').toLowerCase();
  const badgeEl = document.getElementById('drStatusBadge');

  document.getElementById('drBookingRef').textContent = data.booking_ref || '—';
  badgeEl.textContent = st.replace('_', ' ').toUpperCase();
  badgeEl.className = st === 'confirmed'
    ? 'inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800'
    : (st === 'checked_in'
        ? 'inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-sky-100 text-sky-800'
        : (st === 'pending_verification'
            ? 'inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-amber-100 text-amber-800'
            : 'inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-purple-100 text-purple-800'));

  const qrPayload = encodeURIComponent(`BELLA-VISTA|${data.booking_ref}|${data.room_code}|${data.check_in}`);
  document.getElementById('drQrImg').src = `https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=${qrPayload}`;

  document.getElementById('drGuestName').textContent = data.guest_name || '—';
  document.getElementById('drGuestContact').textContent = [data.guest_email, data.guest_phone].filter(Boolean).join(' • ');
  document.getElementById('drRoomInfo').textContent = `${data.room_code} (${data.room_type})`;
  document.getElementById('drGuestCount').textContent = `👥 ${data.num_guests || 1} Guest(s)` + (Number(data.extra_pax) > 0 ? ` (+${data.extra_pax} Extra Pax)` : '');
  document.getElementById('drCheckIn').textContent = `${data.check_in} • 2:00 PM`;
  document.getElementById('drCheckOut').textContent = `${data.check_out} • 12:00 NN`;

  document.getElementById('drPayRef').textContent = data.payment_ref_no || 'N/A';
  document.getElementById('drGrandTotal').textContent = '₱' + Number(data.grand_total || 0).toLocaleString('en-PH', { minimumFractionDigits: 2 });
  document.getElementById('drDpPaid').textContent = '- ₱' + Number(data.downpayment || 0).toLocaleString('en-PH', { minimumFractionDigits: 2 });

  const fineAmt = Number(data.damage_fee || 0);
  const fineRow = document.getElementById('drFineRow');
  if (fineAmt > 0) {
    fineRow.classList.remove('hidden');
    document.getElementById('drFineAmt').textContent = '+ ₱' + fineAmt.toLocaleString('en-PH', { minimumFractionDigits: 2 }) + (Number(data.fine_settled) === 1 ? ' (Settled)' : '');
  } else {
    fineRow.classList.add('hidden');
  }

  const isFullyPaid = (st === 'checked_out') || (Number(data.balance_due ?? 0) <= 0);
  const bal = isFullyPaid ? 0 : Number(data.balance_due ?? Math.max(0, Number(data.grand_total || 0) - Number(data.downpayment || 0)));

  if (isFullyPaid) {
    badgeEl.textContent = '100% FULLY PAID';
    badgeEl.className = 'inline-block px-3 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800 border border-emerald-300';
    const totalSettled = Number(data.grand_total || 0) + fineAmt;
    document.getElementById('drDpPaid').textContent = '- ₱' + totalSettled.toLocaleString('en-PH', { minimumFractionDigits: 2 }) + ' (100% Paid)';
  }

  const balEl = document.getElementById('drBalanceDue');
  balEl.textContent = '₱' + bal.toLocaleString('en-PH', { minimumFractionDigits: 2 });
  balEl.className = bal > 0
    ? 'font-serif text-xl font-extrabold text-rose-600'
    : 'font-serif text-xl font-extrabold text-emerald-600';

  const modal = document.getElementById('digitalReceiptModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeDigitalReceiptModal() {
  const modal = document.getElementById('digitalReceiptModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

document.getElementById('digitalReceiptModal')?.addEventListener('click', function (e) {
  if (e.target === this) closeDigitalReceiptModal();
});

function openGuestQrFineModal(bookingId, bookingRef, totalDue, fineAmt, proofPath = '', notes = '') {
  document.getElementById('gQrBookingId').value = bookingId;
  document.getElementById('gQrRefLabel').textContent = `Reservation: ${bookingRef}` + (fineAmt > 0 ? ` (Includes ₱${Number(fineAmt).toLocaleString()} Policy Fine)` : '');
  document.getElementById('gQrAmountLabel').textContent = '₱' + Number(totalDue).toLocaleString('en-US', { minimumFractionDigits: 2 });
  document.getElementById('gQrStatusMsg').classList.add('hidden');

  const proofBox = document.getElementById('gQrProofPreviewBox');
  if (proofPath) {
    const fullUrl = proofPath.startsWith('http') ? proofPath : `/bella_vista/${proofPath.replace(/^\/+/, '')}`;
    document.getElementById('gQrProofImg').src = fullUrl;
    document.getElementById('gQrProofFullLink').href = fullUrl;
    document.getElementById('gQrProofNotes').textContent = notes || 'Inspection proof attached by Front Desk.';
    proofBox.classList.remove('hidden');
  } else {
    proofBox.classList.add('hidden');
  }

  const m = document.getElementById('guestQrFineModal');
  m.classList.remove('hidden');
  m.classList.add('flex');
}

function closeGuestQrFineModal() {
  const m = document.getElementById('guestQrFineModal');
  m.classList.add('hidden');
  m.classList.remove('flex');
}

async function submitGuestFineQrPayment(e) {
  e.preventDefault();
  const btn = document.getElementById('gQrSubmitBtn');
  const msg = document.getElementById('gQrStatusMsg');
  const refInput = document.getElementById('gQrRefInput');
  const cleanRef = (refInput ? refInput.value : '').replace(/\D/g, '').slice(0, 13);
  if (refInput) refInput.value = cleanRef;

  if (!/^\d{11,13}$/.test(cleanRef)) {
    msg.classList.remove('hidden');
    msg.className = 'text-xs font-semibold text-rose-400';
    msg.textContent = 'GCash / Bank Reference Number must be 11 to 13 digits only.';
    refInput?.focus();
    return;
  }

  btn.disabled = true;
  btn.textContent = 'Uploading QR Proof...';

  const formData = new FormData(document.getElementById('guestQrFineForm'));
  formData.append('action', 'submit_fine_qr_payment');

 try {
    const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body: formData });
    const rawText = await res.text();
    let data;
    try {
      data = JSON.parse(rawText);
    } catch (parseErr) {
      msg.classList.remove('hidden');
      msg.className = 'text-xs font-semibold text-rose-400';
      msg.textContent = 'Server error: ' + rawText.replace(/<[^>]*>/g, '').trim().slice(0, 140);
      return;
    }

    msg.classList.remove('hidden');
    if (data.error) {
      msg.className = 'text-xs font-semibold text-rose-400';
      msg.textContent = data.error;
    } else {
      msg.className = 'text-xs font-semibold text-emerald-400';
      msg.textContent = data.message;
      setTimeout(() => location.reload(), 1200);
    }
  } catch (err) {
    msg.classList.remove('hidden');
    msg.className = 'text-xs font-semibold text-rose-400';
    msg.textContent = 'Connection error: ' + (err.message || 'Please try again.');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Submit QR Payment Proof →';
  }
}

function closeBvDashDialog() {
  const modal = document.getElementById('bvDashDialogModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function showBvDashAlert(title, message, isError = false, onOk = null) {
  const modal   = document.getElementById('bvDashDialogModal');
  const box     = document.getElementById('bvDashDialogBox');
  const icon    = document.getElementById('bvDashDialogIcon');
  const tag     = document.getElementById('bvDashDialogTag');
  const actions = document.getElementById('bvDashDialogActions');
  if (!modal) return;

  box.className  = isError
    ? 'relative w-full max-w-md rounded-3xl shadow-2xl border border-rose-400/50 bg-[#1E0733] text-white p-7 text-center space-y-4'
    : 'relative w-full max-w-md rounded-3xl shadow-2xl border border-[#CA9BF7]/50 bg-[#1E0733] text-white p-7 text-center space-y-4';
  icon.className = isError
    ? 'w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl bg-rose-500/20 border border-rose-400 text-rose-300'
    : 'w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl bg-[#CA9BF7]/20 border border-[#CA9BF7] text-[#E2BE72]';
  icon.textContent = isError ? '!' : '✓';
  tag.className    = isError
    ? 'block text-[10px] uppercase tracking-[0.28em] font-bold text-rose-300'
    : 'block text-[10px] uppercase tracking-[0.28em] font-bold text-[#E2BE72]';
  tag.textContent  = isError ? 'Action Required' : 'Bella Vista Notice';

  document.getElementById('bvDashDialogTitle').textContent = title;
  document.getElementById('bvDashDialogBody').textContent  = message;

  actions.innerHTML = `
    <button type="button" id="bvDashAlertOkBtn"
            class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-8 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
      OK
    </button>
  `;
  document.getElementById('bvDashAlertOkBtn').onclick = () => {
    closeBvDashDialog();
    if (typeof onOk === 'function') onOk();
  };

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function showBvDashConfirm(title, message, confirmLabel, onConfirm) {
  const modal   = document.getElementById('bvDashDialogModal');
  const box     = document.getElementById('bvDashDialogBox');
  const icon    = document.getElementById('bvDashDialogIcon');
  const tag     = document.getElementById('bvDashDialogTag');
  const actions = document.getElementById('bvDashDialogActions');
  if (!modal) return;

  box.className    = 'relative w-full max-w-md rounded-3xl shadow-2xl border border-[#CA9BF7]/50 bg-[#1E0733] text-white p-7 text-center space-y-4';
  icon.className   = 'w-14 h-14 mx-auto rounded-full flex items-center justify-center text-2xl bg-rose-500/20 border border-rose-400 text-rose-300';
  icon.textContent = '!';
  tag.className    = 'block text-[10px] uppercase tracking-[0.28em] font-bold text-[#E2BE72]';
  tag.textContent  = 'Confirmation Required';

  document.getElementById('bvDashDialogTitle').textContent = title;
  document.getElementById('bvDashDialogBody').textContent  = message;

  actions.innerHTML = `
    <button type="button" id="bvDashConfirmProceedBtn"
            class="bg-gradient-to-r from-rose-500 to-rose-600 hover:opacity-95 text-white font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg transition">
      ${confirmLabel}
    </button>
    <button type="button" onclick="closeBvDashDialog()"
            class="border border-white/25 hover:bg-white/10 text-white px-5 py-2.5 rounded-full text-xs font-semibold transition">
      Cancel
    </button>
  `;
  document.getElementById('bvDashConfirmProceedBtn').onclick = () => {
    closeBvDashDialog();
    onConfirm();
  };

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function cancelMyBooking(bookingId, bookingRef, daysPrior = null, downpayment = 0) {
  const policyText = daysPrior !== null
    ? (daysPrior >= 3
        ? `Eligible for Automatic Refund of ₱${Number(downpayment).toLocaleString('en-PH', { minimumFractionDigits: 2 })} (${daysPrior} days prior to check-in).`
        : 'It is not refundable (cancellations made less than 3 days prior to the check-in date are strictly non-refundable).')
    : 'Cancellations made less than 3 days prior to check-in are strictly non-refundable; 3+ days prior qualify for automatic refund.';

  showBvDashConfirm(
    'Are you really wanna cancel this?',
    `${bookingRef} — ${policyText}`,
    'Yes, Cancel Booking',
    async () => {
      const body = new URLSearchParams({
        action: 'guest_cancel_booking',
        booking_id: bookingId
      });

      const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
      const data = await res.json();

      if (data.error) {
        showBvDashAlert('Cancellation Failed', data.error, true);
      } else {
        showBvDashAlert('Reservation Cancelled', data.message, false, () => location.reload());
      }
    }
  );
}

function claimMyRefund(bookingId, bookingRef) {
  showBvDashConfirm(
    `Claim Approved Refund for ${bookingRef}?`,
    'Your downpayment refund will be marked as Approved & Released.',
    'Get Refund Now',
    async () => {
      const body = new URLSearchParams({
        action: 'claim_guest_refund',
        booking_id: bookingId
      });
      const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
      const data = await res.json();
      if (data.error) {
        showBvDashAlert('Not Refundable', data.error, true);
      } else {
        showBvDashAlert('Refund Approved', data.message, false, () => location.reload());
      }
    }
  );
}

function escapeGuestServiceHtml(value) {
  const escaped = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
  return String(value ?? '').replace(/[&<>"']/g, character => escaped[character]);
}

async function syncServiceDeskHistory() {
  const res = await fetch('/bella_vista/public/realtime_api.php?action=guest_state');
  const data = await res.json();
  if (!data.logged_in) {
    window.location.href = '/bella_vista/public/index.php';
    return;
  }

  // Auto Pop-Up Notification kapag Time for Check-In o Time for Check-Out na ang guest
  if (Array.isArray(data.bookings)) {
    const now = new Date();
    const todayStr = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');

    for (const b of data.bookings) {
      const st = String(b.status || '').toLowerCase();
      const ciDate = String(b.check_in || '').slice(0, 10);
      const coDate = String(b.check_out || '').slice(0, 10);

      // 1. Time for Check-In
      if (st === 'confirmed' && ciDate && ciDate <= todayStr) {
        const ciPopupKey = 'bv_guest_ci_due_' + b.booking_id + '_' + todayStr;
        if (!sessionStorage.getItem(ciPopupKey)) {
          sessionStorage.setItem(ciPopupKey, '1');
          showBvDashAlert(
            'Time for Check-In!',
            `Your reservation ${b.booking_ref} (${b.room_code}) is scheduled for check-in today (2:00 PM). Please proceed to the Front Desk with your Digital Check-In Pass & Valid ID.`,
            false,
            () => openGuestPanel('activeReservationSection')
          );
          break;
        }
      }

      // 2. Time for Check-Out
      if (st === 'checked_in' && coDate && coDate <= todayStr) {
        const coPopupKey = 'bv_guest_co_due_' + b.booking_id + '_' + todayStr;
        if (!sessionStorage.getItem(coPopupKey)) {
          sessionStorage.setItem(coPopupKey, '1');
          showBvDashAlert(
            'Time for Check-Out!',
            `Your stay for ${b.booking_ref} (${b.room_code}) is due for check-out today (12:00 NN). Please prepare your belongings and settle any remaining balance or room charges.`,
            true,
            () => openGuestPanel('checkOutHistorySection')
          );
          break;
        }
      }
    }
  }

  // 0. Live Update Tracking Status Table (Synced with Front Desk updates - 4-Step Pin Stepper)
  const trackBody = document.getElementById('liveTrackingTableBody');
  if (trackBody && Array.isArray(data.bookings)) {
    if (data.bookings.length === 0) {
      trackBody.innerHTML = `<tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center">No bookings to track yet.</td></tr>`;
    } else {
      const stepsMeta = [
        { num: 1, label: 'Pending' },
        { num: 2, label: 'Booking Confirmed' },
        { num: 3, label: 'Checked-In' },
        { num: 4, label: 'Checked-Out' }
      ];

      trackBody.innerHTML = data.bookings.map(tb => {
        const curStep = Number(tb.tracking_step ?? 0);
        const stepperHtml = curStep === 0
          ? `<span class="px-3 py-1 rounded-full text-xs font-extrabold uppercase bg-rose-500/20 text-rose-500">Cancelled</span>`
          : `<div class="bv-stepper" aria-label="Booking Tracking Progress">
              ${stepsMeta.map(s => {
                const cls = s.num < curStep ? 'is-done' : (s.num === curStep ? 'is-active' : '');
                return `
                  <div class="bv-step ${cls}">
                    <div class="bv-step-circle"><span>${s.num}</span></div>
                    <span class="bv-step-label">${s.label}</span>
                  </div>
                `;
              }).join('')}
            </div>`;

        return `
          <tr>
            <td class="p-4">
              <span style="color: var(--accent-primary);" class="font-mono font-bold block">${tb.booking_ref}</span>
              <span class="font-semibold text-xs">${tb.room_code} • 👥 ${tb.num_guests || 1} Guest(s)</span>
            </td>
            <td class="p-4">${stepperHtml}</td>
            <td class="p-4 font-bold text-xs">${tb.reservation_status || tb.status}</td>
            <td class="p-4 font-mono font-bold text-xs">${tb.room_tracking_code || 'VR / VCI'}</td>
            <td style="color: var(--text-secondary);" class="p-4 text-xs max-w-sm">${tb.tracking_action || ''}</td>
          </tr>
        `;
      }).join('');
    }
  }

  // 0B. Live Sync All Booked Reservations & Digital Receipt Payloads (50% DP -> 100% Fully Paid)
  const allBox = document.getElementById('liveAllBookingsBox');
  if (allBox && Array.isArray(data.bookings) && data.bookings.length > 0) {
    allBox.innerHTML = data.bookings.map(bItem => {
      const st          = String(bItem.status || '').toLowerCase();
      const numGuests   = Math.max(1, Number(bItem.num_guests || 1));
      const extraPax     = Number(bItem.extra_pax_count || 0);
      const extraFee     = Number(bItem.extra_pax_fee || 0);
      const fineApproved = Number(bItem.fine_approved || 0) === 1;
      const dmgFine      = fineApproved ? Number(bItem.damage_fee || 0) : 0;
      const fineSettled  = Number(bItem.fine_settled || 0) === 1 || Boolean(bItem.fine_payment_proof_path);
      const grandTotal   = Number(bItem.grand_total || 0);
      const isFullPaid  = (st === 'checked_out') || (Number(bItem.balance ?? 0) <= 0) || (Number(bItem.downpayment || 0) >= grandTotal && dmgFine <= 0);
      const dpPaid      = isFullPaid ? grandTotal : Number(bItem.downpayment || 0);
      const balDue      = isFullPaid ? 0 : Math.max(0, Number(bItem.balance ?? (grandTotal - dpPaid)));

      const badgeClass = st === 'pending_verification'
        ? 'bg-amber-400 text-[#1E0733]'
        : (st === 'confirmed'
            ? 'bg-emerald-400 text-[#1E0733]'
            : (st === 'checked_in'
                ? 'bg-sky-400 text-[#1E0733]'
                : (st === 'cancelled'
                    ? 'bg-rose-500 text-white'
                    : 'bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733]')));

      const payloadJson = JSON.stringify({
        booking_ref:    bItem.booking_ref,
        guest_name:     bItem.guest_name,
        guest_email:    bItem.guest_email,
        guest_phone:    bItem.guest_phone || '',
        room_code:      bItem.room_code,
        room_type:      bItem.room_type,
        num_guests:     numGuests,
        extra_pax:      extraPax,
        extra_fee:      extraFee,
        check_in:       bItem.check_in,
        check_out:      bItem.check_out,
        grand_total:    grandTotal,
        downpayment:    dpPaid,
        damage_fee:     dmgFine,
        fine_settled:   isFullPaid ? 1 : (fineSettled ? 1 : 0),
        balance_due:    balDue,
        payment_ref_no: bItem.fine_payment_ref_no || bItem.payment_ref_no || 'N/A',
        status:         st,
        created_at:     bItem.created_at || ''
      }).replace(/'/g, '&#39;').replace(/"/g, '&quot;');

      return `
        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="rounded-2xl border overflow-hidden transition">
          <div class="px-5 py-3.5 border-b border-[var(--border-subtle)] flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2.5">
              <span style="color: var(--accent-primary);" class="font-mono font-bold text-sm">${bItem.booking_ref}</span>
              <span class="text-xs font-semibold">• ${bItem.room_code} (${bItem.room_type})</span>
              <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#66315D] text-white">👥 ${numGuests} Guest(s)</span>
            </div>
            <div class="flex items-center gap-2">
              ${isFullPaid && st !== 'cancelled' ? '<span class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-emerald-500/20 text-emerald-500 border border-emerald-500/40">100% Fully Paid</span>' : ''}
              <span class="px-3 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider ${badgeClass}">${st.replace('_', ' ')}</span>
            </div>
          </div>
          <div class="p-5 grid sm:grid-cols-2 lg:grid-cols-4 gap-4 text-xs">
            <div>
              <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">Guest Name & Count</p>
              <p class="font-semibold text-sm mt-0.5">${bItem.guest_name}</p>
              <p class="font-bold text-xs mt-0.5" style="color: var(--accent-primary);">${numGuests} Pax Total ${extraPax > 0 ? `(+${extraPax} Extra Pax)` : ''}</p>
            </div>
            <div>
              <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">Stay Dates</p>
              <p class="font-semibold text-sm mt-0.5">${bItem.check_in} → ${bItem.check_out}</p>
            </div>
            <div class="p-3 rounded-xl border border-[#C5A059]/45 bg-[#C5A059]/10">
              <p style="color: var(--text-muted);" class="uppercase font-bold text-[10px]">${isFullPaid ? 'Payment Status (Settled)' : 'Price & Downpayment Emphasis'}</p>
              <p style="color: var(--accent-gold);" class="font-serif text-xl font-bold">Total: ₱${grandTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</p>
              <p class="text-[11px] font-semibold mt-0.5">
                ${isFullPaid
                  ? '<strong class="text-emerald-500">100% Fully Paid</strong> • Balance: <strong class="text-emerald-500">₱0.00</strong>'
                  : `Downpayment: <strong>₱${dpPaid.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong> • Balance: <strong class="text-rose-500">₱${balDue.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>`}
              </p>
            </div>
            <div class="flex flex-wrap items-center justify-start lg:justify-end gap-2">
              ${st !== 'cancelled' ? `
                <button type="button" onclick="openDigitalReceiptModal(${payloadJson})"
                        class="bg-[#1E0733] border border-[#E2BE72] text-[#E2BE72] hover:bg-[#E2BE72] hover:text-[#1E0733] font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] shadow transition">
                  🧾 Digital Receipt
                </button>` : ''}
              ${((dmgFine > 0 && !fineSettled) || (st === 'checked_in' && balDue > 0)) ? `
                <button type="button" onclick="openGuestQrFineModal(${bItem.booking_id}, '${bItem.booking_ref}', ${balDue}, ${dmgFine}, '${(bItem.damage_proof_path || '').replace(/'/g, "\\'")}', '${(bItem.inspection_notes || '').replace(/'/g, "\\'")}')"
                        class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] shadow">
                  Pay Fine / Balance via QR
                </button>` : ''}
              ${bItem.can_cancel ? `
                <button type="button" onclick="cancelMyBooking(${bItem.booking_id}, '${bItem.booking_ref}')"
                        class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider text-[10px] transition">
                  Cancel
                </button>` : ''}
            </div>
          </div>
          ${dmgFine > 0 ? `
            <div class="mx-5 mb-5 p-4 rounded-2xl bg-rose-500/15 border border-rose-500/40 text-xs space-y-2">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-bold uppercase tracking-wider text-rose-500">
                  ⚠ Fine for Destruction / Policy Violation: ₱${dmgFine.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                  ${bItem.policy_violated ? ' (' + bItem.policy_violated + ')' : ''}
                </span>
                <div class="flex items-center gap-3">
                  ${bItem.damage_proof_path ? `<a href="/bella_vista/${bItem.damage_proof_path}" target="_blank" class="underline font-bold text-rose-400 hover:opacity-80">📷 View Violation Proof →</a>` : ''}
                  ${bItem.fine_payment_proof_path ? `<a href="/bella_vista/${bItem.fine_payment_proof_path}" target="_blank" class="underline font-bold text-emerald-400 hover:opacity-80">🧾 View Payment Receipt →</a>` : ''}
                  ${!fineSettled
                    ? `<button type="button" onclick="openGuestQrFineModal(${bItem.booking_id}, '${bItem.booking_ref}', ${balDue}, ${dmgFine}, '${(bItem.damage_proof_path || '').replace(/'/g, "\\'")}', '${(bItem.inspection_notes || '').replace(/'/g, "\\'")}')" class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3.5 py-1 rounded-full text-[10px] uppercase tracking-wider">Pay via QR Now →</button>`
                    : `<span class="px-2.5 py-0.5 rounded-full bg-emerald-600 text-white font-bold text-[10px] uppercase">✓ Fine Settled</span>`}
                </div>
              </div>
              ${bItem.inspection_notes ? `<p style="color: var(--text-secondary);">Inspection Report: ${bItem.inspection_notes}</p>` : ''}
            </div>
          ` : ''}
        </div>
      `;
    }).join('');
  }

  // 1. Update Permanent Check-Out History + Active Approved-Fine Billing Cards
  const coContainer = document.getElementById('liveCheckOutCards');
  if (coContainer && data.bookings) {
    const checkedOutList = data.bookings.filter(b => {
      const st = String(b.status || '').toLowerCase().trim();
      const totalFine = Number(b.damage_fee || 0) + Number(b.smoking_fine || 0);
      return st === 'checked_out' ||
        (st === 'checked_in' && Number(b.fine_approved || 0) === 1 && totalFine > 0);
    });

    const coTabBadge = document.getElementById('checkOutTabBadge');
    if (coTabBadge) coTabBadge.textContent = String(checkedOutList.length);

    if (checkedOutList.length === 0) {
      coContainer.innerHTML = `
        <div class="luxury-card rounded-3xl p-6 text-sm text-center shadow-md" style="color: var(--text-muted);">
          No completed check-out history yet.
        </div>`;
    } else {
      coContainer.innerHTML = checkedOutList.map(co => {
        const isCoDone = String(co.status || '').toLowerCase().trim() === 'checked_out';
        const fineApproved = Number(co.fine_approved || 0) === 1;
        const combinedFine = Number(co.damage_fee || 0) + Number(co.smoking_fine || 0);
        const finePaidAmt = Math.max(0, Number(co.fine_paid_amount ?? ((Number(co.fine_settled || 0) === 1) ? combinedFine : 0)));
        const unpaidFine = fineApproved ? Math.max(0, combinedFine - finePaidAmt) : 0;
        const dmgFine = fineApproved ? combinedFine : 0;
        const settled = unpaidFine <= 0.009 && (combinedFine > 0 || Number(co.fine_settled || 0) === 1);
        const totalWithFines = Number(co.grand_total || 0) + dmgFine;
        const safeProof = (co.damage_proof_path || '').replace(/\r?\n/g, ' ').replace(/'/g, "\\'");
        const safeNotes = (co.inspection_notes || '').replace(/\r?\n/g, ' ').replace(/'/g, "\\'");
        const proofHtml = co.damage_proof_path
          ? `<a href="/bella_vista/${co.damage_proof_path}" target="_blank" class="underline font-bold text-rose-400 hover:opacity-80">📷 View Attached Photo Proof →</a>`
          : '';
        const receiptHtml = co.fine_payment_proof_path
          ? `<a href="/bella_vista/${co.fine_payment_proof_path}" target="_blank" class="underline font-bold text-emerald-400 hover:opacity-80">🧾 View Payment Receipt →</a>`
          : '';
        const payBtnHtml = !settled
          ? `<button type="button" onclick="openGuestQrFineModal(${co.booking_id}, '${co.booking_ref}', ${unpaidFine}, ${unpaidFine}, '${safeProof}', '${safeNotes}')"
                     class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-4 py-1.5 rounded-full text-[11px] uppercase tracking-wider shadow">
               Pay Remaining Fine (₱${unpaidFine.toLocaleString('en-PH', { minimumFractionDigits: 2 })}) via QR →
             </button>`
          : `<span class="px-3 py-1 rounded-full bg-emerald-600 text-white font-bold text-[10px] uppercase">✓ Paid via QR</span>`;

        const policyBlock = dmgFine > 0 ? `
          <div class="mx-6 mb-5 p-4 rounded-2xl bg-rose-500/15 border border-rose-500/40 text-xs space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span class="font-bold uppercase tracking-wider text-rose-500">
                ⚠ Fine for Destruction / Policy Violation: ₱${dmgFine.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                ${co.policy_violated ? ' (' + co.policy_violated + ')' : ''}
                ${finePaidAmt > 0 ? ' • Paid: ₱' + finePaidAmt.toLocaleString('en-PH', { minimumFractionDigits: 2 }) : ''}
                ${!settled && unpaidFine > 0 ? ' • Remaining Due: ₱' + unpaidFine.toLocaleString('en-PH', { minimumFractionDigits: 2 }) : ''}
              </span>
              <div class="flex items-center gap-3">${proofHtml}${receiptHtml}${payBtnHtml}</div>
            </div>
            ${co.inspection_notes ? `<p style="color: var(--text-secondary);">Inspection Report: ${co.inspection_notes}</p>` : ''}
          </div>
        ` : '';

        return `
          <div class="luxury-card rounded-3xl shadow-lg overflow-hidden">
            <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-7 py-3.5 flex flex-wrap justify-between items-center gap-2 text-sm">
              <span class="font-bold">${isCoDone ? 'Completed Stay' : 'Active Stay Billing'}: ${co.booking_ref} • 👥 ${co.num_guests || 1} Guest(s)</span>
              <span class="px-3 py-0.5 rounded-full text-[11px] font-bold uppercase ${isCoDone ? 'bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733]' : 'bg-amber-400 text-[#1E0733]'}">
                ${isCoDone ? 'CHECKED OUT' : 'FINE APPROVED • FOR CHECK-OUT'}
              </span>
            </div>
            <div class="p-6 grid sm:grid-cols-2 lg:grid-cols-4 gap-4 text-sm">
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Guest Name & Pax</p>
                <p class="font-semibold mt-0.5">${co.guest_name}</p>
                <p class="text-xs font-bold mt-0.5" style="color: var(--accent-primary);">👥 ${co.num_guests || 1} Pax</p>
              </div>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Assigned Room</p>
                <p class="font-semibold mt-0.5">${co.room_code}</p>
              </div>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Stay Dates</p>
                <p class="font-semibold mt-0.5">${co.check_in} → ${co.check_out}</p>
              </div>
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-3.5">
                <p style="color: var(--text-muted);" class="text-[10px] uppercase font-bold">Final Total Amount</p>
                <p style="color: var(--accent-gold);" class="font-serif text-xl font-bold">₱${totalWithFines.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</p>
                ${dmgFine > 0 ? `<span class="block text-[10px] font-bold text-rose-500 mt-0.5">(Includes ₱${dmgFine.toLocaleString('en-PH', { minimumFractionDigits: 2 })} Destruction / Policy Fine)</span>` : ''}
              </div>
            </div>
            ${policyBlock}
            ${(() => {
            const rt = String(co.room_type || '').toLowerCase();
            const revCat = rt.includes('family') ? 'family' : (rt.includes('vip') ? 'vip' : (rt.includes('event') ? 'event' : 'standard'));
            const coRef = new Date((co.checked_out_at || (co.check_out + 'T23:59:59')).replace(' ', 'T'));
            const daysSince = (Date.now() - coRef.getTime()) / 86400000;
            const canRev = isCoDone && !isNaN(daysSince) && daysSince >= -1 && daysSince <= 7;
            return `
              <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="px-7 py-3.5 border-t flex flex-wrap items-center justify-between gap-3 text-xs">
                <span style="color: var(--text-muted);">
                  Reservation status: ${isCoDone ? 'checked out' : 'for check-out'}
                  ${isCoDone && !canRev ? ' • <span class="italic">7-day review window closed</span>' : ''}
                </span>
                <div class="flex items-center gap-5">
                  ${canRev ? `<a href="/bella_vista/public/guest_home.php?review_room=${revCat}&room_code=${encodeURIComponent(co.room_code)}&booking_ref=${encodeURIComponent(co.booking_ref)}#reviews" style="color: var(--accent-gold);" class="font-bold underline hover:opacity-80">★ Rate &amp; Review Room (Within 7 Days)</a>` : ''}
                  <a href="/bella_vista/public/guest_home.php?room_id=${co.room_id}#booking" style="color: var(--accent-primary);" class="font-bold underline hover:opacity-80">
                    Book ${co.room_code} Again →
                  </a>
                </div>
              </div>
            `;
          })()}
          </div>
        `;
      }).join('');
    }
  }

  // 2. Update Live Notifications + Bell Counter + Instant Violation Fine Popup Alert
  const notifBox = document.getElementById('liveNotificationsList');
  const badgeEl  = document.getElementById('bvNotifBadge');
  if (Array.isArray(data.notifications)) {
    bvDashNotifSig = data.notifications.map(n => n.id).join('|');
    const seenSig  = localStorage.getItem('bv_seen_notif_sig') || '';
    if (badgeEl) {
      if (data.notifications.length > 0 && bvDashNotifSig !== seenSig) {
        badgeEl.textContent = String(data.notifications.length);
        badgeEl.classList.remove('hidden');
      } else {
        badgeEl.classList.add('hidden');
      }
    }

    // Auto-alert the guest immediately if Manager approved an unpaid violation/damage fine
    const unpaidFineNotif = data.notifications.find(n => n.type === 'fine_notice' && Number(n.total_fines ?? 1) > 0 && Number(n.fine_settled || 0) === 0);
    if (unpaidFineNotif) {
      const popupKey = 'bv_fine_popup_shown_' + unpaidFineNotif.id;
      if (!sessionStorage.getItem(popupKey)) {
        sessionStorage.setItem(popupKey, '1');
        showBvDashAlert(
          unpaidFineNotif.title,
          unpaidFineNotif.body,
          true,
          () => openGuestPanel('checkOutHistorySection')
        );
      }
    }

    if (notifBox) {
      if (data.notifications.length === 0) {
        notifBox.innerHTML = `<p style="color: var(--text-muted);" class="p-6 text-sm text-center">No notifications yet.</p>`;
      } else {
        notifBox.innerHTML = data.notifications.map(n => {
          const canLeave = (n.type === 'waitlist_active' || n.type === 'waitlist_available') && n.waitlist_id;
          const isFine   = n.type === 'fine_notice';
          return `
          <div class="p-5 flex items-start gap-4 transition ${isFine ? 'bg-rose-500/10 border-l-4 border-rose-500' : 'hover:bg-[#CA9BF7]/10'}">
            <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 mt-0.5 ${isFine ? 'bg-rose-500/20 text-rose-400' : 'bg-[#66315D]/15 text-[#CA9BF7]'}">
              ${isFine ? '⚠️' : '🔔'}
            </div>
            <div class="flex-1 min-w-0">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-bold text-sm ${isFine ? 'text-rose-500' : ''}">${n.title}</p>
                <span style="color: var(--text-muted);" class="text-[11px] whitespace-nowrap">${n.time}</span>
              </div>
              <p style="color: var(--text-secondary);" class="text-xs mt-1 leading-relaxed">${n.body}</p>
              ${isFine ? `<button type="button" onclick="openGuestPanel('checkOutHistorySection')" class="mt-2 inline-block bg-rose-600 hover:bg-rose-700 text-white px-3.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider">View Violation &amp; Pay via QR →</button>` : ''}
              ${canLeave ? `<button type="button" onclick="leaveGuestWaitlist(${Number(n.waitlist_id)})" class="mt-2 text-[11px] font-bold uppercase tracking-wider text-rose-500 hover:underline">Leave Waitlist</button>` : ''}
            </div>
          </div>`;
        }).join('');
      }
    }
  }

  const tbody = document.getElementById('liveServiceHistory');
  if (!tbody || !data.messages) return;

  const activeEl = document.activeElement;
  if (activeEl && activeEl.id && activeEl.id.startsWith('guestReqReply-')) {
    return;
  }

  if (data.messages.length === 0) {
    tbody.innerHTML = `<tr><td colspan="4" style="color: var(--text-muted);" class="p-6 text-center">No requests or orders yet.</td></tr>`;
    return;
  }

  for (const req of data.messages) {
    const stStaff = req.staff_status || '';
    if (stStaff === 'on_the_way' || stStaff === 'not_available' || stStaff === 'delivered') {
      const popKey = `bv_guest_req_${req.message_id}_${stStaff}`;
      if (!sessionStorage.getItem(popKey)) {
        sessionStorage.setItem(popKey, '1');
        const isNotAvail = stStaff === 'not_available';
        const popTitle = stStaff === 'delivered'
          ? 'Order / Request Delivered'
          : (stStaff === 'on_the_way' ? 'Your Order Is on the Way' : 'Item / Request Not Available');
        const defaultMsg = stStaff === 'delivered'
          ? 'Your requested order or service has been delivered to your room.'
          : (stStaff === 'on_the_way'
              ? 'Your request is currently on its way to your room.'
              : 'This item is currently unavailable. Choose a replacement from the Filipino Food Menu and send a new order.');
        showBvDashAlert(
          popTitle,
          req.staff_note || defaultMsg,
          isNotAvail,
          () => openGuestPanel('notificationsSection')
        );
        break;
      }
    }
  }

  tbody.innerHTML = [...data.messages].reverse().map(req => {
    const stStaff = req.staff_status || '';
    let badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-amber-500/20 text-amber-500">Pending</span>`;

    if (stStaff === 'delivered') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-emerald-600/25 text-emerald-400 border border-emerald-500/40">Delivered</span>`;
    } else if (stStaff === 'on_the_way') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-sky-500/20 text-sky-400 border border-sky-500/40">On the Way</span>`;
    } else if (stStaff === 'not_available') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-rose-500/20 text-rose-400 border border-rose-500/40">Not Available</span>`;
    } else if (stStaff === 'replied') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-purple-500/20 text-purple-300 border border-purple-400/40">Replied to Staff</span>`;
    } else if (req.status === 'forwarded') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-emerald-500/20 text-emerald-500">Dispatched to Staff</span>`;
    } else if (req.status === 'read') {
      badge = `<span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase bg-sky-500/20 text-sky-400">Seen by Manager</span>`;
    }

    const staffNoteHtml = req.staff_note
      ? `<p class="text-xs font-semibold mt-1.5 ${stStaff === 'not_available' ? 'text-rose-400' : 'text-emerald-400'}">Staff Note: ${escapeGuestServiceHtml(req.staff_note)}</p>`
      : '';

    const isFoodOrder = /filipino food order/i.test(req.subject || '');
    const canReply = (stStaff === 'not_available' && !isFoodOrder);
    const replyBoxHtml = stStaff === 'not_available' && isFoodOrder
      ? `<button type="button" onclick="openGuestPanel('conciergeServiceSection')"
                 class="mt-2 text-[11px] font-bold uppercase tracking-wider text-[#CA9BF7] underline">
           Choose replacement from Filipino Food Menu
         </button>`
      : canReply ? `
      <div class="mt-2.5 flex flex-col sm:flex-row gap-2">
        <input type="text" id="guestReqReply-${req.message_id}"
               placeholder="Reply with a replacement order..."
               style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
               class="flex-1 border rounded-xl px-3 py-1.5 text-xs focus:outline-none focus:border-[#CA9BF7]">
        <button type="button" onclick="sendGuestServiceReply(${req.message_id}, this)"
                class="bg-[#66315D] hover:bg-[#4D1C35] text-white px-3.5 py-1.5 rounded-xl text-[11px] font-bold uppercase tracking-wider transition">
          Reply
        </button>
      </div>
    ` : '';

    return `
      <tr>
        <td style="color: var(--text-muted);" class="p-4 text-xs align-top">${escapeGuestServiceHtml(req.created_at)}</td>
        <td style="color: var(--accent-primary);" class="p-4 font-bold align-top">${escapeGuestServiceHtml(req.subject)}</td>
        <td style="color: var(--text-secondary);" class="p-4 align-top">
          <p class="whitespace-pre-line">${escapeGuestServiceHtml(req.message)}</p>
          ${staffNoteHtml}
          ${replyBoxHtml}
        </td>
        <td class="p-4 align-top">${badge}</td>
      </tr>`;
  }).join('');
}

function markDashboardNotifsSeen() {
  if (bvDashNotifSig) localStorage.setItem('bv_seen_notif_sig', bvDashNotifSig);
  const badge = document.getElementById('bvNotifBadge');
  if (badge) badge.classList.add('hidden');
}

function leaveGuestWaitlist(waitlistId) {
  showBvDashConfirm(
    'Leave Waitlist?',
    'You will no longer be notified if this room opens up.',
    'Yes, Leave Waitlist',
    async () => {
      const body = new URLSearchParams({ action: 'cancel_waitlist', waitlist_id: String(waitlistId) });
      const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
      const data = await res.json();
      if (data.error) {
        showBvDashAlert('Action Failed', data.error, true);
        return;
      }
      showBvDashAlert('Removed from Waitlist', data.message || 'You have been removed from the waitlist.', false);
      syncServiceDeskHistory();
    }
  );
}

async function sendGuestServiceReply(messageId, btn) {
  const input = document.getElementById(`guestReqReply-${messageId}`);
  const replyText = (input?.value || '').trim();
  if (!replyText) {
    showBvDashAlert('Empty Reply', 'Please enter your reply before sending.', true);
    return;
  }

  if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
  const res = await fetch('/bella_vista/public/realtime_api.php', {
    method: 'POST',
    body: new URLSearchParams({
      action: 'guest_reply_request',
      message_id: String(messageId),
      reply_text: replyText
    })
  });
  const data = await res.json();
  if (data.error) {
    showBvDashAlert('Reply Failed', data.error, true);
    if (btn) { btn.disabled = false; btn.textContent = 'Reply'; }
  } else {
    showBvDashAlert('Reply Sent', data.message, false);
    await syncServiceDeskHistory();
  }
}

syncServiceDeskHistory();
setInterval(syncServiceDeskHistory, 3000);
</script>

<?php include __DIR__ . '/chat_widget.php'; ?>
</body>
</html>