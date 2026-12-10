<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (empty($_SESSION['guest_email'])) {
    header("Location: /bella_vista/public/index.php");
    exit;
}

$dbFile = file_exists(__DIR__ . '/../config/db.php')
    ? __DIR__ . '/../config/db.php'
    : __DIR__ . '/config/db.php';
require $dbFile;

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
$guest_name  = trim($_SESSION['guest_name'] ?? '');
$guest_phone = trim($_SESSION['guest_phone'] ?? '');

// Kunin ang pinakabagong Full Name & Phone mula sa guests table (fallback sa last booking)
try {
    $gStmt = $pdo->prepare("SELECT full_name, phone FROM guests WHERE email = ? LIMIT 1");
    $gStmt->execute([$guest_email]);
    if ($gRow = $gStmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty(trim($gRow['full_name'] ?? ''))) {
            $guest_name = trim($gRow['full_name']);
            $_SESSION['guest_name'] = $guest_name;
        }
        if (!empty(trim($gRow['phone'] ?? ''))) {
            $guest_phone = trim($gRow['phone']);
            $_SESSION['guest_phone'] = $guest_phone;
        }
    }
    if ($guest_name === '' || strcasecmp($guest_name, 'Guest') === 0) {
        $bNameStmt = $pdo->prepare("SELECT guest_name, guest_phone FROM bookings WHERE guest_email = ? AND guest_name <> '' ORDER BY booking_id DESC LIMIT 1");
        $bNameStmt->execute([$guest_email]);
        if ($bRow = $bNameStmt->fetch(PDO::FETCH_ASSOC)) {
            $guest_name = trim($bRow['guest_name']);
            $_SESSION['guest_name'] = $guest_name;
            if ($guest_phone === '' && !empty($bRow['guest_phone'])) {
                $guest_phone = trim($bRow['guest_phone']);
            }
        }
    }
} catch (Throwable $e) {}

if ($guest_name === '') {
    $guest_name = 'Guest';
}

$payment = [];
try {
    $stmt = $pdo->query("SELECT * FROM payment_settings LIMIT 1");
    if ($stmt) {
        $payment = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }
} catch (Throwable $e) {
    $payment = [];
}

$qr_path = (!empty($payment['qr_image_path']) && file_exists(__DIR__ . '/../' . $payment['qr_image_path']))
    ? '../' . $payment['qr_image_path']
    : 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' . urlencode('BELLA-VISTA-HOTEL|' . ($payment['account_number'] ?? '0917-888-2021'));

date_default_timezone_set('Asia/Manila');
$is_after_checkin = ((int)date('G') >= 14); // 14 = 2:00 PM
$min_checkin      = $is_after_checkin ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
$min_checkout     = date('Y-m-d', strtotime($min_checkin . ' +1 day'));

$prefill_checkin  = (!empty($_GET['check_in']) && $_GET['check_in'] >= $min_checkin) ? $_GET['check_in'] : $min_checkin;
$prefill_checkout = (!empty($_GET['check_out']) && $_GET['check_out'] > $prefill_checkin) ? $_GET['check_out'] : date('Y-m-d', strtotime($prefill_checkin . ' +1 day'));
$prefill_room_id  = (int)($_GET['room_id'] ?? 0);
$auto_review_cat  = $_GET['review_room'] ?? '';
$booked_ref = $_GET['booked'] ?? null;
$error_msg  = $_GET['error'] ?? null;

// Kunin ang EXACT room_code (hal. FR2 lang) na na-check out ng guest within the last 7 days
$eligibleReviewRooms = [];
$eligibleReviewDetails = [];
try {
    $revEligStmt = $pdo->prepare("
        SELECT b.booking_ref, b.check_out, b.checked_out_at, r.room_code, r.room_type
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE LOWER(b.guest_email) = LOWER(?)
          AND LOWER(TRIM(b.status)) = 'checked_out'
          AND TIMESTAMPDIFF(HOUR, COALESCE(b.checked_out_at, CONCAT(b.check_out, ' 23:59:59')), NOW()) <= (7 * 24)
        ORDER BY COALESCE(b.checked_out_at, CONCAT(b.check_out, ' 23:59:59')) DESC
    ");
    $revEligStmt->execute([$guest_email]);
    foreach ($revEligStmt->fetchAll(PDO::FETCH_ASSOC) as $er) {
        $rc = trim((string)($er['room_code'] ?? ''));
        if ($rc !== '' && !in_array($rc, $eligibleReviewRooms, true)) {
            $eligibleReviewRooms[] = $rc;
            $eligibleReviewDetails[$rc] = $er;
        }
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Welcome, <?= htmlspecialchars($guest_name) ?> | Bella Vista Hotel & Events Place</title>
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
      font-size: 15.5px;
      line-height: 1.65;
      letter-spacing: 0.01em;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.4s ease, color 0.4s ease;
    }
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    ::-webkit-scrollbar { width: 8px; }
    ::-webkit-scrollbar-track { background: #1E0733; }
    ::-webkit-scrollbar-thumb { background: linear-gradient(180deg, #CA9BF7, #C5A059); border-radius: 99px; }

    @keyframes kenBurnsSlow {
      0% { transform: scale(1) translate3d(0, 0, 0); }
      50% { transform: scale(1.09) translate3d(-1.5%, -1%, 0); }
      100% { transform: scale(1) translate3d(0, 0, 0); }
    }
    .hero-slide {
      position: absolute;
      inset: 0;
      opacity: 0;
      transition: opacity 1.6s ease-in-out;
      pointer-events: none;
    }
    .hero-slide.active { opacity: 1; }
    .hero-slide img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      animation: kenBurnsSlow 22s ease-in-out infinite;
    }

    .luxury-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: transform 0.4s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.4s ease, border-color 0.4s ease, background-color 0.4s ease;
    }
    .luxury-card:hover {
      transform: translateY(-6px);
      border-color: rgba(202, 155, 247, 0.55);
      box-shadow: 0 24px 48px -16px rgba(30, 7, 51, 0.25);
    }

    .vip-gold-card {
    position: relative;
    border: 2px solid #C5A059;
    background: linear-gradient(160deg, var(--bg-card) 72%, rgba(197, 160, 89, 0.14) 100%);
    box-shadow: 0 24px 55px -14px rgba(197, 160, 89, 0.42), 0 0 0 1px rgba(226, 190, 114, 0.35);
  }
  .vip-gold-card:hover {
    border-color: #E2BE72;
    box-shadow: 0 30px 65px -12px rgba(197, 160, 89, 0.58), 0 0 24px rgba(226, 190, 114, 0.28);
  }

    .gold-hairline {
      height: 1px;
      background: linear-gradient(90deg, transparent, rgba(197, 160, 89, 0.75), transparent);
    }

    /* === 3D PERSPECTIVE & TILT LOOKBOOK === */
    .lookbook-3d-stage {
      perspective: 1200px;
    }
    .lookbook-3d-card {
      position: relative;
      transform-style: preserve-3d;
      transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.35s ease;
      will-change: transform;
      border-radius: 1.25rem;
      overflow: hidden;
      box-shadow: 0 18px 36px -14px rgba(30, 7, 51, 0.35);
    }
    .lookbook-3d-card:hover {
      box-shadow: 0 28px 55px -12px rgba(102, 49, 93, 0.55), 0 0 0 1px rgba(202, 155, 247, 0.45);
    }
    .lookbook-3d-card img {
      transition: transform 0.5s ease;
      transform: translateZ(18px) scale(1.04);
    }
    .lookbook-3d-card .lookbook-sheen {
      position: absolute;
      inset: 0;
      pointer-events: none;
      background: radial-gradient(circle at var(--mx, 50%) var(--my, 50%), rgba(255,255,255,0.28), transparent 60%);
      opacity: 0;
      transition: opacity 0.3s ease;
    }
    .lookbook-3d-card:hover .lookbook-sheen {
      opacity: 1;
    }
    .lookbook-3d-label {
      transform: translateZ(36px);
    }
  </style>
</head>
<body class="antialiased">

<!-- Member Glass Navigation (Clean — No Service Desk / Concierge) -->
<nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-white/10">
  <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 h-24 flex items-center justify-between">
    <a href="guest_home.php" class="flex items-center gap-4 group">
      <div class="w-16 h-16 rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#C5A059]/25 transition shrink-0">
        <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
      </div>
      <div>
        <span class="font-serif text-2xl sm:text-3xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
        <span class="text-[11px] uppercase tracking-[0.28em] text-[#C5A059] mt-1 block">Member Sanctuary</span>
      </div>
    </a>

    <div class="hidden lg:flex items-center gap-7 text-[11px] uppercase tracking-[0.18em] font-semibold text-white/90">
      <a href="#about" class="hover:text-[#CA9BF7] transition">Our Story</a>
      <a href="#accommodations" class="hover:text-[#CA9BF7] transition">Suites & Rooms</a>
      <a href="#venues" class="hover:text-[#CA9BF7] transition">Grand Hall & Pool</a>
      <a href="#gallery" class="hover:text-[#CA9BF7] transition">Lookbook</a>
      <a href="#booking" class="hover:text-[#CA9BF7] transition">Reserve Now</a>
    </div>

    <div class="flex items-center gap-2.5 text-sm font-medium">
      <!-- Theme Toggle -->
      <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
              title="Switch Light / Dark Mode"
              class="px-4 py-2 rounded-full border border-white/25 bg-white/10 hover:bg-white/20 text-xs uppercase tracking-wider font-semibold flex items-center gap-2 transition">
        <svg id="themeIcon" class="w-4 h-4 text-[#E2BE72]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/>
        </svg>
        <span id="themeLabel" class="hidden sm:inline">Dark</span>
      </button>

      <!-- Live Notification Bell + Dropdown -->
      <div class="relative" id="bvNotifWrapper">
        <button type="button" id="bvNotifBtn" onclick="toggleBvNotifDropdown()"
                class="relative w-9 h-9 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 flex items-center justify-center transition"
                title="Notifications & Waitlist Alerts">
          <svg class="w-4 h-4 text-[#E2BE72]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
          </svg>
          <span id="bvNotifBadge"
                class="hidden absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center shadow">
            0
          </span>
        </button>

        <!-- Dropdown Panel -->
        <div id="bvNotifDropdown"
             style="background-color: var(--bg-card); color: var(--text-primary); border-color: var(--border-subtle);"
             class="hidden absolute right-0 mt-3 w-80 sm:w-96 rounded-2xl border shadow-2xl overflow-hidden z-50">
          <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-4 py-3 flex items-center justify-between">
            <span class="text-xs font-bold uppercase tracking-wider text-[#E2BE72]">Notifications & Alerts</span>
            <a href="guest_dashboard.php#notificationsSection" class="text-[11px] text-[#CA9BF7] hover:underline font-semibold">View All →</a>
          </div>
          <div id="bvNotifDropdownList" class="max-h-80 overflow-y-auto divide-y divide-[var(--border-subtle)] text-xs">
            <p style="color: var(--text-muted);" class="p-4 text-center">Loading alerts...</p>
          </div>
        </div>
      </div>

      <!-- Dashboard Pill Button -->
      <a href="guest_dashboard.php" class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] px-4 py-2 rounded-full hover:opacity-95 transition text-[11px] font-bold uppercase tracking-wider shadow-md">
        Dashboard
      </a>

      <!-- Logout Pill Button (Matching Book a Stay / Dashboard container) -->
      <a href="guest_logout.php"
         class="px-4 py-2 rounded-full border border-rose-400/50 bg-rose-500/15 hover:bg-rose-500/30 text-rose-200 hover:text-white text-[11px] font-bold uppercase tracking-wider transition shadow-sm">
        Logout
      </a>
    </div>
  </div>
</nav>

<?php if ($booked_ref || $error_msg): ?>
  <div id="bvCenterNotifModal" class="fixed inset-0 z-[110] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
    <div class="relative w-full max-w-md rounded-3xl overflow-hidden shadow-2xl border <?= $booked_ref ? 'border-[#CA9BF7]/50 bg-[#1E0733] text-white' : 'border-rose-400/50 bg-rose-950 text-white' ?> p-7 text-center space-y-4">
      <button type="button" onclick="document.getElementById('bvCenterNotifModal').remove()"
              class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs transition">
        ✕
      </button>

      <?php if ($booked_ref): ?>
        <div class="w-16 h-16 mx-auto rounded-full bg-emerald-500/20 border-2 border-emerald-400 flex items-center justify-center text-3xl text-emerald-300 shadow-lg">
          ✓
        </div>
        <span class="inline-block px-3.5 py-1 rounded-full bg-emerald-500/20 border border-emerald-400/40 text-[10px] uppercase tracking-[0.28em] text-emerald-300 font-bold">
          Booking Done • Reservation Confirmed in Queue
        </span>
        <h3 class="font-serif text-3xl font-bold leading-snug">
          Your Booking is Done!
          <span class="underline text-[#CA9BF7] text-2xl block mt-1"><?= htmlspecialchars($booked_ref) ?></span>
        </h3>
        <p class="text-xs text-white/85 leading-relaxed">
          Your reservation and downpayment proof have been submitted. Management is now verifying your payment reference.
        </p>
        <div class="pt-2 flex flex-col sm:flex-row gap-2.5 justify-center">
          <a href="guest_dashboard.php"
             class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-5 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
            Track Live Status in Dashboard →
          </a>
          <button type="button" onclick="document.getElementById('bvCenterNotifModal').remove()"
                  class="border border-white/25 hover:bg-white/10 px-5 py-2.5 rounded-full text-xs font-semibold transition">
            Close
          </button>
        </div>
      <?php else: ?>
        <div class="w-14 h-14 mx-auto rounded-full bg-rose-500/20 border border-rose-400 flex items-center justify-center text-2xl text-rose-300">
          !
        </div>
        <span class="block text-[10px] uppercase tracking-[0.28em] text-rose-300 font-bold">Reservation Notice</span>
        <p class="text-sm font-semibold leading-relaxed"><?= htmlspecialchars($error_msg) ?></p>
        <button type="button" onclick="document.getElementById('bvCenterNotifModal').remove()"
                class="bg-white text-rose-950 font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider hover:bg-rose-100 transition">
          Got It
        </button>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<!-- CINEMATIC MEMBER HERO -->
<header class="relative min-h-[86vh] flex flex-col justify-between overflow-hidden bg-[#1E0733] text-white">
  <div id="heroSlideshow" class="absolute inset-0">
    <div class="hero-slide active"><img src="assets/images/EVENT HALL POOL.png" alt="Rooftop Infinity Pool"></div>
    <div class="hero-slide"><img src="assets/images/EVENT HALL MAIN PIC.png" alt="Grand Event Hall"></div>
    <div class="hero-slide"><img src="assets/images/VIP ROOM 1.png" alt="VIP Suite"></div>
    <div class="hero-slide"><img src="assets/images/TERRACE FOR ALL.png" alt="Sunset Terrace"></div>
    <div class="absolute inset-0 bg-gradient-to-b from-[#1E0733]/75 via-[#1E0733]/35 to-[#1E0733]/95"></div>
  </div>

  <div class="relative z-10 max-w-[1440px] mx-auto w-full px-6 pt-8 flex flex-wrap items-center justify-between gap-4 text-[11px] tracking-[0.24em] uppercase text-white/80">
    <span class="flex items-center gap-2.5">
      <span class="w-2 h-2 rounded-full bg-[#E2BE72] animate-pulse"></span>
      Welcome Back, <?= htmlspecialchars($guest_name) ?>
    </span>
    <span id="heroCaption" class="text-[#E2BE72] font-semibold">01 / Rooftop Infinity Pool & Sky Lounge</span>
  </div>

  <div class="relative z-10 max-w-5xl mx-auto px-6 text-center my-auto py-10">
    <p class="uppercase tracking-[0.38em] text-xs text-[#CA9BF7] font-semibold mb-3">
      Bella Vista Member Sanctuary
    </p>
    <h1 class="text-5xl md:text-7xl font-bold leading-[1.06] text-white">
      Your Private Escape <span class="italic font-medium text-[#E2BE72]">Above</span> the Foothills
    </h1>
    <p class="mt-5 text-base md:text-lg text-white/85 max-w-2xl mx-auto font-light">
      Reserve lavender-and-gold boutique suites, explore full room specifications, or host private celebrations in our chandelier-lit Grand Event Hall.
    </p>
    <div class="mt-8 flex flex-wrap justify-center gap-4">
      <a href="#booking" class="bg-[#CA9BF7] text-[#1E0733] font-bold px-8 py-4 rounded-full shadow-xl hover:bg-white transition text-xs uppercase tracking-[0.2em]">
        Book a Stay
      </a>
      <a href="guest_dashboard.php" class="backdrop-blur-md bg-white/10 border border-white/30 text-white px-8 py-4 rounded-full hover:bg-white/20 transition text-xs uppercase tracking-[0.2em] font-semibold">
        My Reservations & Alerts
      </a>
    </div>
  </div>

  <div class="relative z-10 max-w-[1440px] mx-auto w-full px-4 sm:px-6 pb-8">
    <div class="flex justify-center gap-2.5 mb-5">
      <button type="button" onclick="goHeroSlide(0)" class="hero-dot w-8 h-1 rounded-full bg-[#CA9BF7] transition-all"></button>
      <button type="button" onclick="goHeroSlide(1)" class="hero-dot w-4 h-1 rounded-full bg-white/40 transition-all"></button>
      <button type="button" onclick="goHeroSlide(2)" class="hero-dot w-4 h-1 rounded-full bg-white/40 transition-all"></button>
      <button type="button" onclick="goHeroSlide(3)" class="hero-dot w-4 h-1 rounded-full bg-white/40 transition-all"></button>
    </div>

   <div class="backdrop-blur-2xl bg-[#1E0733]/80 border border-[#CA9BF7]/35 rounded-3xl p-4 sm:p-5 shadow-2xl grid grid-cols-1 sm:grid-cols-4 gap-3.5 items-end">
      <div>
        <label class="block text-[10px] uppercase tracking-[0.22em] text-[#CA9BF7] font-bold mb-1.5">Check-In</label>
        <input type="date" id="hero_check_in" min="<?= $min_checkin ?>" value="<?= htmlspecialchars($prefill_checkin) ?>" onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none">
      </div>
      <div>
        <label class="block text-[10px] uppercase tracking-[0.22em] text-[#CA9BF7] font-bold mb-1.5">Check-Out</label>
        <input type="date" id="hero_check_out" min="<?= $min_checkout ?>" value="<?= htmlspecialchars($prefill_checkout) ?>" onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none">
      </div>
      <div>
        <label class="block text-[10px] uppercase tracking-[0.22em] text-[#CA9BF7] font-bold mb-1.5">Guests</label>
        <input type="number" id="hero_guests" min="1" max="40" value="2" onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none">
      </div>
      <a href="#booking" onclick="syncBookingBar(); checkRooms();"
         class="w-full text-center bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold py-3 px-5 rounded-xl text-xs uppercase tracking-[0.18em] shadow-lg hover:opacity-95 transition">
        Check Availability
      </a>
    </div>
  </div>
</header>

<!-- LUXURY MEMBER PRIVILEGES RIBBON -->
<div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border-b py-6 px-6">
  <div class="max-w-[1440px] mx-auto grid grid-cols-2 md:grid-cols-4 gap-6 text-center">
    <div>
      <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Mountain Foothills</p>
      <p class="font-serif text-lg font-bold mt-0.5">Scenic Horizon Sanctuary</p>
    </div>
    <div>
      <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Complimentary Access</p>
      <p class="font-serif text-lg font-bold mt-0.5">Rooftop Infinity Pool</p>
    </div>
    <div>
      <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Bespoke Events</p>
      <p class="font-serif text-lg font-bold mt-0.5">Chandelier Grand Hall</p>
    </div>
    <div>
      <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.25em] font-bold">Verified Guest Reviews</p>
      <p class="font-serif text-lg font-bold mt-0.5">Rated Suite Experiences</p>
    </div>
  </div>
</div>

<!-- ABOUT US & COMPANY HISTORY (IDENTICAL ON index.php & guest_home.php) -->
<section id="about" class="relative py-24 px-4 sm:px-8 lg:px-10">
  <div style="background: linear-gradient(145deg, var(--bg-card) 0%, var(--bg-secondary) 100%); border-color: rgba(197, 160, 89, 0.55);"
       class="max-w-[1440px] mx-auto rounded-[2.25rem] border-2 p-8 sm:p-12 lg:p-16 shadow-2xl relative overflow-hidden">

    <!-- Top Gold Accent Bar -->
    <div class="absolute top-0 left-0 right-0 h-1.5 bg-gradient-to-r from-[#66315D] via-[#C5A059] to-[#66315D]"></div>

    <div class="grid lg:grid-cols-12 gap-12 lg:gap-14 items-center">
      <!-- LEFT COLUMN: HERITAGE STORY & TIMELINE -->
      <div class="lg:col-span-6 space-y-6">
        <div class="inline-flex items-center gap-3 px-4 py-2 rounded-full border border-[#C5A059]/60 bg-[#C5A059]/15">
          <span class="w-2 h-2 rounded-full bg-[#C5A059]"></span>
          <span style="color: var(--accent-gold);" class="text-xs font-bold uppercase tracking-[0.24em]">Our Story & Heritage • Est. 2021</span>
        </div>

        <h2 class="text-4xl sm:text-5xl lg:text-[3.25rem] font-bold leading-[1.1]">
          From Private Family Resthouse to Premier Boutique Sanctuary
        </h2>

        <p style="color: var(--text-primary);" class="text-base sm:text-[17px] leading-relaxed font-normal">
          <strong>Bella Vista Hotel & Events Place</strong> is a premier eco-chic boutique destination nestled at the scenic foothills of the mountains. Designed as an intimate, serene escape away from the pace of the city, every space pairs royal lavender palettes, brushed champagne brass, and sweeping horizon views.
        </p>

        <p style="color: var(--text-secondary);" class="text-base leading-relaxed">
          Established in <strong>2021</strong>, Bella Vista began as a beloved family-owned resthouse. Inspired by growing demand for bespoke celebrations, romantic getaways, and private retreats, it blossomed into a full-service boutique hotel and grand events venue—celebrated today for warm Filipino hospitality and elevated service.
        </p>

        <!-- Historical Timeline Cards -->
        <div class="grid sm:grid-cols-2 gap-5 pt-2">
          <div style="background-color: var(--bg-card); border-color: rgba(197, 160, 89, 0.55);"
               class="border-l-4 border border-[#C5A059] rounded-2xl p-5 shadow-md">
            <span style="color: var(--accent-gold);" class="text-xs font-bold uppercase tracking-[0.2em]">2021 • The Beginning</span>
            <p class="font-serif text-2xl font-bold mt-1">Private Family Resthouse</p>
            <p style="color: var(--text-secondary);" class="text-sm mt-1.5 leading-relaxed">
              Founded as a tranquil mountain-foothill retreat for close family and intimate gatherings.
            </p>
          </div>
          <div style="background-color: var(--bg-card); border-color: rgba(197, 160, 89, 0.55);"
               class="border-l-4 border border-[#C5A059] rounded-2xl p-5 shadow-md">
            <span style="color: var(--accent-gold);" class="text-xs font-bold uppercase tracking-[0.2em]">Today • Boutique Luxury</span>
            <p class="font-serif text-2xl font-bold mt-1">Hotel & Grand Events Place</p>
            <p style="color: var(--text-secondary);" class="text-sm mt-1.5 leading-relaxed">
              Expanded with VIP Jacuzzi suites, rooftop infinity pool, and a 40-guest ballroom.
            </p>
          </div>
        </div>

        <div class="gold-hairline my-4"></div>

        <!-- Operating Schedule Strip -->
        <div class="grid grid-cols-3 gap-4">
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4 text-center shadow-sm">
            <span style="color: var(--accent-gold);" class="block font-serif text-2xl md:text-3xl font-bold">Mon–Sun</span>
            <span style="color: var(--text-secondary);" class="text-xs uppercase tracking-wider font-semibold mt-1 block">Open Daily</span>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4 text-center shadow-sm">
            <span style="color: var(--accent-primary);" class="block font-serif text-2xl md:text-3xl font-bold">2:00 PM</span>
            <span style="color: var(--text-secondary);" class="text-xs uppercase tracking-wider font-semibold mt-1 block">Check-In</span>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4 text-center shadow-sm">
            <span style="color: var(--accent-primary);" class="block font-serif text-2xl md:text-3xl font-bold">12:00 NN</span>
            <span style="color: var(--text-secondary);" class="text-xs uppercase tracking-wider font-semibold mt-1 block">Check-Out</span>
          </div>
        </div>
      </div>

      <!-- RIGHT COLUMN: EXPANDED LUXURY SHOWCASE COLLAGE (WITH EVENT HALL POOL.png) -->
      <div class="lg:col-span-6 space-y-5">
        <!-- Featured Hero Attraction: Rooftop Infinity Pool -->
        <div class="relative rounded-3xl overflow-hidden shadow-2xl border-2 border-[#C5A059]/45 group">
          <img src="assets/images/EVENT HALL POOL.png" alt="Bella Vista Rooftop Infinity Pool"
               class="w-full h-72 sm:h-80 object-cover group-hover:scale-105 transition duration-700">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-[#1E0733]/15 to-transparent"></div>
          <div class="absolute top-4 left-4 bg-[#1E0733]/85 backdrop-blur-md border border-[#E2BE72]/50 text-[#E2BE72] text-[10px] font-bold uppercase tracking-[0.22em] px-3.5 py-1.5 rounded-full">
            Signature Attraction • Complimentary Access
          </div>
          <div class="absolute bottom-4 left-5 right-5 text-white flex items-end justify-between gap-3">
            <div>
              <p class="font-serif text-2xl font-bold leading-tight">Rooftop Infinity Pool & Sky Deck</p>
              <p class="text-xs text-white/80 mt-0.5">Panoramic mountain foothills & sunset skyline views</p>
            </div>
            <a href="#accommodations"
               class="shrink-0 bg-[#E2BE72] text-[#1E0733] font-bold text-[10px] uppercase tracking-wider px-4 py-2 rounded-full hover:bg-white transition">
              Explore Suites
            </a>
          </div>
        </div>

        <!-- Secondary 3-Photo Editorial Grid -->
        <div class="grid grid-cols-3 gap-4">
          <div class="relative rounded-2xl overflow-hidden shadow-lg border border-[#C5A059]/35 group h-44">
            <img src="assets/images/EVENT HALL MAIN PIC.png" alt="Grand Ballroom"
                 class="w-full h-full object-cover group-hover:scale-105 transition duration-700">
            <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-transparent to-transparent"></div>
            <span class="absolute bottom-2.5 left-3 right-3 text-white font-serif text-sm font-bold leading-tight">
              Chandelier Grand Hall
            </span>
          </div>

          <div class="relative rounded-2xl overflow-hidden shadow-lg border border-[#C5A059]/35 group h-44">
            <img src="assets/images/VIP ROOM 1.png" alt="Royal VIP Jacuzzi Suite"
                 class="w-full h-full object-cover group-hover:scale-105 transition duration-700">
            <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-transparent to-transparent"></div>
            <span class="absolute bottom-2.5 left-3 right-3 text-white font-serif text-sm font-bold leading-tight">
              VIP Jacuzzi Suites
            </span>
          </div>

          <div class="relative rounded-2xl overflow-hidden shadow-lg border border-[#C5A059]/35 group h-44">
            <img src="assets/images/TERRACE FOR ALL.png" alt="Twilight Pergola Terrace"
                 class="w-full h-full object-cover group-hover:scale-105 transition duration-700">
            <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-transparent to-transparent"></div>
            <span class="absolute bottom-2.5 left-3 right-3 text-white font-serif text-sm font-bold leading-tight">
              Sunset Sky Terrace
            </span>
          </div>
        </div>

        <!-- Signature Philosophy Card -->
        <div style="background-color: var(--bg-card); border-color: rgba(197, 160, 89, 0.5);"
             class="border rounded-2xl p-5 shadow-lg flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <p style="color: var(--accent-gold);" class="text-xs font-bold uppercase tracking-[0.22em]">Signature Philosophy</p>
            <p class="font-serif text-2xl font-bold mt-0.5">Warm Filipino Hospitality</p>
            <p style="color: var(--text-secondary);" class="text-xs sm:text-sm mt-1 leading-relaxed">
              Thoughtful personal touches, serene spaces, and seamless guest experiences from check-in to celebration.
            </p>
          </div>
          <a href="#booking"
             class="shrink-0 bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold text-xs uppercase tracking-wider px-5 py-3 rounded-full text-center transition">
            Book Stay →
          </a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- SUITES & ROOMS SHOWCASE (INDIVIDUAL ROOM CARDS + LIVE STATUS + VIEW MORE) -->
<section id="accommodations" style="background-color: var(--bg-secondary);" class="py-24 px-4 sm:px-8 lg:px-10">
  <div class="max-w-[1440px] mx-auto">
    <div class="flex flex-col md:flex-row md:items-end justify-between gap-6 mb-10">
      <div>
        <span style="color: var(--accent-primary);" class="text-xs font-bold uppercase tracking-[0.28em]">Accommodations & Suites</span>
        <h2 class="text-4xl md:text-5xl font-bold mt-2">Refined Rooms & Royal Sanctuaries</h2>
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" onclick="filterSuites('all', this)"
                class="suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider bg-[#66315D] text-white transition">
          All (9)
        </button>
        <button type="button" onclick="filterSuites('standard', this)" style="border-color: var(--border-subtle);"
                class="suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition">
          Standard (3)
        </button>
        <button type="button" onclick="filterSuites('family', this)" style="border-color: var(--border-subtle);"
                class="suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition">
          Family (3)
        </button>
        <button type="button" onclick="filterSuites('vip', this)" style="border-color: var(--border-subtle);"
                class="suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition">
          VIP Jacuzzi (2)
        </button>
        <button type="button" onclick="filterSuites('event', this)" style="border-color: var(--border-subtle);"
                class="suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition">
          Event Hall (1)
        </button>
      </div>
    </div>

    <?php
    $individualSuites = [
      [
        'code' => 'Room A',
        'name' => 'Room A (Standard Room)',
        'cat'  => 'standard',
        'badge' => 'ROOM A • STANDARD ROOM',
        'sub'  => '1 night(s) • Capacity: up to 3 pax',
        'price' => '₱3,500',
        'dp'   => 'Required Downpayment (50%): ₱1,750',
        'desc' => 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Plush bedding, private marble bath & freestanding soaking tub.',
        'img'  => 'assets/images/STANDARD ROOM A.jpg',
        'vip'  => false
      ],
      [
        'code' => 'Room B',
        'name' => 'Room B (Standard Room)',
        'cat'  => 'standard',
        'badge' => 'ROOM B • STANDARD ROOM',
        'sub'  => '1 night(s) • Capacity: up to 3 pax',
        'price' => '₱3,500',
        'dp'   => 'Required Downpayment (50%): ₱1,750',
        'desc' => 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Boutique lavender interiors & crystal lighting.',
        'img'  => 'assets/images/STANDARD ROOM B.png',
        'vip'  => false
      ],
      [
        'code' => 'Room C',
        'name' => 'Room C (Standard Room)',
        'cat'  => 'standard',
        'badge' => 'ROOM C • STANDARD ROOM',
        'sub'  => '1 night(s) • Capacity: up to 3 pax',
        'price' => '₱3,500',
        'dp'   => 'Required Downpayment (50%): ₱1,750',
        'desc' => 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Quiet wing sanctuary with marble soaking bath.',
        'img'  => 'assets/images/STANDARD ROOM C.png',
        'vip'  => false
      ],
      [
        'code' => 'FR1',
        'name' => 'FR1 (Family Room)',
        'cat'  => 'family',
        'badge' => 'FR1 • FAMILY ROOM',
        'sub'  => '1 night(s) • Capacity: up to 5 pax',
        'price' => '₱6,000',
        'dp'   => 'Required Downpayment (50%): ₱3,000',
        'desc' => 'Up to 5 guests included with no extra person charge. Features private L-shaped lounge & dual-vanity marble bath.',
        'img'  => 'assets/images/family room A.png',
        'vip'  => false
      ],
      [
        'code' => 'FR2',
        'name' => 'FR2 (Family Room)',
        'cat'  => 'family',
        'badge' => 'FR2 • FAMILY ROOM',
        'sub'  => '1 night(s) • Capacity: up to 5 pax',
        'price' => '₱6,000',
        'dp'   => 'Required Downpayment (50%): ₱3,000',
        'desc' => 'Up to 5 guests included with no extra person charge. Spacious family suite with ambient cove lighting.',
        'img'  => 'assets/images/family room B.png',
        'vip'  => false
      ],
      [
        'code' => 'FR3',
        'name' => 'FR3 (Family Room)',
        'cat'  => 'family',
        'badge' => 'FR3 • FAMILY ROOM',
        'sub'  => '1 night(s) • Capacity: up to 5 pax',
        'price' => '₱6,000',
        'dp'   => 'Required Downpayment (50%): ₱3,000',
        'desc' => 'Up to 5 guests included with no extra person charge. Multi-bed family quarters & private living area.',
        'img'  => 'assets/images/family room C.png',
        'vip'  => false
      ],
      [
      'code' => 'VIP 1',
      'name' => 'VIP 1 (VIP Jacuzzi Suite)',
      'cat'  => 'vip',
      'badge' => 'EXCLUSIVE VIP 1 • PRIVATE JACUZZI',
      'sub' => '1 night(s) • Capacity: up to 4 pax (2 base + max 2 extra)',
      'price' => '₱9,500',
      'dp'   => 'Required Downpayment (50%): ₱4,750',
      'desc' => 'Exclusive flagship velvet-and-brass suite (2 base pax, +₱1,500/night per extra guest up to +2 additional pax). Includes private hydro-massage Jacuzzi.',
      'img'  => 'assets/images/VIP ROOM 1.png',
      'vip'  => true
    ],
    [
      'code' => 'VIP 2',
      'name' => 'VIP 2 (VIP Jacuzzi Suite)',
      'cat'  => 'vip',
      'badge' => 'EXCLUSIVE VIP 2 • PRIVATE JACUZZI',
      'sub'  => '1 night(s) • Up to 4 Pax (+Max 2 Additional Pax Allowed)',
      'price' => '₱9,500',
      'dp'   => 'Required Downpayment (50%): ₱4,750',
      'desc' => 'Exclusive royal sanctuary (2 base pax, +₱1,500/night per extra guest up to +2 additional pax). Private heated hydro-massage Jacuzzi & mountain view.',
      'img'  => 'assets/images/VIP 2 ROOM 2.png',
      'vip'  => true
    ],
      [
        'code' => 'Grand Hall',
        'name' => 'Grand Hall (Event Hall)',
        'cat'  => 'event',
        'badge' => 'GRAND BALLROOM • UP TO 40 PAX',
        'sub'  => '1 night(s) • Capacity: up to 40 pax',
        'price' => '₱15,000',
        'dp'   => 'Required Downpayment (50%): ₱7,500',
        'desc' => 'Covers up to 30 persons (+₱500/extra guest up to 40 pax). Crystal chandeliers & marble dance floor.',
        'img'  => 'assets/images/EVENT HALL MAIN PIC.png',
        'vip'  => false
      ],
    ];
    ?>

    <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-7">
      <?php foreach ($individualSuites as $s): ?>
        <div data-suite-cat="<?= $s['cat'] ?>"
             data-room-code="<?= htmlspecialchars($s['code']) ?>"
             onclick="if (!event.target.closest('a, button')) openRoomDetailsModal('<?= $s['cat'] ?>', false, '<?= htmlspecialchars($s['code'], ENT_QUOTES) ?>')"
             class="suite-card luxury-card <?= $s['vip'] ? 'vip-gold-card' : '' ?> rounded-3xl overflow-hidden shadow-lg flex flex-col justify-between cursor-pointer">
          <div>
            <div class="relative h-64 overflow-hidden group">
              <img src="<?= htmlspecialchars($s['img']) ?>" alt="<?= htmlspecialchars($s['name']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-700">
              <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-black/20 to-transparent"></div>
              <div class="absolute top-4 left-4 <?= $s['vip'] ? 'bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#C5A059] text-[#1E0733] shadow-lg ring-2 ring-white/40' : 'bg-[#1E0733]/85 text-[#CA9BF7]' ?> text-[10px] font-extrabold uppercase tracking-widest px-3.5 py-1.5 rounded-full">
              <?= htmlspecialchars($s['badge']) ?>
            </div>
            <?php if ($s['vip']): ?>
              <div class="absolute bottom-16 right-4 bg-[#1E0733]/90 border border-[#E2BE72] text-[#E2BE72] text-[10px] font-bold uppercase tracking-wider px-2.5 py-1 rounded-lg backdrop-blur-md shadow">
                + Additional Pax OK
              </div>
            <?php endif; ?>
              <span class="suite-live-status absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-emerald-500/90 text-white shadow">
                Available
              </span>
              <button type="button" onclick="openRoomDetailsModal('<?= $s['cat'] ?>', false, '<?= htmlspecialchars($s['code'], ENT_QUOTES) ?>')"
                      class="absolute top-4 right-4 w-8 h-8 rounded-full bg-black/55 hover:bg-black text-white flex items-center justify-center backdrop-blur-md transition"
                      title="Expand Room Details & Photos">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/></svg>
              </button>
              <div class="absolute bottom-4 left-6 right-6 text-white">
                <p class="text-[11px] text-white/85 font-medium"><?= htmlspecialchars($s['sub']) ?></p>
                <h3 class="text-2xl font-bold leading-tight"><?= htmlspecialchars($s['name']) ?></h3>
              </div>
            </div>
            <div class="p-6">
             <div class="flex items-center justify-between gap-2 flex-wrap">
              <div class="inline-flex items-baseline gap-1.5 px-3.5 py-1.5 rounded-2xl shadow-sm <?= $s['vip']
                ? 'bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#C5A059] text-[#1E0733] ring-2 ring-[#E2BE72]/50'
                : 'bg-[#66315D] text-white dark:bg-[#CA9BF7] dark:text-[#1E0733]' ?>">
                <span class="text-2xl font-extrabold tracking-tight"><?= $s['price'] ?></span>
                <span class="text-[11px] font-bold opacity-85">/ night</span>
              </div>
              <button type="button" onclick="openRoomDetailsModal('<?= $s['cat'] ?>', true, '<?= htmlspecialchars($s['code'], ENT_QUOTES) ?>')"
        data-rating-room="<?= htmlspecialchars($s['code']) ?>"
        class="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-1 rounded-full bg-[#C5A059]/15 text-[#9c7832] dark:text-[#E2BE72] hover:bg-[#C5A059]/25 transition">
              <span>★ Loading...</span>
            </button>
              </div>
              <p class="text-xs font-bold mt-1.5" style="color: var(--accent-primary);"><?= htmlspecialchars($s['dp']) ?></p>
              <p style="color: var(--text-secondary);" class="text-xs mt-2 leading-relaxed"><?= htmlspecialchars($s['desc']) ?></p>
            </div>
          </div>
          <div class="px-6 pb-6 flex items-center gap-3">
            <a href="#booking" onclick="selectSpecificRoomForBooking('<?= htmlspecialchars($s['code']) ?>', '<?= $s['cat'] ?>')"
               class="suite-book-cta flex-1 text-center <?= $s['vip'] ? 'bg-gradient-to-r from-[#C5A059] to-[#E2BE72] text-[#1E0733]' : 'bg-[#CA9BF7] text-[#1E0733]' ?> font-bold py-3 rounded-full text-xs uppercase tracking-[0.16em] hover:opacity-90 transition">
              Select Room
            </a>
            <button type="button" onclick="openRoomDetailsModal('<?= $s['cat'] ?>', false, '<?= htmlspecialchars($s['code'], ENT_QUOTES) ?>')"
                    style="border-color: var(--border-subtle);"
                    class="flex-1 text-center border hover:border-[#CA9BF7] font-bold py-3 rounded-full text-xs uppercase tracking-[0.16em] transition">
              View More
            </button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ROOFTOP INFINITY POOL & TERRACE (3D INTERACTIVE CARDS) -->
<section id="venues" class="py-24 px-4 sm:px-8 lg:px-10">
  <div class="max-w-[1440px] mx-auto">
    <div class="text-center max-w-2xl mx-auto mb-14">
      <span style="color: var(--accent-primary);" class="text-xs font-bold uppercase tracking-[0.3em]">Resort Amenities</span>
      <h2 class="text-4xl md:text-5xl font-bold mt-2">Rooftop Infinity Pool & Sunset Terrace</h2>
      <p style="color: var(--text-secondary);" class="text-sm mt-3">
        Complimentary for checked-in members—move cursor across each amenity for 3D depth.
      </p>
    </div>

    <div class="lookbook-3d-stage grid md:grid-cols-3 gap-7">
      <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
           class="lookbook-3d-card border rounded-3xl overflow-hidden shadow-xl group">
        <div class="relative h-72 overflow-hidden">
          <img src="assets/images/EVENT HALL POOL.png" alt="Rooftop Pool" class="h-full w-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Skyline Deck</span>
          <h3 class="text-2xl font-bold mt-1">Rooftop Infinity Pool</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2">Horizon edge pool with private cabanas and panoramic mountain views.</p>
        </div>
      </div>

      <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
           class="lookbook-3d-card border rounded-3xl overflow-hidden shadow-xl group">
        <div class="relative h-72 overflow-hidden">
          <img src="assets/images/TERRACE FOR ALL.png" alt="Pergola Terrace" class="h-full w-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Open-Air Lounge</span>
          <h3 class="text-2xl font-bold mt-1">Twilight Pergola Lounge</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2">Al-fresco dining and cocktail terrace illuminated by fairy lights and evening breezes.</p>
        </div>
      </div>

      <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
           class="lookbook-3d-card border rounded-3xl overflow-hidden shadow-xl group">
        <div class="relative h-72 overflow-hidden">
          <img src="assets/images/TERRACE FOR ALL DIN.png" alt="Evening Terrace" class="h-full w-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Sunset Deck</span>
          <h3 class="text-2xl font-bold mt-1">Evening Sunset Deck</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2">Intimate sunken lounge seating ideal for sunset drinks and stargazing.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ARCHITECTURAL 3D LOOKBOOK GALLERY (IDENTICAL ON index.php & guest_home.php) -->
<section id="gallery" style="background-color: var(--bg-secondary);" class="py-24 px-6">
  <div class="max-w-[1440px] mx-auto">
    <div class="text-center mb-12">
      <span style="color: var(--accent-primary);" class="text-xs font-bold uppercase tracking-[0.28em]">3D Visual Lookbook</span>
      <h2 class="text-4xl font-bold mt-2">Inside Bella Vista</h2>
      <p style="color: var(--text-secondary);" class="text-xs mt-2">Move cursor across each space for 3D depth • Click any card to launch full 3D gallery</p>
    </div>

    <?php
      $lookbookMasterList = "['assets/images/EVENT HALL POOL.png', 'assets/images/VIP ROOM 1.png', 'assets/images/VIP 1 BATHROOM.png', 'assets/images/grand hall.png', 'assets/images/details event hall.png', 'assets/images/TERRACE FOR ALL DIN.png', 'assets/images/living room family room.png', 'assets/images/bathroom family room 1.png', 'assets/images/STANDARD ROOM A.jpg', 'assets/images/VIP 2 BATHROOM.png']";
    ?>

    <div class="lookbook-3d-stage grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/EVENT HALL POOL.png" alt="Rooftop Infinity Pool" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#E2BE72] font-bold block">Skyline Sanctuary</span>
          <p class="font-serif text-xl font-bold">Rooftop Infinity Pool</p>
        </div>
      </div>

      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/VIP ROOM 1.png" alt="VIP Royal Suite" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold block">Flagship Suite</span>
          <p class="font-serif text-xl font-bold">Royal Velvet & Brass VIP Suite</p>
        </div>
      </div>

      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/VIP 1 BATHROOM.png" alt="VIP Jacuzzi" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#E2BE72] font-bold block">Private Spa</span>
          <p class="font-serif text-xl font-bold">Hydro-Massage Jacuzzi</p>
        </div>
      </div>

      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/grand hall.png" alt="Grand Hall" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold block">Grand Celebrations</span>
          <p class="font-serif text-xl font-bold">Chandelier Grand Ballroom</p>
        </div>
      </div>

      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/living room family room.png" alt="Family Living Lounge" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold block">Family Suite</span>
          <p class="font-serif text-xl font-bold">Private L-Shaped Lounge</p>
        </div>
      </div>

      <div onclick="openRoomGallery('Bella Vista 3D Lookbook', <?= $lookbookMasterList ?>)"
           class="lookbook-3d-card h-72 cursor-pointer group">
        <img src="assets/images/TERRACE FOR ALL DIN.png" alt="Evening Sunset Deck" class="h-full w-full object-cover">
        <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/85 via-transparent to-transparent"></div>
        <div class="lookbook-sheen"></div>
        <div class="lookbook-3d-label absolute bottom-4 left-5 right-5 text-white">
          <span class="text-[10px] uppercase tracking-[0.2em] text-[#E2BE72] font-bold block">Twilight Dining</span>
          <p class="font-serif text-xl font-bold">Evening Sunset Terrace</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- LIVE RESERVATION & CHECKOUT SECTION -->
<section id="booking" class="max-w-[1440px] mx-auto px-4 sm:px-8 lg:px-10 py-20">
  <div class="luxury-card rounded-3xl shadow-2xl overflow-hidden">
    <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-8 py-7">
      <span class="text-[10px] uppercase tracking-[0.28em] text-[#CA9BF7] font-bold">Member Reservation</span>
      <h2 class="text-3xl font-bold mt-1">Real-Time Availability & Checkout</h2>
      <p class="text-xs text-white/80 mt-1">Operating Days: Monday – Sunday • Check-In: 2:00 PM • Check-Out: 12:00 NN</p>
    </div>

    <form id="bvMainBookingForm" action="submit_booking.php" method="POST" enctype="multipart/form-data" class="p-8 space-y-8">
      <div>
        <h3 class="text-xl font-bold mb-4">1. Select Dates & Number of Guests</h3>
        <div class="grid md:grid-cols-5 gap-4">
          <div>
            <label style="color: var(--text-secondary);" class="block text-xs font-semibold uppercase mb-1">Check-In (2:00 PM)</label>
            <input type="date" id="check_in" name="check_in" min="<?= $min_checkin ?>" value="<?= htmlspecialchars($prefill_checkin) ?>" required
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-3.5 py-2.5 text-sm">
          </div>
          <div>
            <label style="color: var(--text-secondary);" class="block text-xs font-semibold uppercase mb-1">Check-Out (12:00 NN)</label>
            <input type="date" id="check_out" name="check_out" min="<?= $min_checkout ?>" value="<?= htmlspecialchars($prefill_checkout) ?>" required
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-3.5 py-2.5 text-sm">
          </div>
          <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-semibold uppercase mb-1">Guests (1–40 Pax)</label>
          <input type="number" id="base_guests" name="base_guests" min="1" max="40" value="2" required
                 oninput="onGuestTyping()"
                 onblur="finalizeGuestInput()"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-3.5 py-2.5 text-sm">
        </div>
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-semibold uppercase mb-1">Additional Guests (Optional)</label>
          <input type="number" id="additional_guests" name="additional_guests" min="0" max="10" value="0"
                 oninput="onGuestTyping()"
                 onblur="finalizeGuestInput()"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-3.5 py-2.5 text-sm">
            <span id="total_guests_badge" class="block text-[11px] font-bold mt-1" style="color: var(--accent-primary);">
              Total: 2 Pax
            </span>
            <!-- Ito ang ipapasa sa submit_booking.php -->
            <input type="hidden" id="num_guests" name="num_guests" value="2">
          </div>
          <div class="flex items-end">
            <button type="button" onclick="recalcTotalGuests(); checkRooms();"
                    class="w-full bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold py-2.5 px-4 rounded-xl text-xs uppercase tracking-wider transition">
              Check Availability
            </button>
          </div>
        </div>
      </div>

      <div>
        <h3 class="text-xl font-bold mb-3">2. Choose Available Room or Join Waitlist</h3>
        <div id="room_results" class="grid md:grid-cols-2 gap-4">
          <p style="color: var(--text-muted);" class="text-sm col-span-2">Checking real-time availability...</p>
        </div>
      </div>

      <div style="border-color: var(--border-subtle);" class="pt-6 border-t">
       <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="max-w-3xl mx-auto border rounded-3xl overflow-hidden shadow-xl flex flex-col justify-between">
          <div>
            <!-- Top Image Carousel -->
            <div class="relative h-64 bg-[#1E0733] overflow-hidden group">
              <img id="selected_room_img" src="assets/images/STANDARD ROOM A.jpg" alt="Selected Room" class="w-full h-full object-cover transition-all duration-500">
              <div class="absolute inset-0 bg-gradient-to-t from-black/85 via-black/20 to-transparent"></div>

              <!-- Top Left Pill -->
              <div id="selected_room_badge" class="absolute top-4 left-4 bg-[#1E0733]/85 text-[#CA9BF7] text-[10px] font-extrabold uppercase tracking-widest px-3.5 py-1.5 rounded-full backdrop-blur-md">
                ROOM A • STANDARD ROOM
              </div>

              <!-- Top Right Available + Expand Button -->
              <span class="absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-emerald-500/95 text-white shadow">
                Available
              </span>
              <button type="button" id="selected_room_expand_btn" onclick="openRoomDetailsModal('standard')"
                      class="absolute top-4 right-4 w-8 h-8 rounded-full bg-black/60 hover:bg-black text-white flex items-center justify-center backdrop-blur-md transition"
                      title="View Full Room Details & Reviews">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/>
                </svg>
              </button>

              <!-- Carousel Prev / Next Arrows -->
              <button type="button" onclick="stepSelectedPreviewPhoto(-1)" aria-label="Previous photo"
                      class="absolute left-3 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-black/65 hover:bg-black text-white text-base font-bold flex items-center justify-center transition">
                &lt;
              </button>
              <button type="button" onclick="stepSelectedPreviewPhoto(1)" aria-label="Next photo"
                      class="absolute right-3 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-black/65 hover:bg-black text-white text-base font-bold flex items-center justify-center transition">
                &gt;
              </button>

              <!-- Bottom Title & Carousel Dots -->
              <div class="absolute bottom-3.5 left-5 right-5 flex items-end justify-between gap-2 text-white">
                <div>
                  <p id="selected_room_sub" class="text-[11px] text-white/85 font-medium">1 night(s) • Capacity: up to 3 pax</p>
                  <h4 id="selected_room_title" class="font-serif text-2xl font-bold leading-tight">Room A (Standard Room)</h4>
                </div>
                <div id="selected_room_dots" class="flex items-center gap-1.5 bg-black/60 backdrop-blur-md px-2.5 py-1.5 rounded-full"></div>
              </div>
            </div>

            <!-- Room Rate, Star Rating & Specs Body -->
            <div class="p-5 space-y-4">
              <div class="flex items-center justify-between gap-2 flex-wrap">
                <div id="selected_room_price_pill" class="inline-flex items-baseline gap-1.5 px-3.5 py-1.5 rounded-2xl bg-[#66315D] text-white dark:bg-[#CA9BF7] dark:text-[#1E0733] shadow-sm">
                  <span id="selected_room_rate" class="text-xl font-extrabold tracking-tight">₱3,500</span>
                  <span class="text-[11px] font-bold opacity-85">/ night</span>
                </div>
                <button type="button" id="selected_room_rating_btn" onclick="openRoomDetailsModal('standard', true)"
                        class="inline-flex items-center gap-1 text-[11px] font-semibold px-3 py-1 rounded-full bg-[#C5A059]/15 text-[#9c7832] dark:text-[#E2BE72] hover:bg-[#C5A059]/25 transition">
                  <span>★ View Guest Reviews</span>
                </button>
              </div>

              <p id="selected_room_desc" style="color: var(--text-secondary);" class="text-xs leading-relaxed">
                Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Plush bedding, private marble bath & freestanding soaking tub.
              </p>

              <!-- Beds & Features -->
              <div style="border-color: var(--border-subtle);" class="border-t pt-3 grid grid-cols-1 sm:grid-cols-2 gap-3 text-[11px]">
                <div>
                  <p class="font-serif text-sm font-bold flex items-center gap-1.5 mb-1">
                    <span style="background-color: var(--accent-gold);" class="w-1.5 h-1.5 rounded-full inline-block"></span>
                    Beds and Bedding
                  </p>
                  <ul id="selected_room_bedding" style="color: var(--text-secondary);" class="space-y-1 list-disc pl-4 leading-snug"></ul>
                </div>
                <div>
                  <p class="font-serif text-sm font-bold flex items-center gap-1.5 mb-1">
                    <span style="background-color: var(--accent-gold);" class="w-1.5 h-1.5 rounded-full inline-block"></span>
                    Room Features & Bath
                  </p>
                  <ul id="selected_room_features" style="color: var(--text-secondary);" class="space-y-1 list-disc pl-4 leading-snug"></ul>
                </div>
              </div>
            </div>
          </div>

          <!-- Bottom Downpayment Summary + View More Button -->
          <div class="px-5 pb-5 space-y-2.5">
            <div id="due_banner" style="color: var(--accent-primary);" class="text-sm font-bold">
              Select a room to see downpayment amount
            </div>
            <button type="button" id="selected_room_view_more_btn" onclick="openRoomDetailsModal('standard')"
                    style="border-color: var(--border-subtle);"
                    class="w-full text-center border hover:border-[#CA9BF7] font-bold py-2.5 rounded-full text-xs uppercase tracking-[0.16em] transition">
              View Full Gallery & Guest Reviews
            </button>
          </div>
        </div>
      </div><!-- /Close 2-Column Guest Info & Room Preview Grid -->

      <!-- FORMAL TERMS & CONDITIONS + ACTION BAR -->
      <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
           class="border rounded-3xl overflow-hidden shadow-sm">
        <div style="border-color: var(--border-subtle);" class="px-6 py-4 border-b flex items-center justify-between gap-2">
          <div>
            <span style="color: var(--accent-gold);" class="text-[10px] font-bold uppercase tracking-[0.24em] block">
              Guest Agreement & House Policies
            </span>
            <h4 class="font-serif text-xl font-bold">Bella Vista Hotel & Events Place — Terms & Conditions</h4>
          </div>
          <span class="hidden sm:inline-block px-3 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider bg-[#66315D]/15 text-[#66315D] dark:text-[#CA9BF7]">
            5 Policies
          </span>
        </div>

        <div style="color: var(--text-secondary);" class="p-6 grid sm:grid-cols-2 lg:grid-cols-3 gap-4 text-xs leading-relaxed">
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4">
            <p style="color: var(--text-primary);" class="font-bold mb-1">1. Booking & Downpayment</p>
            <p>A downpayment is required to secure and confirm any reservation. The remaining balance must be settled upon check-in.</p>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4">
            <p style="color: var(--text-primary);" class="font-bold mb-1">2. Cancellation Policy</p>
            <p>Cancellations made less than 3 days prior to the check-in date are strictly non-refundable.</p>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4">
            <p style="color: var(--text-primary);" class="font-bold mb-1">3. Damage Policy</p>
            <p>Guests shall be held liable and billed for any damage or loss caused to hotel property, furniture, or fixtures during their stay.</p>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4">
            <p style="color: var(--text-primary);" class="font-bold mb-1">4. No Smoking Policy</p>
            <p>Smoking is strictly prohibited inside all guest rooms. A fine of <strong>₱2,000</strong> will be charged for violations.</p>
          </div>
          <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="border rounded-2xl p-4 sm:col-span-2 lg:col-span-2">
            <p style="color: var(--text-primary);" class="font-bold mb-1">5. Quiet Hours</p>
            <p>Noise and loud activities must be kept to a minimum after <strong>10:00 PM</strong> around the accommodation areas so all guests enjoy a peaceful rest.</p>
          </div>
        </div>

        <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
             class="px-6 py-5 border-t flex flex-col md:flex-row md:items-center justify-between gap-4">
          <label style="color: var(--text-primary);" class="flex items-center gap-3 text-xs sm:text-sm font-semibold cursor-pointer select-none">
            <input type="checkbox" id="accept_terms_cb" name="accept_terms" required class="w-4 h-4 accent-[#66315D] rounded">
            <span>I have read and agree to all 5 Terms and Conditions above.</span>
          </label>

          <button type="button" id="confirmSubmitReservationBtn" onclick="handleConfirmAndViewDownpayment()"
                  class="w-full md:w-auto bg-gradient-to-r from-[#66315D] to-[#4D1C35] hover:opacity-95 text-white font-bold text-xs sm:text-sm uppercase tracking-[0.2em] px-8 py-4 rounded-2xl shadow-lg transition cursor-pointer">
            Confirm & Submit Reservation →
          </button>
        </div>
      </div>
    </form>
  </div>
</section>

<!-- LUXURY FOOTER (CLEAN — NO SERVICE DESK / CONCIERGE LINKS) -->
<footer class="bg-[#160526] text-white/80 border-t border-white/10">
  <div class="max-w-[1440px] mx-auto px-6 py-14 grid md:grid-cols-3 gap-10">
    <div class="space-y-3">
      <div class="flex items-center gap-3.5">
        <div class="w-14 h-14 rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-md shrink-0">
          <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
        </div>
        <div>
          <span class="font-serif text-2xl font-bold tracking-[0.16em] text-white block leading-none">BELLA VISTA</span>
          <span class="text-[10px] uppercase tracking-[0.25em] text-[#C5A059] mt-1 block">Hotel & Events Place</span>
        </div>
      </div>
      <p class="text-xs text-white/65 leading-relaxed">
        An eco-chic boutique sanctuary nestled at the foothills of the mountains—celebrated for warm Filipino hospitality, picturesque views, and top-tier service.
      </p>
    </div>
    <div class="text-xs space-y-2">
      <p class="text-[10px] uppercase tracking-[0.24em] text-[#CA9BF7] font-bold">Member Quick Links</p>
      <ul class="space-y-1.5 text-white/70">
        <li><a href="guest_dashboard.php" class="hover:text-[#CA9BF7]">Guest Dashboard</a></li>
        <li><a href="#accommodations" class="hover:text-[#CA9BF7]">Suites & Room Reviews</a></li>
        <li><a href="#booking" class="hover:text-[#CA9BF7]">Online Reservations</a></li>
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

<!-- MARRIOTT-STYLE "VIEW MORE" ROOM DETAILS & REVIEWS MODAL -->
<div id="roomDetailsModal" class="hidden fixed inset-0 z-[75] bg-black/80 backdrop-blur-md items-center justify-center p-4 sm:p-6 overflow-y-auto">
  <div style="background-color: var(--bg-card); color: var(--text-primary); border-color: var(--border-subtle);"
       class="relative w-full max-w-5xl rounded-3xl border shadow-2xl overflow-hidden my-auto">

    <!-- Close Button -->
    <button type="button" onclick="closeRoomDetailsModal()"
            class="absolute top-4 right-4 z-20 w-10 h-10 rounded-full bg-black/70 hover:bg-black text-white flex items-center justify-center text-base font-bold transition">
      ✕
    </button>

    <!-- Top Full-Bleed Image Carousel -->
    <div class="relative h-80 sm:h-[26rem] bg-[#1E0733] overflow-hidden">
      <img id="rdmHeroImg" src="" alt="Suite Preview" class="w-full h-full object-cover transition-all duration-500">
      <div class="absolute inset-0 bg-gradient-to-t from-black/55 via-transparent to-transparent"></div>

      <button type="button" onclick="stepRoomDetailsPhoto(-1)" aria-label="Previous photo"
              class="absolute left-4 top-1/2 -translate-y-1/2 z-10 w-12 h-12 rounded-full bg-black/70 hover:bg-black text-white text-2xl leading-none font-bold flex items-center justify-center shadow-lg">&lt;</button>
      <button type="button" onclick="stepRoomDetailsPhoto(1)" aria-label="Next photo"
              class="absolute right-4 top-1/2 -translate-y-1/2 z-10 w-12 h-12 rounded-full bg-black/70 hover:bg-black text-white text-2xl leading-none font-bold flex items-center justify-center shadow-lg">&gt;</button>

      <div class="absolute bottom-4 left-1/2 -translate-x-1/2 flex items-center gap-2 bg-black/75 backdrop-blur-md px-5 py-2.5 rounded-full text-white">
        <div id="rdmDots" class="flex items-center gap-2"></div>
      </div>
    </div>

    <!-- Modal Body -->
    <div class="p-7 sm:p-10 max-h-[66vh] overflow-y-auto space-y-7">
      <!-- Title, Quick Specs & View Rates CTA -->
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-5">
        <div>
          <span id="rdmTagline" style="color: var(--accent-gold);" class="text-xs sm:text-sm font-bold uppercase tracking-[0.22em]"></span>
          <h3 id="rdmTitle" class="text-3xl sm:text-4xl font-bold mt-1"></h3>
          <p id="rdmSummary" style="color: var(--text-secondary);" class="text-sm sm:text-base mt-1.5 leading-relaxed"></p>
        </div>
        <a id="rdmBookBtn" href="#booking" onclick="closeRoomDetailsModal()"
           class="shrink-0 bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold px-8 py-3.5 rounded-full text-sm uppercase tracking-[0.16em] text-center shadow-md transition">
          Select & View Rates
        </a>
      </div>

      <div style="border-color: var(--border-subtle);" class="border-t pt-6 grid sm:grid-cols-2 gap-8">
        <div>
          <h4 class="font-serif text-xl sm:text-2xl font-bold flex items-center gap-2.5 mb-3">
            <span style="background-color: var(--accent-gold);" class="w-2 h-2 rounded-full inline-block"></span>
            Beds and Bedding
          </h4>
          <ul id="rdmBeddingList" style="color: var(--text-secondary);" class="space-y-2.5 text-sm sm:text-[15px] leading-relaxed list-disc pl-5"></ul>
        </div>
        <div>
          <h4 class="font-serif text-xl sm:text-2xl font-bold flex items-center gap-2.5 mb-3">
            <span style="background-color: var(--accent-gold);" class="w-2 h-2 rounded-full inline-block"></span>
            Room Features & Bath
          </h4>
          <ul id="rdmFeaturesList" style="color: var(--text-secondary);" class="space-y-2.5 text-sm sm:text-[15px] leading-relaxed list-disc pl-5"></ul>
        </div>
      </div>

      <!-- GUEST FEEDBACK & STAR RATING SECTION -->
      <div id="rdmReviewsAnchor" style="border-color: var(--border-subtle);" class="border-t pt-6 space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h4 class="font-serif text-2xl font-bold">Guest Ratings & Feedback</h4>
            <p style="color: var(--text-muted);" class="text-xs">Verified experiences from Bella Vista guests</p>
          </div>
          <div id="rdmRatingSummary" class="text-right"></div>
        </div>

        <!-- Write a Review Box (Eligible Checked-Out Guests Within 7 Days Only) -->
        <div id="rdmReviewIneligibleNotice"
             style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="hidden border rounded-2xl p-4 text-xs space-y-1">
          <p class="font-bold text-amber-500">★ Room Rating & Review Window (7 Days After Check-Out)</p>
          <p style="color: var(--text-secondary);">
            You can submit a star rating and comment only for rooms you have <strong>checked out from within the last 7 days</strong>. Once posted, your review stays visible here permanently.
          </p>
        </div>

        <form id="rdmReviewForm" onsubmit="submitRoomReview(event)"
              style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
              class="border rounded-2xl p-4 space-y-3">
          <input type="hidden" id="rdmReviewCategory" value="standard">
          <input type="hidden" id="rdmReviewRoomCode" value="Room A">
          <input type="hidden" id="rdmReviewRating" value="5">

          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <span class="text-xs font-bold uppercase tracking-wider block">Leave Your Star Rating & Comment</span>
              <span id="rdmEligibleStayBadge" class="text-[11px] font-semibold text-emerald-500"></span>
            </div>
            <div id="rdmStarPicker" class="flex items-center gap-1 text-xl cursor-pointer select-none">
              <button type="button" onclick="setReviewStars(1)" data-star="1" class="text-[#E2BE72] transition hover:scale-110">★</button>
              <button type="button" onclick="setReviewStars(2)" data-star="2" class="text-[#E2BE72] transition hover:scale-110">★</button>
              <button type="button" onclick="setReviewStars(3)" data-star="3" class="text-[#E2BE72] transition hover:scale-110">★</button>
              <button type="button" onclick="setReviewStars(4)" data-star="4" class="text-[#E2BE72] transition hover:scale-110">★</button>
              <button type="button" onclick="setReviewStars(5)" data-star="5" class="text-[#E2BE72] transition hover:scale-110">★</button>
            </div>
          </div>

          <textarea id="rdmReviewComment" rows="2" required
                    placeholder="Share what you loved about this room, comfort, cleanliness, or view..."
                    style="background-color: var(--bg-card); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-3.5 py-2 text-xs focus:outline-none focus:border-[#C5A059]"></textarea>

          <div class="flex items-center justify-between gap-3">
            <p id="rdmReviewStatus" class="text-xs font-semibold"></p>
            <button type="submit" id="rdmReviewSubmitBtn"
                    class="bg-gradient-to-r from-[#66315D] to-[#4D1C35] text-white font-bold px-5 py-2 rounded-full text-xs uppercase tracking-wider hover:opacity-95 transition">
              Post Feedback
            </button>
          </div>
        </form>

        <!-- Existing Guest Comments List -->
        <div id="rdmReviewsList" class="space-y-3"></div>
      </div>
    </div>
  </div>
</div>

<!-- LOOKBOOK LIGHTBOX MODAL -->
<div id="roomGalleryModal" class="hidden fixed inset-0 z-[70] bg-black/85 backdrop-blur-md items-center justify-center p-4">
  <div class="relative max-w-4xl w-full bg-[#1E0733] border border-[#CA9BF7]/30 rounded-3xl overflow-hidden shadow-2xl text-white">
    <div class="px-6 py-4 flex items-center justify-between border-b border-white/10">
      <h3 id="galleryModalTitle" class="text-2xl font-bold text-[#CA9BF7]">Suite Gallery</h3>
      <button type="button" onclick="closeRoomGallery()" class="w-9 h-9 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-sm">✕</button>
    </div>
    <div class="p-6">
      <div class="relative h-[52vh] bg-black/40 rounded-2xl overflow-hidden flex items-center justify-center">
        <img id="galleryModalImg" src="" alt="Room View" class="max-h-full max-w-full object-contain">
        <button type="button" onclick="stepGallery(-1)" class="absolute left-3 w-10 h-10 rounded-full bg-black/60 hover:bg-black text-white flex items-center justify-center">‹</button>
        <button type="button" onclick="stepGallery(1)" class="absolute right-3 w-10 h-10 rounded-full bg-black/60 hover:bg-black text-white flex items-center justify-center">›</button>
      </div>
      <div id="galleryModalThumbs" class="mt-4 flex gap-2.5 overflow-x-auto pb-1"></div>
    </div>
  </div>
</div>

<script>
// === THEME SWITCHER ===
function applyBvTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  localStorage.setItem('bv_theme', theme);
  const icon = document.getElementById('themeIcon');
  const label = document.getElementById('themeLabel');
  if (icon && label) {
    if (theme === 'dark') {
      icon.innerHTML = '<circle cx="12" cy="12" r="4"/><path stroke-linecap="round" d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32l1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32l1.41-1.41"/>';
      label.textContent = 'Light';
    } else {
      icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/>';
      label.textContent = 'Dark';
    }
  }
}
function toggleBvTheme() {
  const current = document.documentElement.getAttribute('data-theme') || 'light';
  applyBvTheme(current === 'dark' ? 'light' : 'dark');
}
applyBvTheme(localStorage.getItem('bv_theme') || 'light');

let currentSelectedRoomMeta = { name: 'Selected Room', dp: 0, total: 0 };
let dpEmphasisConfirmed = false;

// === SUITE FILTER ===
function filterSuites(cat, btn) {
  document.querySelectorAll('.suite-filter-btn').forEach(b => {
    b.className = 'suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition';
  });
  btn.className = 'suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider bg-[#66315D] text-white transition';

  document.querySelectorAll('.suite-card').forEach(card => {
    const match = (cat === 'all') || (card.dataset.suiteCat === cat);
    card.classList.toggle('hidden', !match);
  });
}

// === HERO SLIDESHOW ===
const heroCaptions = [
  '01 / Rooftop Infinity Pool & Sky Lounge',
  '02 / Bella Vista Grand Event Hall',
  '03 / Royal Velvet & Brass VIP Suite',
  '04 / Twilight Pergola Sky Terrace'
];
let currentHeroSlide = 0;
function goHeroSlide(idx) {
  const slides = document.querySelectorAll('.hero-slide');
  const dots = document.querySelectorAll('.hero-dot');
  if (!slides.length) return;
  currentHeroSlide = (idx + slides.length) % slides.length;
  slides.forEach((s, i) => s.classList.toggle('active', i === currentHeroSlide));
  dots.forEach((d, i) => {
    d.className = i === currentHeroSlide
      ? 'hero-dot w-8 h-1 rounded-full bg-[#CA9BF7] transition-all'
      : 'hero-dot w-4 h-1 rounded-full bg-white/40 transition-all';
  });
  const cap = document.getElementById('heroCaption');
  if (cap) cap.textContent = heroCaptions[currentHeroSlide];
}
setInterval(() => goHeroSlide(currentHeroSlide + 1), 6500);

function getRoomCapacityRules(roomType) {
  const t = (roomType || '').toLowerCase();
  if (t.includes('family')) {
    return { baseCap: 5, maxCap: 5, extraRate: 0, label: 'Up to 5 pax included (No extra pax allowed)' };
  }
  if (t.includes('event') || t.includes('hall')) {
    return { baseCap: 30, maxCap: 40, extraRate: 500, label: '30 base pax (+₱500/night per extra guest, max 40 pax)' };
  }
  if (t.includes('vip')) {
    return { baseCap: 2, maxCap: 4, extraRate: 1500, label: '2 base pax (+₱1,500/night per extra guest, max 4 pax)' };
  }
  // Default: Standard Room (Room A, Room B, Room C)
  return { baseCap: 2, maxCap: 3, extraRate: 1000, label: '2 base pax (+₱1,000/night for 1 extra guest, max 3 pax)' };
}

let activeRoomRules = { baseCap: 2, maxCap: 40, extraRate: 0, label: '' };
let activeRoomLabel = '';

function applySelectedRoomGuestLimit(roomObj = null, forceNormalize = false) {
  if (roomObj) {
    activeRoomRules = getRoomCapacityRules(roomObj.room_type);
    activeRoomLabel = roomObj.room_code || '';
  }

  const baseEl  = document.getElementById('base_guests');
  const addEl   = document.getElementById('additional_guests');
  const totalEl = document.getElementById('num_guests');
  const badgeEl = document.getElementById('total_guests_badge');
  if (!baseEl || !addEl) return;

  const maxAllowedTotal = roomObj ? activeRoomRules.maxCap : 40;
  const maxExtraAllowed = roomObj ? Math.max(0, activeRoomRules.maxCap - activeRoomRules.baseCap) : 10;

  baseEl.max = maxAllowedTotal;
  addEl.max  = maxExtraAllowed;

  const rawBase = baseEl.value.trim();
  const rawAdd  = addEl.value.trim();

  let base = rawBase === '' ? 1 : Math.min(maxAllowedTotal, Math.max(1, parseInt(rawBase, 10) || 1));
  let add  = rawAdd === '' ? 0 : Math.min(maxExtraAllowed, Math.max(0, parseInt(rawAdd, 10) || 0));

  // Siguraduhing hindi lalagpas ang total (base + add) sa maxCap ng napiling room
  if (roomObj && (base + add) > activeRoomRules.maxCap) {
    add = Math.max(0, activeRoomRules.maxCap - base);
  }

  if (forceNormalize || rawBase !== '') baseEl.value = base;
  if (forceNormalize || rawAdd !== '')  addEl.value = add;

  const total = base + add;
  if (totalEl) totalEl.value = total;

  if (badgeEl) {
    const roomInfo = activeRoomLabel
      ? ` (${activeRoomLabel}: ${activeRoomRules.label})`
      : '';
    badgeEl.textContent = add > 0
      ? `Total: ${total} Pax (${base} + ${add} Extra)${roomInfo}`
      : `Total: ${total} Pax${roomInfo}`;
  }
}

function recalcTotalGuests(forceNormalize = false) {
  applySelectedRoomGuestLimit(null, forceNormalize);
}

function onGuestTyping() {
  selectedRoomCodeFromCard = '';
  document.querySelectorAll('input[name=room_id]').forEach(r => r.checked = false);
  const baseEl = document.getElementById('base_guests');
  if (baseEl && baseEl.value.trim() === '') return; // Hayaang makapagbura muna bago mag-search
  recalcTotalGuests(false);
  checkRooms();
}

function finalizeGuestInput() {
  recalcTotalGuests(true);
  checkRooms();
}

function syncBookingBar() {
  enforceBookingDateRules('hero');
  document.getElementById('base_guests').value = document.getElementById('hero_guests').value;
  document.getElementById('additional_guests').value = 0;
  recalcTotalGuests();
}

// === MARRIOTT-STYLE ROOM CATALOG & REVIEWS ===
const ROOM_CATALOG = {
  standard: {
    tagline: 'Room A • Room B • Room C • ₱3,500 / Night',
    title: 'Standard Rooms',
    summary: '2–3 Guests (+₱1,000/night for 3rd guest) • 34 sqm • Complimentary High-Speed Wi-Fi & Rooftop Pool Access',
    photos: [
      'assets/images/STANDARD ROOM A.jpg',
      'assets/images/STANDARD ROOM B.png',
      'assets/images/STANDARD ROOM C.png',
      'assets/images/room a.png',
      'assets/images/room b.png',
      'assets/images/room c.png'
    ],
    bedding: [
      'Maximum Occupancy: 3 guests (2 base + 1 extra guest)',
      'Plush King or Queen bed with tufted lavender headboard',
      'Rollaway / extra floor mattress available on request',
      'Crisp 400-thread-count hotel linens & hypoallergenic pillows'
    ],
    features: [
      'Private marble bathroom with freestanding soaking tub',
      'Air-conditioning, Smart LED TV & complimentary Wi-Fi',
      'Coffee/tea maker, mini-fridge & complimentary bottled water',
      'Complimentary Rooftop Infinity Pool & Sunset Terrace access'
    ]
  },
  family: {
    tagline: 'FR1 • FR2 • FR3 • ₱6,000 / Night',
    title: 'Family Rooms',
    summary: 'Up to 5 Guests (No Extra Person Charge) • 58 sqm • Private L-Shaped Lounge & Dual-Vanity Bath',
    photos: [
      'assets/images/family room A.png',
      'assets/images/family room B.png',
      'assets/images/family room C.png',
      'assets/images/living room family room.png',
      'assets/images/bathroom family room 1.png',
      'assets/images/bathroom family room 2.png',
      'assets/images/bathroom family room 3.png'
    ],
    bedding: [
      'Maximum Occupancy: 5 guests included in base rate',
      '2 Queen / Double beds + convertible sofa lounge',
      'Plush pillows, duvet sets & bedside USB charging ports',
      'Spacious sleeping & living separation for families'
    ],
    features: [
      'Dedicated L-shaped living lounge with ambient cove lighting',
      'Dual-vanity marble bathroom with rain shower & soaking tub',
      'Mini refrigerator, electric kettle, dining nook & Smart TV',
      'Complimentary Rooftop Infinity Pool & Sunset Terrace access'
    ]
  },
  vip: {
  tagline: 'VIP 1 & VIP 2 • ₱9,500 / Night • Flagship Royal Sanctuary',
  title: 'VIP Jacuzzi Suites',
  summary: '2–4 Guests (+₱1,500/night for 3rd–4th guest) • 65 sqm • Private Illuminated Hydro-Massage Jacuzzi',
    photos: [
      'assets/images/VIP ROOM 1.png',
      'assets/images/VIP 1 BATHROOM.png',
      'assets/images/VIP 2 ROOM 2.png',
      'assets/images/VIP 2 BATHROOM.png',
      'assets/images/VIP 2 BR.png'
    ],
    bedding: [
      '1 Royal King canopy/tufted bed in velvet-and-brass styling',
      'Luxury goose-down alternative pillows & silk-touch throws',
      'Private sitting parlor with velvet accent chairs',
      'Blackout drapery for uninterrupted rest'
    ],
    features: [
      'Private indoor heated hydro-massage Jacuzzi tub',
      'Panoramic arched windows overlooking the mountain foothills',
      'Mini bar counter, espresso/tea station & bathrobes',
      'Complimentary Rooftop Infinity Pool & Sunset Terrace access'
    ]
  },
  event: {
    tagline: 'Bella Vista Grand Ballroom • ₱15,000 / Night',
    title: 'Grand Event Hall',
    summary: 'Covers 30 Guests (+₱500/extra guest up to 40 Pax) • Crystal Chandeliers & Marble Dance Floor',
    photos: [
      'assets/images/EVENT HALL MAIN PIC.png',
      'assets/images/event hall.png',
      'assets/images/grand hall.png',
      'assets/images/details event hall.png'
    ],
    bedding: [
      'Capacity: 30 guests included (expandable up to 40 guests)',
      'Flexible banquet, wedding reception, or conference seating',
      'Dedicated bridal / VIP holding lounge access',
      'Customizable table linens & floral centerpiece staging'
    ],
    features: [
      'Cascading crystal chandeliers & programmable lavender mood lighting',
      'Polished marble dance floor & elevated stage area',
      'Full air-conditioning & acoustic sound-ready layout',
      'Direct access to Twilight Pergola & Sunset Terrace'
    ]
  }
};

let reviewsCache = {};
let activeRdmCategory = 'standard';
let activeRdmRoomCode = 'Room A';
let activeRdmPhotoIdx = 0;

function renderStarsString(rating) {
  const full = Math.round(rating);
  return '★'.repeat(full) + '☆'.repeat(Math.max(0, 5 - full));
}

async function loadRoomReviews() {
  try {
    const res = await fetch('/bella_vista/public/realtime_api.php?action=get_room_reviews');
    const data = await res.json();
    if (!data.success || !data.rooms) return;
    reviewsCache = data.rooms;

    document.querySelectorAll('[data-rating-room]').forEach(badge => {
      const rc = badge.getAttribute('data-rating-room');
      const info = reviewsCache[rc] || { avg_rating: 0, review_count: 0 };
      if (info.review_count > 0) {
        badge.innerHTML = `<span>★ ${info.avg_rating.toFixed(1)}</span><span class="opacity-75">(${info.review_count} ${info.review_count === 1 ? 'Review' : 'Reviews'})</span>`;
      } else {
        badge.innerHTML = `<span>☆ No reviews yet</span>`;
      }
    });

    if (!document.getElementById('roomDetailsModal').classList.contains('hidden')) {
      renderModalReviews(activeRdmRoomCode);
    }
  } catch (e) {}
}

const ELIGIBLE_REVIEW_ROOMS = <?= json_encode($eligibleReviewRooms) ?>;
const ELIGIBLE_REVIEW_DETAILS = <?= json_encode($eligibleReviewDetails) ?>;

function openRoomDetailsModal(cat, scrollToReviews = false, roomCode = '') {
  const spec = ROOM_CATALOG[cat];
  if (!spec) return;

  const defaultCodeByCat = { standard: 'Room A', family: 'FR1', vip: 'VIP 1', event: 'Grand Hall' };
  const targetRoomCode = roomCode || defaultCodeByCat[cat] || 'Room A';

  activeRdmCategory = cat;
  activeRdmRoomCode = targetRoomCode;
  activeRdmPhotoIdx = 0;

  document.getElementById('rdmTagline').textContent = `${targetRoomCode} • ${spec.tagline}`;
  document.getElementById('rdmTitle').textContent = `${targetRoomCode} — ${spec.title}`;
  document.getElementById('rdmSummary').textContent = spec.summary;
  document.getElementById('rdmReviewCategory').value = cat;
  document.getElementById('rdmReviewRoomCode').value = targetRoomCode;
  document.getElementById('rdmReviewStatus').textContent = '';

  const isEligibleForRoom = Array.isArray(ELIGIBLE_REVIEW_ROOMS) && ELIGIBLE_REVIEW_ROOMS.includes(targetRoomCode);
  const revFormEl = document.getElementById('rdmReviewForm');
  const revNoticeEl = document.getElementById('rdmReviewIneligibleNotice');
  const revBadgeEl = document.getElementById('rdmEligibleStayBadge');

  if (revFormEl && revNoticeEl) {
    revFormEl.classList.toggle('hidden', !isEligibleForRoom);
    revNoticeEl.classList.toggle('hidden', isEligibleForRoom);
    if (isEligibleForRoom && revBadgeEl && ELIGIBLE_REVIEW_DETAILS[targetRoomCode]) {
      const det = ELIGIBLE_REVIEW_DETAILS[targetRoomCode];
      revBadgeEl.textContent = `✓ Checked out from ${det.room_code} (${det.booking_ref}) — Eligible within 7 days`;
    }
  }

  document.getElementById('rdmBeddingList').innerHTML = spec.bedding.map(item => `<li>${item}</li>`).join('');
  document.getElementById('rdmFeaturesList').innerHTML = spec.features.map(item => `<li>${item}</li>`).join('');

  document.getElementById('rdmBookBtn').onclick = function () {
    closeRoomDetailsModal();
    selectSpecificRoomForBooking(targetRoomCode, cat);
  };

  setRoomDetailsPhoto(0);
  renderModalReviews(targetRoomCode);

  const modal = document.getElementById('roomDetailsModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');

  if (scrollToReviews) {
    setTimeout(() => {
      document.getElementById('rdmReviewsAnchor')?.scrollIntoView({ behavior: 'smooth' });
    }, 150);
  }
}

function setRoomDetailsPhoto(idx) {
  const spec = ROOM_CATALOG[activeRdmCategory];
  if (!spec || !spec.photos || !spec.photos.length) return;
  activeRdmPhotoIdx = (idx + spec.photos.length) % spec.photos.length;

  const imgEl = document.getElementById('rdmHeroImg');
  if (imgEl) imgEl.src = spec.photos[activeRdmPhotoIdx];

  const dotsEl = document.getElementById('rdmDots');
  if (dotsEl) {
    dotsEl.innerHTML = spec.photos.map((_, i) => `
      <button type="button" onclick="setRoomDetailsPhoto(${i})"
              class="w-2.5 h-2.5 rounded-full transition ${i === activeRdmPhotoIdx ? 'bg-[#E2BE72] scale-125' : 'bg-white/40 hover:bg-white/75'}"></button>
    `).join('');
  }
}

function stepRoomDetailsPhoto(delta) {
  setRoomDetailsPhoto(activeRdmPhotoIdx + delta);
}

function closeRoomDetailsModal() {
  const modal = document.getElementById('roomDetailsModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function setReviewStars(starCount) {
  const ratingInput = document.getElementById('rdmReviewRating');
  if (ratingInput) ratingInput.value = starCount;

  document.querySelectorAll('#rdmStarPicker button[data-star]').forEach(btn => {
    const val = Number(btn.getAttribute('data-star'));
    btn.className = val <= starCount
      ? 'text-[#E2BE72] transition hover:scale-110'
      : 'text-stone-400/50 transition hover:scale-110';
  });
}

function renderModalReviews(roomCode) {
  const info = reviewsCache[roomCode] || { avg_rating: 0, review_count: 0, reviews: [] };
  const summaryEl = document.getElementById('rdmRatingSummary');
  const listEl = document.getElementById('rdmReviewsList');

  if (info.review_count > 0) {
    summaryEl.innerHTML = `
      <span class="text-lg font-bold text-[#E2BE72]">${renderStarsString(info.avg_rating)}</span>
      <p class="text-xs font-bold">${info.avg_rating.toFixed(1)} out of 5 • ${info.review_count} ${info.review_count === 1 ? 'Review' : 'Reviews'} (${escapeHtml(roomCode)})</p>
    `;
  } else {
    summaryEl.innerHTML = `<span style="color: var(--text-muted);" class="text-xs font-semibold">No reviews yet for ${escapeHtml(roomCode)}.</span>`;
  }

  if (!info.reviews || info.reviews.length === 0) {
    listEl.innerHTML = `
      <div style="background-color: var(--bg-primary); border-color: var(--border-subtle); color: var(--text-muted);"
           class="border rounded-2xl p-4 text-xs text-center">
        No feedback comments yet for ${escapeHtml(roomCode)}.
      </div>
    `;
    return;
  }

  listEl.innerHTML = info.reviews.map(r => `
    <div style="background-color: var(--bg-primary); border-color: var(--border-subtle);" class="border rounded-2xl p-4 space-y-1.5">
      <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <span class="font-bold text-xs">${escapeHtml(r.guest_name)}</span>
          ${r.is_verified_stay ? '<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">✓ Verified Stay</span>' : ''}
        </div>
        <span style="color: var(--text-muted);" class="text-[11px]">${escapeHtml(r.date)}</span>
      </div>
      <div class="text-sm text-[#E2BE72] leading-none">${renderStarsString(r.rating)}</div>
      <p style="color: var(--text-secondary);" class="text-sm leading-relaxed pt-1.5">${escapeHtml(r.comment)}</p>
    </div>
  `).join('');
}

async function submitRoomReview(e) {
  e.preventDefault();
  const category = document.getElementById('rdmReviewCategory').value;
  const roomCode = document.getElementById('rdmReviewRoomCode').value;
  const rating   = document.getElementById('rdmReviewRating').value;
  const comment  = document.getElementById('rdmReviewComment').value.trim();
  const statusEl = document.getElementById('rdmReviewStatus');
  const btn      = document.getElementById('rdmReviewSubmitBtn');

  if (!comment) return;
  btn.disabled = true;
  btn.textContent = 'Posting...';

  const body = new URLSearchParams({
    action: 'submit_room_review',
    room_category: category,
    room_code: roomCode,
    rating: rating,
    comment: comment
  });

  try {
    const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
    const data = await res.json();

    if (data.error) {
      statusEl.className = 'text-xs font-semibold text-rose-500';
      statusEl.textContent = data.error;
    } else {
      statusEl.className = 'text-xs font-semibold text-emerald-500';
      statusEl.textContent = data.message;
      document.getElementById('rdmReviewComment').value = '';
      await loadRoomReviews();
    }
  } catch (err) {
    statusEl.className = 'text-xs font-semibold text-rose-500';
    statusEl.textContent = 'Unable to submit review right now.';
  } finally {
    btn.disabled = false;
    btn.textContent = 'Post Feedback';
  }
}

let selectedRoomCodeFromCard = '';

function selectSpecificRoomForBooking(roomCode, cat) {
  selectedRoomCodeFromCard = roomCode;
  const baseInput = document.getElementById('base_guests');
  const addInput  = document.getElementById('additional_guests');
  if (addInput) addInput.value = 0;

  if (cat === 'event' && Number(baseInput.value) < 30) {
    baseInput.value = 30;
  } else if (cat === 'family' && Number(baseInput.value) > 5) {
    baseInput.value = 4;
  } else if (cat === 'vip' && Number(baseInput.value) > 4) {
    baseInput.value = 2;
  } else if (cat === 'standard' && Number(baseInput.value) > 3) {
    baseInput.value = 2;
  }
  recalcTotalGuests();
  checkRooms();
}

function selectRoomCategoryForBooking(cat) {
  selectedRoomCodeFromCard = '';
  const baseInput = document.getElementById('base_guests');
  const addInput  = document.getElementById('additional_guests');
  if (addInput) addInput.value = 0;

  if (baseInput) {
    if (cat === 'event' && Number(baseInput.value) < 30) {
      baseInput.value = 30;
    } else if (cat === 'family' && Number(baseInput.value) > 5) {
      baseInput.value = 4;
    } else if (cat === 'vip' && Number(baseInput.value) > 4) {
      baseInput.value = 2;
    } else if (cat === 'standard' && Number(baseInput.value) > 3) {
      baseInput.value = 2;
    }
  }
  recalcTotalGuests();
  checkRooms();
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}

document.getElementById('roomDetailsModal').addEventListener('click', function (e) {
  if (e.target === this) closeRoomDetailsModal();
});

// === LOOKBOOK LIGHTBOX ===
let galleryImages = [];
let galleryIndex = 0;
function openRoomGallery(title, images) {
  galleryImages = images;
  galleryIndex = 0;
  document.getElementById('galleryModalTitle').textContent = title;
  const thumbs = document.getElementById('galleryModalThumbs');
  thumbs.innerHTML = images.map((src, i) => `
    <img src="${src}" onclick="setGalleryIndex(${i})"
         class="h-16 w-24 object-cover rounded-xl cursor-pointer border-2 ${i === 0 ? 'border-[#CA9BF7]' : 'border-transparent opacity-60'} hover:opacity-100 transition">
  `).join('');
  setGalleryIndex(0);
  const modal = document.getElementById('roomGalleryModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');
}
function setGalleryIndex(idx) {
  galleryIndex = (idx + galleryImages.length) % galleryImages.length;
  document.getElementById('galleryModalImg').src = galleryImages[galleryIndex];
  const thumbs = document.getElementById('galleryModalThumbs').querySelectorAll('img');
  thumbs.forEach((t, i) => {
    t.className = `h-16 w-24 object-cover rounded-xl cursor-pointer border-2 ${i === galleryIndex ? 'border-[#CA9BF7]' : 'border-transparent opacity-60'} hover:opacity-100 transition`;
  });
}
function stepGallery(delta) { setGalleryIndex(galleryIndex + delta); }
function closeRoomGallery() {
  const modal = document.getElementById('roomGalleryModal');
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}
document.getElementById('roomGalleryModal').addEventListener('click', function (e) {
  if (e.target === this) closeRoomGallery();
});

// === LIVE AVAILABILITY ===
const prefillRoomId = <?= (int)$prefill_room_id ?>;

async function checkRooms() {
  recalcTotalGuests();
  const checkIn    = document.getElementById('check_in').value;
  const checkOut   = document.getElementById('check_out').value;
  const baseGuests = document.getElementById('base_guests')?.value || 1;
  const addGuests  = document.getElementById('additional_guests')?.value || 0;
  const guests     = document.getElementById('num_guests').value;
  const container  = document.getElementById('room_results');
  if (!container) return;

  container.innerHTML = '<p style="color: var(--text-muted);" class="text-sm col-span-2">Checking real-time availability...</p>';

  let data = null;
  try {
    const res = await fetch(`check_availability.php?check_in=${encodeURIComponent(checkIn)}&check_out=${encodeURIComponent(checkOut)}&base_guests=${encodeURIComponent(baseGuests)}&guests=${encodeURIComponent(guests)}&additional_guests=${encodeURIComponent(addGuests)}`);
    const rawText = await res.text();
    try {
      data = JSON.parse(rawText);
    } catch (jsonErr) {
      console.error('Invalid JSON from check_availability.php:', rawText);
      container.innerHTML = `<p class="text-sm text-rose-500 font-semibold col-span-2">Unable to load rooms right now. Please check check_availability.php.</p>`;
      return;
    }
  } catch (netErr) {
    console.error('Fetch error in checkRooms:', netErr);
    container.innerHTML = `<p class="text-sm text-rose-500 font-semibold col-span-2">Network error while checking room availability.</p>`;
    return;
  }

  if (!data || data.error) {
    container.innerHTML = `<p class="text-sm text-rose-500 font-semibold col-span-2">${data?.error || 'Error loading rooms.'}</p>`;
    return;
  }

  if (!Array.isArray(data.rooms) || data.rooms.length === 0) {
    container.innerHTML = `<p class="text-sm text-amber-500 font-semibold col-span-2">No rooms or facilities match ${baseGuests} base + ${addGuests} additional guests.</p>`;
    return;
  }

// Sync live Booked / Available status sa 9 individual room cards sa taas
document.querySelectorAll('.suite-card[data-room-code]').forEach(card => {
  const code = card.dataset.roomCode;
  const match = data.rooms.find(r => r.room_code === code);
  const statusBadge = card.querySelector('.suite-live-status');
  const ctaBtn = card.querySelector('.suite-book-cta');
  if (match && statusBadge && ctaBtn) {
    if (match.is_maintenance) {
      statusBadge.textContent = 'Under Maintenance';
      statusBadge.className = 'suite-live-status absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-amber-600 text-white shadow';
      ctaBtn.textContent = 'Unavailable';
      ctaBtn.removeAttribute('href');
      ctaBtn.onclick = (e) => e.preventDefault();
      ctaBtn.className = 'suite-book-cta flex-1 text-center bg-stone-400/40 text-stone-500 cursor-not-allowed pointer-events-none font-bold py-3 rounded-full text-xs uppercase tracking-[0.16em]';
      card.classList.add('opacity-70');
    } else if (match.is_booked && match.booked_by_me) {
      card.classList.remove('opacity-70');
      statusBadge.textContent = 'Your Booking';
      statusBadge.className = 'suite-live-status absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-[#66315D] text-[#E2BE72] shadow';
      ctaBtn.textContent = 'Reserved by You';
    } else if (match.is_booked) {
      card.classList.remove('opacity-70');
      statusBadge.textContent = 'Booked';
      statusBadge.className = 'suite-live-status absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-rose-600 text-white shadow';
      ctaBtn.textContent = '+ Join Waitlist';
    } else {
      card.classList.remove('opacity-70');
      statusBadge.textContent = 'Available';
      statusBadge.className = 'suite-live-status absolute top-4 right-14 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase bg-emerald-500/90 text-white shadow';
      ctaBtn.textContent = 'Select Room';
    }
  }
});

const currentlyCheckedId = Number(document.querySelector('input[name="room_id"]:checked')?.value || 0);
const availableRooms = data.rooms.filter(r => !r.is_booked && !r.is_maintenance);
const suggestedRoom = [...availableRooms].sort((a, b) => a.grand_total - b.grand_total)[0] || null;
const defaultRoom = availableRooms.find(r => r.room_id === currentlyCheckedId)
                 || availableRooms.find(r => r.room_code === selectedRoomCodeFromCard)
                 || availableRooms.find(r => r.room_id === prefillRoomId)
                 || suggestedRoom;

  let waitlist = [];
  try {
    const wres = await fetch('/bella_vista/public/realtime_api.php?action=guest_state');
    const wdata = await wres.json();
    waitlist = Array.isArray(wdata.waitlist) ? wdata.waitlist : [];
  } catch (e) {}

  container.innerHTML = data.rooms.map(r => {
    if (r.is_maintenance) {
      return `
        <div style="background-color: var(--bg-secondary); border-color: rgba(217, 119, 6, 0.45);" class="border rounded-2xl p-4 opacity-75 cursor-not-allowed select-none flex flex-col justify-between gap-2">
          <div>
            <div class="flex items-center justify-between gap-2 font-bold">
              <span>${r.room_code} (${r.room_type})</span>
              <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase bg-amber-500/20 text-amber-500">Under Maintenance</span>
            </div>
            <p style="color: var(--text-secondary);" class="text-xs mt-1">₱${Number(r.base_rate).toLocaleString()}/night • Up to ${r.max_capacity} pax</p>
            <p class="text-xs text-amber-500 font-semibold mt-1.5">
              Temporarily closed for major repair & maintenance. Booking is disabled.
            </p>
          </div>
        </div>
      `;
    }

    if (r.is_booked) {
      if (r.booked_by_me) {
        return `
          <div style="background-color: var(--bg-primary); border-color: rgba(202, 155, 247, 0.45);" class="border rounded-2xl p-4 flex flex-col justify-between gap-3">
            <div>
              <div class="flex items-center justify-between gap-2 font-bold">
                <span>${r.room_code} (${r.room_type})</span>
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase bg-[#CA9BF7]/20 text-[#CA9BF7]">Your Booking</span>
              </div>
              <p style="color: var(--text-secondary);" class="text-xs mt-1">${r.nights} night(s) • ₱${Number(r.grand_total).toLocaleString()} • Up to ${r.max_capacity} pax</p>
            </div>
            <div class="p-3 rounded-xl bg-[#CA9BF7]/10 border border-[#CA9BF7]/30 flex flex-wrap items-center justify-between gap-2">
              <p class="text-xs font-semibold text-[#CA9BF7]">✓ You already reserved this room for these dates.</p>
              <a href="guest_dashboard.php#activeReservationSection"
                 class="text-[11px] font-bold uppercase tracking-wider underline text-[#E2BE72] hover:opacity-80">
                View Reservation →
              </a>
            </div>
          </div>
        `;
      }

      const onWaitlist = waitlist.find(w =>
        Number(w.room_id) === Number(r.room_id) &&
        w.check_in === checkIn &&
        w.check_out === checkOut
      );
      return `
        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-4 flex flex-col justify-between gap-3">
          <div>
            <div class="flex items-center justify-between gap-2 font-bold">
              <span>${r.room_code} (${r.room_type})</span>
              <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase bg-rose-500/20 text-rose-500">Booked</span>
            </div>
            <p style="color: var(--text-secondary);" class="text-xs mt-1">${r.nights} night(s) • ₱${r.grand_total.toLocaleString()} • Up to ${r.max_capacity} pax</p>
            <p style="color: var(--text-muted);" class="text-[11px] mt-1">
              Already reserved. Join the waitlist to get alerted immediately if a cancellation opens up.
            </p>
          </div>
          <div class="flex flex-col sm:flex-row gap-2">
            <button type="button" id="wl-btn-${r.room_id}"
                    onclick="joinRoomWaitlist(${r.room_id})"
                    class="flex-1 bg-[#4D1C35] hover:bg-[#66315D] text-[#CA9BF7] font-bold py-2 px-3 rounded-xl text-xs transition ${onWaitlist ? 'hidden' : ''}">
              + Join Waitlist & Notify Me
            </button>
            <button type="button" id="wl-cancel-${r.room_id}"
                    onclick="cancelRoomWaitlist(${r.room_id}, ${onWaitlist ? onWaitlist.waitlist_id : 0})"
                    class="flex-1 border border-rose-400/60 text-rose-500 hover:bg-rose-500/10 font-bold py-2 px-3 rounded-xl text-xs transition ${onWaitlist ? '' : 'hidden'}">
              Leave Waitlist
            </button>
          </div>
          <p id="wl-msg-${r.room_id}" class="${onWaitlist ? '' : 'hidden'} text-xs font-semibold text-emerald-500">
            ${onWaitlist ? 'You are on the waitlist for these dates.' : ''}
          </p>
        </div>
      `;
    }

const isChecked = defaultRoom && defaultRoom.room_id === r.room_id;
  const isSuggested = suggestedRoom && suggestedRoom.room_id === r.room_id;
  const isVipRoom = (r.room_type || '').toLowerCase().includes('vip');
  return `
    <label style="background: ${isVipRoom ? 'linear-gradient(145deg, var(--bg-primary) 70%, rgba(197, 160, 89, 0.16) 100%)' : 'var(--bg-primary)'}; border-color: ${isVipRoom || isSuggested ? '#C5A059' : 'var(--border-subtle)'};"
           class="${isVipRoom ? 'border-2 shadow-md' : 'border'} rounded-2xl p-4 cursor-pointer hover:border-[#E2BE72] transition flex items-start gap-3">
      <input type="radio" name="room_id" value="${r.room_id}" ${isChecked ? 'checked' : ''}
             onchange='onRoomRadioSelected(${JSON.stringify(r)})' required class="mt-1 accent-[#66315D]">
      <div class="w-full">
        <div class="flex justify-between items-center gap-2 font-bold">
          <span class="flex flex-wrap items-center gap-1.5">
            <span>${r.room_code} (${r.room_type})</span>
            ${isVipRoom ? `<span class="px-2.5 py-0.5 rounded-full text-xs font-extrabold uppercase bg-gradient-to-r from-[#C5A059] to-[#E2BE72] text-[#1E0733]">Exclusive VIP • Max ${getRoomCapacityRules(r.room_type).maxCap} Pax</span>` : ''}
            ${isSuggested ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase bg-[#C5A059]/20 text-[#9c7832] dark:text-[#E2BE72]">★ Suggested for ${guests} Pax</span>` : ''}
          </span>
          <span class="px-3 py-1 rounded-xl text-sm font-extrabold shadow-sm shrink-0 ${isVipRoom
            ? 'bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#C5A059] text-[#1E0733]'
            : 'bg-[#66315D] text-white dark:bg-[#CA9BF7] dark:text-[#1E0733]'}">
            ₱${r.grand_total.toLocaleString()}
          </span>
        </div>
        <p style="color: var(--text-secondary);" class="text-xs mt-1.5">${r.nights} night(s) • Base Rate: ₱${Number(r.base_rate).toLocaleString()}/night • Up to ${r.max_capacity} pax (+max ${r.max_additional ?? 2} add'l)</p>
        <p class="text-xs mt-1 font-semibold ${r.extra_pax > 0 ? (isVipRoom ? 'text-[#B89047] dark:text-[#E2BE72]' : 'text-[#66315D] dark:text-[#CA9BF7]') : 'opacity-75'}">
          ${r.extra_note}
        </p>
        <p class="text-xs font-bold mt-1">Required Downpayment (${r.dp_percent}%): ₱${r.downpayment.toLocaleString()}</p>
        </div>
      </label>
    `;
  }).join('');

  if (defaultRoom) {
    applySelectedRoomGuestLimit(defaultRoom);
    updateDue(defaultRoom.downpayment, defaultRoom.grand_total, defaultRoom);
  } else {
    activeRoomRules = { baseCap: 2, maxCap: 40, extraRate: 0, label: '' };
    activeRoomLabel = '';
    recalcTotalGuests();
    const banner = document.getElementById('due_banner');
    if (banner) banner.innerText = 'All matching rooms are currently booked—join a waitlist above';
  }
}

function onRoomRadioSelected(roomObj) {
  selectedRoomCodeFromCard = roomObj.room_code || '';
  applySelectedRoomGuestLimit(roomObj);
  updateDue(roomObj.downpayment, roomObj.grand_total, roomObj);
  checkRooms();
}

async function joinRoomWaitlist(roomId) {
  const checkIn  = document.getElementById('check_in').value;
  const checkOut = document.getElementById('check_out').value;
  const guests   = document.getElementById('num_guests').value;
  const btn      = document.getElementById(`wl-btn-${roomId}`);
  const msgEl    = document.getElementById(`wl-msg-${roomId}`);

  btn.disabled = true;
  btn.textContent = 'Adding to Waitlist...';

  const body = new URLSearchParams({
    action: 'join_waitlist',
    room_id: roomId,
    check_in: checkIn,
    check_out: checkOut,
    num_guests: guests
  });

  const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
  const data = await res.json();

  msgEl.classList.remove('hidden');
  if (data.error) {
    msgEl.className = 'text-xs font-semibold text-rose-500';
    msgEl.textContent = data.error;
    btn.disabled = false;
    btn.textContent = '+ Join Waitlist & Notify Me';
  } else {
    msgEl.className = 'text-xs font-semibold text-emerald-500';
    msgEl.innerHTML = `${data.message} <a href="guest_dashboard.php#notificationsSection" class="underline font-bold">View Alerts →</a>`;
    btn.classList.add('hidden');
    const cancelBtn = document.getElementById(`wl-cancel-${roomId}`);
    if (cancelBtn) cancelBtn.classList.remove('hidden');
    checkRooms();
  }
}

function showBellaVistaConfirm(title, body, onConfirm, confirmLabel = 'Yes, Leave Waitlist') {
  const modal = document.getElementById('bvLiveCenterModal');
  if (!modal) return;

  document.getElementById('bvLiveModalTag').textContent   = 'Confirmation Required';
  document.getElementById('bvLiveModalTitle').textContent = title;
  document.getElementById('bvLiveModalBody').textContent  = body;

  const actions = document.getElementById('bvLiveModalActions');
  actions.innerHTML = `
    <button type="button" id="bvConfirmProceedBtn"
            class="bg-gradient-to-r from-rose-500 to-rose-600 hover:opacity-95 text-white font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg transition">
      ${confirmLabel}
    </button>
    <button type="button" onclick="closeCenterPopup()"
            class="border border-white/25 hover:bg-white/10 text-white px-5 py-2.5 rounded-full text-xs font-semibold transition">
      Cancel
    </button>
  `;

  document.getElementById('bvConfirmProceedBtn').onclick = () => {
    closeCenterPopup();
    onConfirm();
  };

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function cancelRoomWaitlist(roomId, waitlistId = 0) {
  showBellaVistaConfirm(
    'Leave Waitlist?',
    'You will no longer be notified if this room opens up for your selected dates.',
    async () => {
      const checkIn  = document.getElementById('check_in').value;
      const checkOut = document.getElementById('check_out').value;
      const btn      = document.getElementById(`wl-cancel-${roomId}`);
      const msgEl    = document.getElementById(`wl-msg-${roomId}`);

      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Leaving...';
      }

      const body = new URLSearchParams({
        action: 'cancel_waitlist',
        waitlist_id: waitlistId || '',
        room_id: roomId,
        check_in: checkIn,
        check_out: checkOut
      });

      const res = await fetch('/bella_vista/public/realtime_api.php', { method: 'POST', body });
      const data = await res.json();

      if (msgEl) {
        msgEl.classList.remove('hidden');
        msgEl.className = data.error
          ? 'text-xs font-semibold text-rose-500'
          : 'text-xs font-semibold text-emerald-500';
        msgEl.textContent = data.error || data.message;
      }

      if (btn) {
        btn.disabled = false;
        btn.textContent = 'Leave Waitlist';
      }

      if (!data.error) checkRooms();
    }
  );
}

function updateDue(dp, total, meta = null) {
  if (meta && meta.room_code) {
    currentSelectedRoomMeta = {
      name: `${meta.room_code} (${meta.room_type})`,
      dp: Number(dp) || 0,
      total: Number(total) || 0
    };
  }
  const banner = document.getElementById('due_banner');
  if (banner) {
    if (meta && meta.extra_pax > 0) {
      banner.innerHTML = `
        <div class="bg-[#1E0733] text-white rounded-xl p-3 mt-2 text-left border border-[#E2BE72]">
          <p class="text-[11px] uppercase tracking-wider text-[#CA9BF7] font-bold">
            ${meta.num_guests} Pax (${meta.nights} Night/s) • +${meta.extra_pax} Extra Pax
          </p>
          <p class="text-xs text-white/80 mt-0.5">
            Base: ₱${meta.base_total.toLocaleString()} + Extra Pax Fee: <strong class="text-amber-300">+₱${meta.extra_pax_total.toLocaleString()}</strong>
          </p>
          <p class="text-xs font-semibold mt-0.5">Total Stay: ₱${total.toLocaleString()}</p>
          <p class="text-base font-extrabold text-[#E2BE72] mt-1">
            REQUIRED DOWNPAYMENT (${meta.dp_percent}%): ₱${dp.toLocaleString()}
          </p>
        </div>
      `;
    } else {
      banner.innerHTML = `
        <div class="bg-[#1E0733] text-white rounded-xl p-3 mt-2 text-left border border-[#CA9BF7]/50">
          <p class="text-[11px] uppercase tracking-wider text-[#CA9BF7] font-bold">
            ${meta ? meta.num_guests + ' Pax • ' + meta.nights + ' Night(s)' : 'Selected Stay'}
          </p>
          <p class="text-xs font-semibold mt-0.5">Total Stay: ₱${total.toLocaleString()}</p>
          <p class="text-base font-extrabold text-[#E2BE72] mt-1">
            REQUIRED DOWNPAYMENT: ₱${dp.toLocaleString()}
          </p>
        </div>
      `;
    }
  }
}

window.addEventListener('DOMContentLoaded', async () => {
  checkRooms();
  await loadRoomReviews();
  const autoCat = <?= json_encode($auto_review_cat) ?>;
  if (autoCat && ROOM_CATALOG[autoCat]) {
    openRoomDetailsModal(autoCat, true, <?= json_encode($_GET['room_code'] ?? '') ?>);
  }
});

// === STRICT PAST-DATE & 2:00 PM CHECK-IN CUTOFF LOCKING ===
function getLocalTodayStr() {
  const now = new Date();
  // Kapag 2:00 PM (14:00) na o lagpas na, kinabukasan na ang earliest check-in date
  if (now.getHours() >= 14) {
    now.setDate(now.getDate() + 1);
  }
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function addDaysStr(dateStr, days) {
  const [y, m, d] = dateStr.split('-').map(Number);
  const dt = new Date(y, m - 1, d + days);
  return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
}

function enforceBookingDateRules(source = 'main') {
  const todayStr = getLocalTodayStr();
  const tomorrowStr = addDaysStr(todayStr, 1);

  const heroIn  = document.getElementById('hero_check_in');
  const heroOut = document.getElementById('hero_check_out');
  const mainIn  = document.getElementById('check_in');
  const mainOut = document.getElementById('check_out');

  [heroIn, mainIn].forEach(el => { if (el) el.min = todayStr; });

  let activeIn  = (source === 'hero' && heroIn) ? heroIn.value : (mainIn ? mainIn.value : todayStr);
  if (!activeIn || activeIn < todayStr) {
    activeIn = todayStr;
  }

  const minOut = addDaysStr(activeIn, 1);
  [heroOut, mainOut].forEach(el => { if (el) el.min = minOut; });

  let activeOut = (source === 'hero' && heroOut) ? heroOut.value : (mainOut ? mainOut.value : tomorrowStr);
  if (!activeOut || activeOut < minOut) {
    activeOut = minOut;
  }

  if (heroIn)  heroIn.value  = activeIn;
  if (mainIn)  mainIn.value  = activeIn;
  if (heroOut) heroOut.value = activeOut;
  if (mainOut) mainOut.value = activeOut;
}

['hero_check_in', 'hero_check_out'].forEach(id => {
  const el = document.getElementById(id);
  if (el) {
    el.addEventListener('change', () => {
      enforceBookingDateRules('hero');
      checkRooms();
    });
  }
});

['check_in', 'check_out'].forEach(id => {
  const el = document.getElementById(id);
  if (el) {
    el.addEventListener('change', () => {
      enforceBookingDateRules('main');
      checkRooms();
    });
  }
});

document.getElementById('base_guests')?.addEventListener('input', () => {
  const heroG = document.getElementById('hero_guests');
  if (heroG) heroG.value = document.getElementById('base_guests').value;
});
document.getElementById('hero_guests')?.addEventListener('input', () => {
  document.getElementById('base_guests').value = document.getElementById('hero_guests').value;
  recalcTotalGuests();
  checkRooms();
});

// === 3D MOUSE TILT EFFECT ON LOOKBOOK CARDS ===
function init3DLookbookCards() {
  document.querySelectorAll('.lookbook-3d-card').forEach(card => {
    card.addEventListener('mousemove', (e) => {
      const rect = card.getBoundingClientRect();
      const x = e.clientX - rect.left;
      const y = e.clientY - rect.top;
      const centerX = rect.width / 2;
      const centerY = rect.height / 2;

      const rotateX = ((y - centerY) / centerY) * -11;
      const rotateY = ((x - centerX) / centerX) * 11;

      card.style.transform = `rotateX(${rotateX.toFixed(2)}deg) rotateY(${rotateY.toFixed(2)}deg) scale3d(1.03, 1.03, 1.03)`;
      card.style.setProperty('--mx', `${(x / rect.width) * 100}%`);
      card.style.setProperty('--my', `${(y / rect.height) * 100}%`);
    });

    card.addEventListener('mouseleave', () => {
      card.style.transform = 'rotateX(0deg) rotateY(0deg) scale3d(1, 1, 1)';
    });
  });
}

// === 3D TILT INSIDE FULLSCREEN LIGHTBOX MODAL ===
const galleryImgEl = document.getElementById('galleryModalImg');
if (galleryImgEl && galleryImgEl.parentElement) {
  const stage = galleryImgEl.parentElement;
  stage.style.perspective = '1200px';
  galleryImgEl.style.transition = 'transform 0.25s ease-out';
  stage.addEventListener('mousemove', (e) => {
    const r = stage.getBoundingClientRect();
    const rx = (((e.clientY - r.top) - r.height / 2) / (r.height / 2)) * -7;
    const ry = (((e.clientX - r.left) - r.width / 2) / (r.width / 2)) * 7;
    galleryImgEl.style.transform = `rotateX(${rx.toFixed(2)}deg) rotateY(${ry.toFixed(2)}deg) scale(1.03)`;
  });
  stage.addEventListener('mouseleave', () => {
    galleryImgEl.style.transform = 'rotateX(0deg) rotateY(0deg) scale(1)';
  });
}

window.addEventListener('DOMContentLoaded', () => {
  enforceBookingDateRules('main');
  init3DLookbookCards();
});

setInterval(() => {
  const mainIn = document.getElementById('check_in');
  const earliest = getLocalTodayStr();
  if (mainIn && mainIn.min !== earliest) {
    enforceBookingDateRules('main');
    checkRooms();
  }
}, 30000);

// === STRICT BOOKING FORM INPUT RESTRICTIONS ===
(function initBookingFormRestrictions() {
  const refInput    = document.getElementById('booking_payment_ref');
  const refHint     = document.getElementById('bookingRefHint');

  if (refInput) {
    const isValidRef = (val) => /^[0-9]{11,13}$/.test(val) && !/^(\d)\1+$/.test(val);
    refInput.addEventListener('input', function () {
      this.value = this.value.replace(/\D/g, '').slice(0, 13);
      if (refHint && isValidRef(this.value)) refHint.classList.add('hidden');
    });
  }
})();

// === LIVE NOTIFICATION BELL & DROPDOWN (guest_home.php) ===
let bvLatestNotifSignature = '';

function toggleBvNotifDropdown() {
  const dd = document.getElementById('bvNotifDropdown');
  if (!dd) return;
  const willOpen = dd.classList.contains('hidden');
  dd.classList.toggle('hidden');
  if (willOpen && bvLatestNotifSignature) {
    localStorage.setItem('bv_seen_notif_sig', bvLatestNotifSignature);
    const badge = document.getElementById('bvNotifBadge');
    if (badge) badge.classList.add('hidden');
  }
}

document.addEventListener('click', (e) => {
  const wrap = document.getElementById('bvNotifWrapper');
  const dd = document.getElementById('bvNotifDropdown');
  if (wrap && dd && !wrap.contains(e.target)) {
    dd.classList.add('hidden');
  }
});

async function pollGuestNavbarNotifications() {
  try {
    const res = await fetch('/bella_vista/public/realtime_api.php?action=guest_state');
    const data = await res.json();
    if (data.logged_in === false) {
      window.location.href = '/bella_vista/public/index.php';
      return;
    }
    if (!Array.isArray(data.notifications)) return;

    const notifs = data.notifications;
    const badge = document.getElementById('bvNotifBadge');
    const listEl = document.getElementById('bvNotifDropdownList');

    if (notifs.length > 0) {
      bvLatestNotifSignature = `${notifs.length}|${notifs[0].title}|${notifs[0].time}`;
      const seenSig = localStorage.getItem('bv_seen_notif_sig') || '';
      const popupSig = localStorage.getItem('bv_popup_shown_sig') || '';
      const dropdownOpen = listEl && !document.getElementById('bvNotifDropdown').classList.contains('hidden');

      if (popupSig !== bvLatestNotifSignature) {
        localStorage.setItem('bv_popup_shown_sig', bvLatestNotifSignature);
        showCenterPopup(
          notifs[0].title,
          notifs[0].body,
          'guest_dashboard.php#notificationsSection',
          'Track Live Status in Dashboard →'
        );
      }

      if (seenSig !== bvLatestNotifSignature && !dropdownOpen && badge) {
        badge.textContent = notifs.length > 9 ? '9+' : notifs.length;
        badge.classList.remove('hidden');
      } else if (dropdownOpen) {
        localStorage.setItem('bv_seen_notif_sig', bvLatestNotifSignature);
      }
    }

    if (listEl) {
      if (notifs.length === 0) {
        listEl.innerHTML = `<p style="color: var(--text-muted);" class="p-4 text-center">No notifications yet.</p>`;
      } else {
        listEl.innerHTML = notifs.slice(0, 6).map(n => {
          const canLeave = (n.type === 'waitlist_active' || n.type === 'waitlist_available') && n.waitlist_id;
          return `
          <div class="p-3.5 hover:bg-white/5 transition">
            <a href="guest_dashboard.php#notificationsSection" class="block">
              <div class="flex items-center justify-between gap-2">
                <p class="font-bold text-xs truncate">${escapeHtml(n.title)}</p>
                <span style="color: var(--text-muted);" class="text-[10px] shrink-0">${escapeHtml(n.time)}</span>
              </div>
              <p style="color: var(--text-secondary);" class="text-[11px] mt-1 line-clamp-2">${escapeHtml(n.body)}</p>
            </a>
            ${canLeave ? `<button type="button" onclick="cancelRoomWaitlist(${Number(n.room_id) || 0}, ${Number(n.waitlist_id)})" class="mt-2 text-[11px] font-bold uppercase tracking-wider text-rose-500 hover:underline">Leave Waitlist</button>` : ''}
          </div>`;
        }).join('');
      }
    }
  } catch (e) {}
}

pollGuestNavbarNotifications();
setInterval(pollGuestNavbarNotifications, 3500);
</script> 

<!-- Global Center Floating Notification Container -->
<div id="bvLiveCenterModal" class="hidden fixed inset-0 z-[110] items-center justify-center bg-black/70 backdrop-blur-sm p-4">
  <div class="relative w-full max-w-md bg-[#1E0733] text-white border border-[#CA9BF7]/50 rounded-3xl shadow-2xl p-7 text-center space-y-4">
    <div class="w-16 h-16 mx-auto rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg">
      <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
    </div>
    <span id="bvLiveModalTag" class="block text-[10px] uppercase tracking-[0.25em] text-[#CA9BF7] font-bold">New Notification</span>
    <h3 id="bvLiveModalTitle" class="font-serif text-2xl font-bold"></h3>
    <p id="bvLiveModalBody" class="text-xs text-white/85 leading-relaxed"></p>
    <div id="bvLiveModalActions" class="pt-2 flex justify-center gap-2.5"></div>
  </div>
</div>

<script>
function showCenterPopup(title, body, ctaHref = '', ctaLabel = 'Track Live Status in Dashboard →') {
  const modal = document.getElementById('bvLiveCenterModal');
  if (!modal) return;
  document.getElementById('bvLiveModalTitle').textContent = title;
  document.getElementById('bvLiveModalBody').textContent  = body;

  const actions = document.getElementById('bvLiveModalActions');
  actions.innerHTML = ctaHref
    ? `<a href="${ctaHref}" class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-5 py-2.5 rounded-full text-xs uppercase tracking-wider">${ctaLabel}</a>
       <button type="button" onclick="closeCenterPopup()" class="border border-white/25 px-5 py-2.5 rounded-full text-xs font-semibold">Close</button>`
    : `<button type="button" onclick="closeCenterPopup()" class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider">OK</button>`;

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeCenterPopup() {
  const modal = document.getElementById('bvLiveCenterModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}
</script>

<!-- FLOATING DOWNPAYMENT & FEE EMPHASIS MODAL (WITH QR & RECEIPT UPLOAD) -->
<div id="bvDownpaymentEmphasisModal" class="hidden fixed inset-0 z-[115] items-center justify-center bg-black/80 backdrop-blur-md p-4 overflow-y-auto">
  <div class="relative w-full max-w-lg bg-[#1E0733] text-white border-2 border-[#E2BE72] rounded-3xl shadow-2xl p-6 sm:p-7 text-center space-y-4 my-auto max-h-[92vh] overflow-y-auto">
    <button type="button" onclick="closeDownpaymentEmphasisModal()"
            class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs">
      ✕
    </button>

    <span class="block text-[10px] uppercase tracking-[0.28em] text-[#CA9BF7] font-bold">
      Scan QR to Pay Downpayment (<?= (int)($payment['downpayment_percent'] ?? 50) ?>%)
    </span>
    <h3 class="font-serif text-3xl font-bold text-[#E2BE72]">
      Downpayment & Fee Breakdown
    </h3>

    <!-- QR & GCash Account Info -->
    <div class="bg-white/5 border border-white/15 rounded-2xl p-4 space-y-1.5">
      <img src="<?= htmlspecialchars($qr_path) ?>" alt="Official Payment QR"
           class="w-40 h-40 mx-auto rounded-2xl border border-stone-300 bg-white p-2 object-contain shadow-md">
      <p class="text-sm font-bold pt-1"><?= htmlspecialchars($payment['account_name'] ?? 'Bella Vista Hotel & Events') ?></p>
      <p class="text-xs text-white/75">Account / GCash: <strong class="text-white"><?= htmlspecialchars($payment['account_number'] ?? '0917-888-2021') ?></strong></p>
    </div>

    <!-- Breakdown Box -->
    <div class="bg-white/10 border border-[#CA9BF7]/30 rounded-2xl p-4 space-y-2 text-left text-xs">
      <div class="flex justify-between items-center">
        <span class="text-white/75">Selected Suite / Venue:</span>
        <span id="dpModalRoomName" class="font-bold text-white">—</span>
      </div>
      <div class="flex justify-between items-center">
        <span class="text-white/75">Stay Summary:</span>
        <span id="dpModalStayMeta" class="font-semibold text-[#CA9BF7]">2 Pax • 1 Night(s)</span>
      </div>
      <div class="flex justify-between items-center">
        <span class="text-white/75">Total Stay Amount:</span>
        <span id="dpModalTotalFee" class="font-semibold text-white">₱0.00</span>
      </div>
      <div class="border-t border-white/15 pt-2 flex justify-between items-center">
        <span class="font-bold uppercase tracking-wider text-[#E2BE72]">Required Downpayment (<?= (int)($payment['downpayment_percent'] ?? 50) ?>%):</span>
        <span id="dpModalDpFee" class="font-serif text-2xl font-bold text-[#E2BE72]">₱0.00</span>
      </div>
      <div class="flex justify-between items-center text-[11px] text-white/70">
        <span>Remaining Balance (Payable at Check-In):</span>
        <span id="dpModalBalanceFee" class="font-semibold">₱0.00</span>
      </div>
    </div>

    <!-- Payment Reference & Screenshot Inputs -->
    <div id="dpPaymentInputsBox" class="text-left space-y-3 bg-white/5 border border-white/15 rounded-2xl p-4">
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-[#CA9BF7] mb-1">Payment Reference Number *</label>
        <input type="text" name="payment_ref_no" id="booking_payment_ref" form="bvMainBookingForm"
               minlength="11" maxlength="13" inputmode="numeric" pattern="[0-9]{11,13}"
               oninput="this.value = this.value.replace(/\D/g, '').slice(0, 13);"
               onkeypress="return /[0-9]/.test(event.key);"
               title="Enter a valid 11 to 13-digit GCash or Bank reference number"
               placeholder="Enter 11 to 13-digit Ref No."
               class="w-full bg-[#2A103E] border border-white/25 focus:border-[#E2BE72] focus:outline-none rounded-xl px-3.5 py-2.5 text-sm text-white tracking-wider font-medium">
        <p id="bookingRefHint" class="hidden text-[11px] text-rose-400 mt-1">Enter a valid 11 to 13-digit reference number (numbers only).</p>
      </div>

      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-[#CA9BF7] mb-1">Upload GCash Receipt Screenshot *</label>
        <input type="file" name="payment_proof" id="booking_payment_proof" form="bvMainBookingForm"
               accept="image/png, image/jpeg, image/webp"
               class="w-full bg-[#2A103E] border border-white/25 rounded-xl px-3 py-2 text-xs text-white file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-[#CA9BF7] file:text-[#1E0733] hover:file:opacity-90 cursor-pointer">
        <p id="bookingProofHint" class="hidden text-[11px] text-rose-400 mt-1">Please upload your GCash / Bank receipt screenshot.</p>
      </div>
    </div>

    <div id="dpModalActions" class="pt-1 flex flex-col sm:flex-row gap-2.5 justify-center"></div>
  </div>
</div>

<script>

const ROOM_CARD_META = {
  'Room A': {
    cat: 'standard',
    badge: 'ROOM A • STANDARD ROOM',
    rate: '₱3,500',
    photos: ['assets/images/STANDARD ROOM A.jpg', 'assets/images/room a.png', 'assets/images/TERRACE FOR ALL.png'],
    desc: 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Plush bedding, private marble bath & freestanding soaking tub.'
  },
  'Room B': {
    cat: 'standard',
    badge: 'ROOM B • STANDARD ROOM',
    rate: '₱3,500',
    photos: ['assets/images/STANDARD ROOM B.png', 'assets/images/room b.png', 'assets/images/TERRACE FOR ALL.png'],
    desc: 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Boutique lavender interiors & crystal lighting.'
  },
  'Room C': {
    cat: 'standard',
    badge: 'ROOM C • STANDARD ROOM',
    rate: '₱3,500',
    photos: ['assets/images/STANDARD ROOM C.png', 'assets/images/room c.png', 'assets/images/TERRACE FOR ALL.png'],
    desc: 'Standard rate covers 2 guest(s) (+₱1,000/night for 3rd guest). Quiet wing sanctuary with marble soaking bath.'
  },
  'FR1': {
    cat: 'family',
    badge: 'FR1 • FAMILY ROOM',
    rate: '₱6,000',
    photos: ['assets/images/family room A.png', 'assets/images/living room family room.png', 'assets/images/bathroom family room 1.png'],
    desc: 'Up to 5 guests included with no extra person charge. Features private L-shaped lounge & dual-vanity marble bath.'
  },
  'FR2': {
    cat: 'family',
    badge: 'FR2 • FAMILY ROOM',
    rate: '₱6,000',
    photos: ['assets/images/family room B.jpg', 'assets/images/living room family room.png', 'assets/images/bathroom family room 2.png'],
    desc: 'Up to 5 guests included with no extra person charge. Spacious family suite with ambient cove lighting.'
  },
  'FR3': {
    cat: 'family',
    badge: 'FR3 • FAMILY ROOM',
    rate: '₱6,000',
    photos: ['assets/images/family room C.png', 'assets/images/living room family room.png', 'assets/images/bathroom family room 3.png'],
    desc: 'Up to 5 guests included with no extra person charge. Multi-bed family quarters & private living area.'
  },
  'VIP 1': {
    cat: 'vip',
    badge: 'EXCLUSIVE VIP 1 • PRIVATE JACUZZI',
    rate: '₱9,500',
    vip: true,
    photos: ['assets/images/VIP ROOM 1.png', 'assets/images/VIP 1 BATHROOM.png', 'assets/images/VIP 2 BR.png'],
    desc: 'Exclusive flagship velvet-and-brass suite (2 base pax, +₱1,500/night per extra guest). Private hydro-massage Jacuzzi.'
  },
  'VIP 2': {
    cat: 'vip',
    badge: 'EXCLUSIVE VIP 2 • PRIVATE JACUZZI',
    rate: '₱9,500',
    vip: true,
    photos: ['assets/images/VIP 2 ROOM 2.png', 'assets/images/VIP 2 BATHROOM.png', 'assets/images/VIP 2 BR.png'],
    desc: 'Exclusive royal sanctuary (2 base pax, +₱1,500/night per extra guest). Private heated hydro-massage Jacuzzi & mountain view.'
  },
  'Grand Hall': {
    cat: 'event',
    badge: 'GRAND BALLROOM • UP TO 40 PAX',
    rate: '₱15,000',
    photos: ['assets/images/EVENT HALL MAIN PIC.png', 'assets/images/grand hall.png', 'assets/images/event hall.png', 'assets/images/details event hall.png'],
    desc: 'Covers up to 30 persons (+₱500/extra guest up to 40 pax). Crystal chandeliers & marble dance floor.'
  }
};

let selectedPreviewPhotos = ROOM_CARD_META['Room A'].photos;
let selectedPreviewIdx = 0;

function setSelectedPreviewPhoto(idx) {
  if (!selectedPreviewPhotos.length) return;
  selectedPreviewIdx = (idx + selectedPreviewPhotos.length) % selectedPreviewPhotos.length;
  const imgEl = document.getElementById('selected_room_img');
  if (imgEl) imgEl.src = selectedPreviewPhotos[selectedPreviewIdx];

  const dotsEl = document.getElementById('selected_room_dots');
  if (dotsEl) {
    dotsEl.innerHTML = selectedPreviewPhotos.map((_, i) => `
      <button type="button" onclick="setSelectedPreviewPhoto(${i})"
              class="w-2 h-2 rounded-full transition ${i === selectedPreviewIdx ? 'bg-white scale-125' : 'bg-white/40'}"></button>
    `).join('');
  }
}

function stepSelectedPreviewPhoto(delta) {
  setSelectedPreviewPhoto(selectedPreviewIdx + delta);
}

// Track selected room details & update the Selected Room Preview Card
const _origUpdateDue = typeof updateDue === 'function' ? updateDue : null;
updateDue = function (dp, total, meta = null) {
  if (_origUpdateDue) _origUpdateDue(dp, total, meta);

  const checkedRadio = document.querySelector('input[name="room_id"]:checked');
  let roomTitle = meta?.room_code ? `${meta.room_code} (${meta.room_type})` : 'Selected Room';
  if (checkedRadio && !meta?.room_code) {
    const titleSpan = checkedRadio.closest('label')?.querySelector('div > div > span:first-child > span:first-child');
    if (titleSpan) roomTitle = titleSpan.textContent.trim();
  }

  const code = meta?.room_code || roomTitle.split(' (')[0].trim();
  const cardInfo = ROOM_CARD_META[code] || ROOM_CARD_META['Room A'];
  const catSpec = (typeof ROOM_CATALOG !== 'undefined' && ROOM_CATALOG[cardInfo.cat]) ? ROOM_CATALOG[cardInfo.cat] : null;

  selectedPreviewPhotos = cardInfo.photos || ['assets/images/STANDARD ROOM A.jpg'];
  setSelectedPreviewPhoto(0);

  const titleEl     = document.getElementById('selected_room_title');
  const subEl       = document.getElementById('selected_room_sub');
  const badgeEl     = document.getElementById('selected_room_badge');
  const rateEl      = document.getElementById('selected_room_rate');
  const pricePillEl = document.getElementById('selected_room_price_pill');
  const descEl      = document.getElementById('selected_room_desc');
  const beddingEl   = document.getElementById('selected_room_bedding');
  const featuresEl  = document.getElementById('selected_room_features');
  const expandBtn   = document.getElementById('selected_room_expand_btn');
  const viewMoreBtn = document.getElementById('selected_room_view_more_btn');
  const ratingBtn   = document.getElementById('selected_room_rating_btn');

  if (titleEl) titleEl.textContent = roomTitle;
  if (badgeEl) {
    badgeEl.textContent = cardInfo.badge;
    badgeEl.className = cardInfo.vip
      ? 'absolute top-4 left-4 bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#C5A059] text-[#1E0733] text-[10px] font-extrabold uppercase tracking-widest px-3.5 py-1.5 rounded-full shadow-lg'
      : 'absolute top-4 left-4 bg-[#1E0733]/85 text-[#CA9BF7] text-[10px] font-extrabold uppercase tracking-widest px-3.5 py-1.5 rounded-full backdrop-blur-md';
  }
  if (rateEl) rateEl.textContent = meta?.base_rate ? `₱${Number(meta.base_rate).toLocaleString()}` : cardInfo.rate;
  if (pricePillEl) {
    pricePillEl.className = cardInfo.vip
      ? 'inline-flex items-baseline gap-1.5 px-3.5 py-1.5 rounded-2xl bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#C5A059] text-[#1E0733] shadow-sm'
      : 'inline-flex items-baseline gap-1.5 px-3.5 py-1.5 rounded-2xl bg-[#66315D] text-white dark:bg-[#CA9BF7] dark:text-[#1E0733] shadow-sm';
  }
  if (descEl) descEl.textContent = cardInfo.desc;
  if (subEl && meta) {
    subEl.textContent = `${meta.nights} night(s) • Capacity: up to ${meta.max_capacity} pax`;
  }
  if (catSpec) {
    if (beddingEl)  beddingEl.innerHTML  = catSpec.bedding.slice(0, 3).map(i => `<li>${i}</li>`).join('');
    if (featuresEl) featuresEl.innerHTML = catSpec.features.slice(0, 3).map(i => `<li>${i}</li>`).join('');
  }
  if (expandBtn)   expandBtn.onclick   = () => openRoomDetailsModal(cardInfo.cat, false, code);
  if (viewMoreBtn) viewMoreBtn.onclick = () => openRoomDetailsModal(cardInfo.cat, false, code);
  if (ratingBtn) {
    ratingBtn.onclick = () => openRoomDetailsModal(cardInfo.cat, true, code);
    const revInfo = (typeof reviewsCache !== 'undefined' && reviewsCache[code]) ? reviewsCache[code] : null;
    ratingBtn.innerHTML = (revInfo && revInfo.review_count > 0)
      ? `<span>★ ${revInfo.avg_rating.toFixed(1)} (${revInfo.review_count} ${revInfo.review_count === 1 ? 'Review' : 'Reviews'})</span>`
      : `<span>★ View Guest Reviews</span>`;
  }

  currentSelectedRoomMeta = {
    name: roomTitle,
    dp: Number(dp) || 0,
    total: Number(total) || 0,
    stayMeta: meta ? `${meta.num_guests} Pax • ${meta.nights} Night(s)` : `${document.getElementById('num_guests')?.value || 2} Pax`
  };
};

function openDownpaymentEmphasisModal(isSubmitting = false) {
  const modal = document.getElementById('bvDownpaymentEmphasisModal');
  if (!modal) {
    alert('Payment modal not found. Please refresh the page.');
    return;
  }

  const { name, dp, total, stayMeta } = currentSelectedRoomMeta;
  const bal = Math.max(0, total - dp);

  document.getElementById('dpModalRoomName').textContent   = name;
  document.getElementById('dpModalStayMeta').textContent   = stayMeta || '2 Pax • 1 Night(s)';
  document.getElementById('dpModalTotalFee').textContent   = '₱' + total.toLocaleString(undefined, { minimumFractionDigits: 2 });
  document.getElementById('dpModalDpFee').textContent      = '₱' + dp.toLocaleString(undefined, { minimumFractionDigits: 2 });
  document.getElementById('dpModalBalanceFee').textContent = '₱' + bal.toLocaleString(undefined, { minimumFractionDigits: 2 });

  const inputsBox = document.getElementById('dpPaymentInputsBox');
  if (inputsBox) inputsBox.classList.toggle('hidden', !isSubmitting);

  const actions = document.getElementById('dpModalActions');
  actions.innerHTML = isSubmitting
    ? `<button type="button" onclick="confirmDownpaymentAndSubmit()"
               class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-6 py-3 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
         I Paid ₱${dp.toLocaleString()} • Complete Booking →
       </button>
       <button type="button" onclick="closeDownpaymentEmphasisModal()"
               class="border border-white/25 px-5 py-3 rounded-full text-xs font-semibold hover:bg-white/10 transition">
         Go Back
       </button>`
    : `<button type="button" onclick="closeDownpaymentEmphasisModal()"
               class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg">
         Understood
       </button>`;

  modal.classList.remove('hidden');
  modal.classList.add('flex');
  modal.style.display = 'flex';
}

function closeDownpaymentEmphasisModal() {
  const modal = document.getElementById('bvDownpaymentEmphasisModal');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
  modal.style.display = 'none';
}

async function confirmDownpaymentAndSubmit() {
  const refInput   = document.getElementById('booking_payment_ref');
  const refHint    = document.getElementById('bookingRefHint');
  const proofInput = document.getElementById('booking_payment_proof');
  const proofHint  = document.getElementById('bookingProofHint');

  const refVal = (refInput?.value || '').trim();
  const validRef = /^[0-9]{11,13}$/.test(refVal) && !/^(\d)\1+$/.test(refVal);

  if (!validRef) {
    if (refHint) refHint.classList.remove('hidden');
    refInput?.focus();
    return;
  }
  if (refHint) refHint.classList.add('hidden');

  if (!proofInput || !proofInput.files || proofInput.files.length === 0) {
    if (proofHint) proofHint.classList.remove('hidden');
    proofInput?.focus();
    return;
  }
  if (proofHint) proofHint.classList.add('hidden');

dpEmphasisConfirmed = true;

const form = document.querySelector('form[action="submit_booking.php"]');
  if (!form) return;

  // I-bundle lahat ng form inputs + Reference Number + Receipt File sa FormData
  const fd = new FormData(form);
  fd.set('payment_ref_no', refVal);
  fd.set('payment_proof', proofInput.files[0]);

  const submitBtn = document.querySelector('#dpModalActions button:first-child');
  if (submitBtn) {
    submitBtn.disabled = true;
    submitBtn.textContent = 'Submitting Reservation...';
  }

  try {
    const res = await fetch('submit_booking.php', {
      method: 'POST',
      body: fd
    });
    if (!res.ok) {
      throw new Error('Server returned status ' + res.status);
    }
    window.location.href = res.url || 'guest_dashboard.php';
  } catch (err) {
    closeDownpaymentEmphasisModal();
    showCenterPopup('Submission Error', 'Unable to submit booking right now. Please try again.');
  }
}

function handleConfirmAndViewDownpayment() {
  const roomRadio  = document.querySelector('input[name="room_id"]:checked');
  const termsCb    = document.getElementById('accept_terms_cb');

  // 1. Check kung may napiling Room
  if (!roomRadio) {
    showCenterPopup('Select a Room First', 'Please choose an available room or venue in Step 2 before confirming your reservation.');
    document.getElementById('room_results')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return;
  }

  // 2. Check Terms & Conditions checkbox
  if (termsCb && !termsCb.checked) {
    showCenterPopup('Terms & Conditions Required', 'Please check the box agreeing to the 5 Terms & Conditions before proceeding.');
    termsCb.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return;
  }

  // 3. Siguraduhing may presyo ang selected room bago buksan ang QR modal
  if (!currentSelectedRoomMeta || !currentSelectedRoomMeta.dp) {
    const labelText = roomRadio.closest('label')?.innerText || '';
    const dpMatch = labelText.match(/Required Downpayment.*?₱([\d,]+)/i);
    const totalMatch = labelText.match(/₱([\d,]+)/);
    currentSelectedRoomMeta = {
      name: document.getElementById('selected_room_title')?.textContent || 'Selected Room',
      dp: dpMatch ? Number(dpMatch[1].replace(/,/g, '')) : 0,
      total: totalMatch ? Number(totalMatch[1].replace(/,/g, '')) : 0,
      stayMeta: document.getElementById('total_guests_badge')?.textContent || 'Selected Stay'
    };
  }

  openDownpaymentEmphasisModal(true);
}

// Fallback kapag nag-Enter sa form
document.querySelector('form[action="submit_booking.php"]')?.addEventListener('submit', function (e) {
  if (e.defaultPrevented) return;
  if (!dpEmphasisConfirmed) {
    e.preventDefault();
    handleConfirmAndViewDownpayment();
  }
});
</script>

</body>
</html>