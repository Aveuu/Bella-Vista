<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!empty($_SESSION['guest_email'])) {
    header("Location: /bella_vista/public/guest_home.php");
    exit;
}
require '../config/db.php';
require_once '../config/vault_helper.php';

$today_date    = date('Y-m-d');
$max_adult_dob = date('Y-m-d', strtotime('-18 years'));
$min_valid_dob = date('Y-m-d', strtotime('-120 years'));

$auth_error = '';
$auth_mode  = 'login';
$open_modal = (($_GET['auth'] ?? '') === 'required');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['auth_action'])) {
    $auth_mode  = $_POST['auth_action'];
    $open_modal = true;

    if ($auth_mode === 'register') {
        $first_name     = trim($_POST['first_name'] ?? '');
        $middle_initial = strtoupper(trim(rtrim($_POST['middle_initial'] ?? '', '.')));
        $last_name      = trim($_POST['last_name'] ?? '');
        $suffix         = trim($_POST['suffix'] ?? '');
        $birthday       = trim($_POST['birthday'] ?? '');
        $phone          = preg_replace('/\D/', '', $_POST['phone'] ?? '');
        $email          = strtolower(trim($_POST['email'] ?? ''));
        $password       = $_POST['password'] ?? '';
        $confirm        = $_POST['confirm_password'] ?? '';

        $full_name = trim(implode(' ', array_filter([
            $first_name,
            $middle_initial !== '' ? $middle_initial . '.' : '',
            $last_name,
            $suffix
        ])));

        $dobObj = DateTime::createFromFormat('Y-m-d', $birthday);
        $isValidDob = $dobObj && $dobObj->format('Y-m-d') === $birthday;
        $age = $isValidDob ? $dobObj->diff(new DateTime('today'))->y : 0;

        if ($first_name === '' || $last_name === '' || $birthday === '' || $phone === '' || $email === '' || $password === '') {
            $auth_error = "Please fill in all required fields (First Name, Surname, Birthday, Phone Number, Email, Password).";
        } elseif (!preg_match("/^[A-Za-z\s.\-']+$/", $first_name) || strlen($first_name) < 2 || !preg_match("/^[A-Za-z\s.\-']+$/", $last_name) || strlen($last_name) < 2) {
            $auth_error = "First Name and Surname must contain letters only.";
        } elseif ($middle_initial !== '' && !preg_match("/^[A-Za-z]{1,4}$/", $middle_initial)) {
            $auth_error = "Middle Initial must be letters only (e.g. A or M).";
        } elseif (!$isValidDob || $birthday > $today_date || $birthday < $min_valid_dob) {
            $auth_error = "Please select a valid date of birth.";
        } elseif ($birthday > $max_adult_dob || $age < 18) {
            $auth_error = "You must be at least 18 years old to register.";
        } elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
            $auth_error = "Mobile number must be 11 digits starting with 09 (e.g. 09171234567).";
        } elseif (
            !str_contains($email, '@') ||
            !str_contains(substr($email, strpos($email, '@') + 1), '.') ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/', $email)
        ) {
            $auth_error = "Email Address must contain both '@' and '.' (e.g. juandelacruz@gmail.com).";
        } elseif (str_ends_with($email, '@bellavista.com')) {
            $auth_error = "Reserved domain: @bellavista.com is for staff accounts only.";
        } elseif (strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $auth_error = "Password must be at least 8 characters and include an uppercase letter, a lowercase letter, and a number.";
        } elseif ($password !== $confirm) {
            $auth_error = "Passwords do not match.";
        } elseif (!str_starts_with($_POST['id_verified_token'] ?? '', 'VERIFIED_')) {
            $auth_error = "Valid ID verification failed. Please upload clear Front & Back ID photos showing your face, full name, and birthday.";
        } elseif (
            empty($_FILES['id_front']['name']) || $_FILES['id_front']['error'] !== UPLOAD_ERR_OK ||
            empty($_FILES['id_back']['name'])  || $_FILES['id_back']['error'] !== UPLOAD_ERR_OK
        ) {
            $auth_error = "Both Valid ID (Front) and Valid ID (Back) photos are required.";
        } else {
            $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
            $check->execute([$email]);

            if ($check->fetch()) {
                $auth_error = "That email is already registered. Please switch to the Login tab.";
            } else {
                $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $frontMime = $finfo->file($_FILES['id_front']['tmp_name']);
                $backMime  = $finfo->file($_FILES['id_back']['tmp_name']);

                if (!isset($allowedMimes[$frontMime]) || !isset($allowedMimes[$backMime])) {
                    $auth_error = "ID Front and ID Back must be valid JPG, PNG, or WEBP images.";
                } else {
                    $uploadDir = __DIR__ . '/../uploads/guest_ids/';
                    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

                    $frontFn = 'id_front_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$frontMime];
                    $backFn  = 'id_back_'  . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$backMime];

                    if (
                        move_uploaded_file($_FILES['id_front']['tmp_name'], $uploadDir . $frontFn) &&
                        move_uploaded_file($_FILES['id_back']['tmp_name'],  $uploadDir . $backFn)
                    ) {
                        $frontPath = 'uploads/guest_ids/' . $frontFn;
                        $backPath  = 'uploads/guest_ids/' . $backFn;

                        $hash     = password_hash($password, PASSWORD_DEFAULT);
                        $vaultEnc = bvEncryptVaultPassword($password);

                        $guestId = createRoleUser($pdo, 'guest', [
                            'first_name' => $first_name,
                            'middle_initial' => $middle_initial ?: null,
                            'last_name' => $last_name,
                            'suffix' => $suffix ?: null,
                            'full_name' => $full_name,
                            'birthday' => $birthday,
                            'phone' => $phone,
                            'email' => $email,
                            'password' => $hash,
                            'password_vault' => $vaultEnc,
                            'id_front_path' => $frontPath,
                            'id_back_path' => $backPath,
                            'id_verified_at' => date('Y-m-d H:i:s')
                        ]);

                        $_SESSION['guest_id']    = $guestId;
                        $_SESSION['guest_name']  = $full_name;
                        $_SESSION['guest_email'] = $email;

                        header("Location: guest_home.php" . (($_POST['after_login'] ?? '') === 'booking' ? '#booking' : ''));
                        exit;
                    } else {
                        $auth_error = "Failed to save uploaded ID files. Please try again.";
                    }
                }
            }
        }
    } else {
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if (!$email || !$password) {
            $auth_error = "Please enter both your email and password.";
        } else {
            $stmt = $pdo->prepare("SELECT user_id, full_name, email, password, password_vault FROM users WHERE email = ? AND role = 'guest' LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                // Auto-sync sa Password Vault kapag nag-login ang lumang account!
                if (empty($user['password_vault'])) {
                    updateRoleUser($pdo, (int)$user['user_id'], [
                        'password_vault' => bvEncryptVaultPassword($password)
                    ]);
                }

                $_SESSION['guest_id']    = $user['user_id'];
                $_SESSION['guest_name']  = $user['full_name'];
                $_SESSION['guest_email'] = $user['email'];

                header("Location: guest_home.php" . (($_POST['after_login'] ?? '') === 'booking' ? '#booking' : ''));
                exit;
            } else {
                $auth_error = "Invalid email or password. If you don't have an account yet, click Register Account.";
            }
        }
    }
}

$payment = $pdo->query("SELECT * FROM payment_settings WHERE setting_id = 1")->fetch();
$qr_path = (!empty($payment['qr_image_path']) && file_exists('../' . $payment['qr_image_path']))
    ? '../' . $payment['qr_image_path']
    : 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' . urlencode('BELLA-VISTA-HOTEL|' . ($payment['account_number'] ?? '0917-888-2021'));

date_default_timezone_set('Asia/Manila');
$is_after_checkin = ((int)date('G') >= 14); // 14 = 2:00 PM
$min_checkin      = $is_after_checkin ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
$min_checkout     = date('Y-m-d', strtotime($min_checkin . ' +1 day'));

$prefill_checkin  = (!empty($_GET['check_in']) && $_GET['check_in'] >= $min_checkin) ? $_GET['check_in'] : $min_checkin;
$prefill_checkout = (!empty($_GET['check_out']) && $_GET['check_out'] > $prefill_checkin) ? $_GET['check_out'] : date('Y-m-d', strtotime($prefill_checkin . ' +1 day'));
$prefill_room_id  = (int)($_GET['room_id'] ?? 0);
$booked_ref = $_GET['booked'] ?? null;
$error_msg  = $_GET['error'] ?? null;
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Bella Vista Hotel & Events Place | Luxury Sanctuary & Grand Events</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-primary: #FAF7F9;
      --bg-secondary: #F3EBF1;
      --bg-card: #FFFFFF;
      --bg-glass: rgba(255, 255, 255, 0.88);
      --text-primary: #261C24;
      --text-secondary: #5E5258;
      --text-muted: #8E8385;
      --accent-primary: #66315D;
      --accent-secondary: #7C96BF;
      --accent-soft: #D2B2D9;
      --accent-blush: #F3D1DF;
      --accent-gold: #C5A059;
      --border-subtle: rgba(142, 131, 133, 0.24);
      --nav-bg: rgba(30, 7, 51, 0.88);
    }

    [data-theme="dark"] {
      --bg-primary: #1E0733;
      --bg-secondary: #2B0D44;
      --bg-card: #2A103E;
      --bg-glass: rgba(30, 7, 51, 0.86);
      --text-primary: #F8F2FC;
      --text-secondary: #DECBE9;
      --text-muted: #B69AC9;
      --accent-primary: #CA9BF7;
      --accent-secondary: #66315D;
      --accent-soft: #4D1C35;
      --accent-blush: #66315D;
      --accent-gold: #E2BE72;
      --border-subtle: rgba(202, 155, 247, 0.22);
      --nav-bg: rgba(20, 4, 36, 0.94);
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

    @keyframes kenBurnsSlow {
      0% { transform: scale(1) translate3d(0, 0, 0); }
      50% { transform: scale(1.09) translate3d(-1.5%, -1%, 0); }
      100% { transform: scale(1) translate3d(0, 0, 0); }
    }
    .hero-slide {
      position: absolute;
      inset: 0;
      opacity: 0;
      transition: opacity 1.5s ease-in-out;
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
      transition: transform 0.4s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.4s ease, background-color 0.35s ease;
    }
    .luxury-card:hover {
      transform: translateY(-5px);
      box-shadow: 0 22px 45px -15px rgba(30, 7, 51, 0.18);
    }
    .gold-divider {
      height: 1px;
      background: linear-gradient(90deg, transparent, var(--accent-gold), transparent);
    }
    .gold-hairline {
      height: 1px;
      background: linear-gradient(90deg, transparent, rgba(197, 160, 89, 0.75), transparent);
    }
    .vip-gold-card {
      border: 1px solid rgba(197, 160, 89, 0.55);
      box-shadow: 0 20px 45px -18px rgba(197, 160, 89, 0.25);
    }

    .reveal-up {
      opacity: 0;
      transform: translateY(24px);
      transition: opacity 0.8s ease-out, transform 0.8s ease-out;
    }
    .reveal-up.visible {
      opacity: 1;
      transform: translateY(0);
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

<!-- Top Luxury Glass Navigation -->
<nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-white/10">
 <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 h-24 flex items-center justify-between">
    <a href="index.php" class="flex items-center gap-4 group">
      <div class="w-16 h-16 rounded-full border-2 border-[#C5A059]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#C5A059]/25 transition shrink-0">
        <img src="assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
      </div>
      <div>
        <span class="font-serif text-2xl sm:text-3xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
        <span class="text-[11px] uppercase tracking-[0.28em] text-[#C5A059] mt-1 block">Hotel & Events Place</span>
      </div>
    </a>

    <div class="hidden lg:flex items-center gap-7 text-[11px] uppercase tracking-[0.18em] font-semibold text-white/90">
      <a href="#about" class="hover:text-[#CA9BF7] transition">About & History</a>
      <a href="#accommodations" class="hover:text-[#CA9BF7] transition">Suites & Rooms</a>
      <a href="#venues" class="hover:text-[#CA9BF7] transition">Grand Hall & Pool</a>
      <a href="#gallery" class="hover:text-[#CA9BF7] transition">Lookbook</a>
      <a href="#booking" class="hover:text-[#CA9BF7] transition">Reserve Now</a>
    </div>

    <div class="flex items-center gap-3 text-sm font-medium">
      <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
              title="Switch Light / Dark Mode"
              class="px-4 py-2 rounded-full border border-white/25 bg-white/10 hover:bg-white/20 text-xs uppercase tracking-wider font-semibold flex items-center gap-2 transition">
        <svg id="themeIcon" class="w-4 h-4 text-[#E2BE72]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/>
        </svg>
        <span id="themeLabel" class="hidden sm:inline">Dark</span>
      </button>

      <button type="button" onclick="openGuestModal('')"
              class="bg-[#CA9BF7] text-[#1E0733] hover:bg-white px-5 py-2.5 rounded-full transition text-xs font-bold uppercase tracking-wider shadow-md">
        Guest Sign In
      </button>
    </div>
  </div>
</nav>

<?php if ($booked_ref || $error_msg): ?>
  <div id="bvCenterNotifModal" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4 animate-fadeIn">
    <div class="relative w-full max-w-md rounded-3xl overflow-hidden shadow-2xl border <?= $booked_ref ? 'border-[#CA9BF7]/50 bg-[#1E0733] text-white' : 'border-rose-400/50 bg-rose-950 text-white' ?> p-7 text-center space-y-4">
      <button type="button" onclick="document.getElementById('bvCenterNotifModal').remove()"
              class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs transition">
        ✕
      </button>

      <?php if ($booked_ref): ?>
        <div class="w-14 h-14 mx-auto rounded-full bg-[#CA9BF7]/20 border border-[#CA9BF7] flex items-center justify-center text-2xl text-[#CA9BF7]">
          ✓
        </div>
        <span class="block text-[10px] uppercase tracking-[0.28em] text-[#E2BE72] font-bold">Reservation Submitted</span>
        <h3 class="font-serif text-2xl font-bold leading-snug">
          Your Booking Reference is <span class="underline text-[#CA9BF7] block mt-1"><?= htmlspecialchars($booked_ref) ?></span>
        </h3>
        <p class="text-xs text-white/85 leading-relaxed">
          Our management team is verifying your downpayment reference. Check-in: 2:00 PM • Check-out: 12:00 NN.
        </p>
        <div class="pt-2 flex flex-col sm:flex-row gap-2.5 justify-center">
          <a href="/bella_vista/public/guest_dashboard.php"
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
        <span class="block text-[10px] uppercase tracking-[0.28em] text-rose-300 font-bold">Notice</span>
        <p class="text-sm font-semibold leading-relaxed"><?= htmlspecialchars($error_msg) ?></p>
        <button type="button" onclick="document.getElementById('bvCenterNotifModal').remove()"
                class="bg-white text-rose-950 font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider hover:bg-rose-100 transition">
          Got It
        </button>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<!-- FULL-BLEED CINEMATIC HERO SHOWCASE -->
<header class="relative min-h-[86vh] flex flex-col justify-between overflow-hidden bg-[#1E0733] text-white">
  <div id="heroSlideshow" class="absolute inset-0">
    <div class="hero-slide active"><img src="assets/images/EVENT HALL POOL.png" alt="Bella Vista Rooftop Infinity Pool"></div>
    <div class="hero-slide"><img src="assets/images/EVENT HALL MAIN PIC.png" alt="Bella Vista Grand Event Hall"></div>
    <div class="hero-slide"><img src="assets/images/VIP ROOM 1.png" alt="Bella Vista VIP Suite"></div>
    <div class="hero-slide"><img src="assets/images/TERRACE FOR ALL.png" alt="Bella Vista Sunset Terrace Lounge"></div>
    <div class="absolute inset-0 bg-gradient-to-b from-[#1E0733]/75 via-[#1E0733]/40 to-[#1E0733]/95"></div>
  </div>

  <div class="relative z-10 max-w-[1440px] mx-auto w-full px-6 pt-8 flex flex-wrap items-center justify-between gap-4 text-xs tracking-[0.22em] uppercase text-white/80">
    <span class="flex items-center gap-2">
      <span class="w-2 h-2 rounded-full bg-[#CA9BF7] animate-pulse"></span>
      Est. 2021 • Mountain Foothills Boutique Sanctuary
    </span>
    <span id="heroCaption" class="text-[#E2BE72] font-semibold">01 / Rooftop Infinity Pool & Sky Lounge</span>
  </div>

  <div class="relative z-10 max-w-5xl mx-auto px-6 text-center my-auto py-12">
    <p class="uppercase tracking-[0.35em] text-xs md:text-sm text-[#CA9BF7] font-semibold mb-4">
      An Extraordinary World of Luxury & Serenity
    </p>
    <h1 class="text-5xl md:text-7xl font-bold leading-[1.08] tracking-tight text-white drop-shadow-sm">
      Where Mountain Tranquility Meets Royal Elegance
    </h1>
    <p class="mt-6 text-base md:text-lg text-white/85 max-w-2xl mx-auto font-light leading-relaxed">
      Experience lavender-and-gold boutique suites, a private rooftop infinity pool, and a chandelier-lit grand ballroom designed for unforgettable escapes.
    </p>
    <div class="mt-9 flex flex-wrap justify-center gap-4">
      <a href="#booking"
         class="bg-[#CA9BF7] text-[#1E0733] font-bold px-8 py-4 rounded-full shadow-xl hover:bg-white transition text-xs uppercase tracking-[0.2em]">
        Reserve Your Stay
      </a>
      <a href="#about"
         class="backdrop-blur-md bg-white/10 border border-white/30 text-white px-8 py-4 rounded-full hover:bg-white/20 transition text-xs uppercase tracking-[0.2em] font-semibold">
        Discover Our Heritage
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

    <div class="backdrop-blur-xl bg-[#1E0733]/80 border border-[#CA9BF7]/30 rounded-3xl p-4 sm:p-5 shadow-2xl grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
      <div>
        <label class="block text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold mb-1">Check-In</label>
        <input type="date" id="hero_check_in" min="<?= $min_checkin ?>" value="<?= htmlspecialchars($prefill_checkin) ?>"
               onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-[#CA9BF7]">
      </div>
      <div>
        <label class="block text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold mb-1">Check-Out</label>
        <input type="date" id="hero_check_out" min="<?= $min_checkout ?>" value="<?= htmlspecialchars($prefill_checkout) ?>"
               onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-[#CA9BF7]">
      </div>
      <div>
        <label class="block text-[10px] uppercase tracking-[0.2em] text-[#CA9BF7] font-bold mb-1">Guests</label>
        <input type="number" id="hero_guests" min="1" max="40" value="2"
               onchange="syncBookingBar()"
               class="w-full bg-white/10 border border-white/20 rounded-xl px-3.5 py-2.5 text-sm text-white focus:outline-none focus:border-[#CA9BF7]">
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

<!-- SUITES & ROOMS SHOWCASE -->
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
      'badge' => 'VIP 1 • PRIVATE JACUZZI',
      'sub'  => '1 night(s) • Capacity: up to 4 pax',
      'price' => '₱9,500',
      'dp'   => 'Required Downpayment (50%): ₱4,750',
      'desc' => 'Flagship velvet-and-brass suite with private illuminated hydro-massage Jacuzzi and panoramic arched windows.',
      'img'  => 'assets/images/VIP ROOM 1.png',
      'vip'  => true
    ],
    [
      'code' => 'VIP 2',
      'name' => 'VIP 2 (VIP Jacuzzi Suite)',
      'cat'  => 'vip',
      'badge' => 'VIP 2 • PRIVATE JACUZZI',
      'sub'  => '1 night(s) • Capacity: up to 4 pax',
      'price' => '₱9,500',
      'dp'   => 'Required Downpayment (50%): ₱4,750',
      'desc' => 'Royal sanctuary with private heated hydro-massage Jacuzzi, sitting parlor & mountain foothills views.',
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
            <div class="absolute top-4 left-4 <?= $s['vip'] ? 'bg-gradient-to-r from-[#C5A059] to-[#E2BE72] text-[#1E0733]' : 'bg-[#1E0733]/85 text-[#CA9BF7]' ?> text-[10px] font-bold uppercase tracking-widest px-3.5 py-1.5 rounded-full">
              <?= htmlspecialchars($s['badge']) ?>
            </div>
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
            <div class="flex items-center justify-between gap-2">
              <p style="color: <?= $s['vip'] ? 'var(--accent-gold)' : 'var(--accent-primary)' ?>;" class="text-2xl font-bold">
                <?= $s['price'] ?> <span class="text-xs font-normal opacity-75">/ night</span>
              </p>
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

<!-- ROOFTOP INFINITY POOL & TERRACE -->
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
          <img src="assets/images/EVENT HALL POOL.png" alt="Rooftop Infinity Pool" class="w-full h-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Skyline Deck</span>
          <h3 class="text-2xl font-bold mt-1">Rooftop Infinity Pool</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2 leading-relaxed">
            Heated edge-to-edge horizon pool with private cabanas, sun loungers, and panoramic mountain-and-city views.
          </p>
        </div>
      </div>

      <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
           class="lookbook-3d-card border rounded-3xl overflow-hidden shadow-xl group">
        <div class="relative h-72 overflow-hidden">
          <img src="assets/images/TERRACE FOR ALL.png" alt="Pergola Sky Terrace" class="w-full h-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Open-Air Sanctuary</span>
          <h3 class="text-2xl font-bold mt-1">Twilight Pergola Lounge</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2 leading-relaxed">
            Al-fresco dining and cocktail terrace illuminated by fairy lights, blooming hydrangeas, and evening breezes.
          </p>
        </div>
      </div>

      <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
           class="lookbook-3d-card border rounded-3xl overflow-hidden shadow-xl group">
        <div class="relative h-72 overflow-hidden">
          <img src="assets/images/TERRACE FOR ALL DIN.png" alt="Evening Terrace Deck" class="w-full h-full object-cover">
          <div class="absolute inset-0 bg-gradient-to-t from-[#1E0733]/80 via-transparent to-transparent"></div>
          <div class="lookbook-sheen"></div>
        </div>
        <div class="p-6 lookbook-3d-label">
          <span class="text-[10px] font-bold uppercase tracking-widest text-[#C5A059]">Private Gatherings</span>
          <h3 class="text-2xl font-bold mt-1">Evening Sunset Deck</h3>
          <p style="color: var(--text-secondary);" class="text-xs mt-2 leading-relaxed">
            Intimate sunken lounge seating ideal for sunset drinks, acoustic nights, and stargazing.
          </p>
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
      <span class="text-[10px] uppercase tracking-[0.28em] text-[#CA9BF7] font-bold">Direct Reservation</span>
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
            <input type="number" id="additional_guests" name="additional_guests" min="0" max="20" value="0"
                   oninput="onGuestTyping()"
                   onblur="finalizeGuestInput()"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-3.5 py-2.5 text-sm">
            <span id="total_guests_badge" class="block text-[11px] font-bold mt-1" style="color: var(--accent-primary);">
              Total: 2 Pax
            </span>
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
          <p style="color: var(--text-muted);" class="text-sm col-span-2">Click "Check Availability" to load open rooms and exact pricing.</p>
        </div>
      </div>

      <!-- SELECTED ROOM PREVIEW CARD -->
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
      </div>

      <!-- FORMAL TERMS & CONDITIONS + ACTION BAR (MATCHING guest_home.php) -->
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

          <button type="button" onclick="openGuestModal('booking')"
                  class="w-full md:w-auto bg-gradient-to-r from-[#66315D] to-[#4D1C35] hover:opacity-95 text-white font-bold text-xs sm:text-sm uppercase tracking-[0.2em] px-8 py-4 rounded-2xl shadow-lg transition cursor-pointer">
            Sign In or Register Account to Book →
          </button>
        </div>
      </div>
    </form>
  </div>
</section>

<!-- LUXURY FOOTER -->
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
      <p class="text-[10px] uppercase tracking-[0.24em] text-[#CA9BF7] font-bold">Explore</p>
      <ul class="space-y-1.5 text-white/70">
        <li><a href="#about" class="hover:text-[#CA9BF7]">Our Story</a></li>
        <li><a href="#accommodations" class="hover:text-[#CA9BF7]">Suites & Rooms</a></li>
        <li><a href="#venues" class="hover:text-[#CA9BF7]">Grand Hall & Pool</a></li>
        <li><a href="#gallery" class="hover:text-[#CA9BF7]">Lookbook</a></li>
        <li><a href="#booking" class="hover:text-[#CA9BF7]">Reserve Now</a></li>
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
<div id="roomDetailsModal" class="hidden fixed inset-0 z-[75] bg-black/80 backdrop-blur-md items-center justify-center p-4 overflow-y-auto">
  <div style="background-color: var(--bg-card); color: var(--text-primary); border-color: var(--border-subtle);"
       class="relative w-full max-w-3xl rounded-3xl border shadow-2xl overflow-hidden my-auto">

    <button type="button" onclick="closeRoomDetailsModal()"
            class="absolute top-4 right-4 z-20 w-9 h-9 rounded-full bg-black/65 hover:bg-black text-white flex items-center justify-center text-sm transition">
      ✕
    </button>

    <div class="relative h-72 sm:h-80 bg-[#1E0733] overflow-hidden">
      <img id="rdmHeroImg" src="" alt="Suite Preview" class="w-full h-full object-cover transition-all duration-500">
      <div class="absolute inset-0 bg-gradient-to-t from-black/50 via-transparent to-transparent"></div>

      <button type="button" onclick="stepRoomDetailsPhoto(-1)" aria-label="Previous photo"
              class="absolute left-3 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-black/70 hover:bg-black text-white text-2xl leading-none font-bold flex items-center justify-center shadow-lg">&lt;</button>
      <button type="button" onclick="stepRoomDetailsPhoto(1)" aria-label="Next photo"
              class="absolute right-3 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-black/70 hover:bg-black text-white text-2xl leading-none font-bold flex items-center justify-center shadow-lg">&gt;</button>

      <div class="absolute bottom-4 left-1/2 -translate-x-1/2 flex items-center gap-1.5 bg-black/75 backdrop-blur-md px-4 py-2 rounded-full text-white">
        <div id="rdmDots" class="flex items-center gap-1.5"></div>
      </div>
    </div>

    <div class="p-6 sm:p-8 max-h-[62vh] overflow-y-auto space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <span id="rdmTagline" style="color: var(--accent-gold);" class="text-[10px] font-bold uppercase tracking-[0.24em]"></span>
          <h3 id="rdmTitle" class="text-3xl font-bold mt-0.5"></h3>
          <p id="rdmSummary" style="color: var(--text-secondary);" class="text-xs sm:text-sm mt-1"></p>
        </div>
        <a id="rdmBookBtn" href="#booking"
           class="shrink-0 bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold px-7 py-3 rounded-full text-xs uppercase tracking-[0.18em] text-center shadow-md transition">
          View Rates
        </a>
      </div>

      <div style="border-color: var(--border-subtle);" class="border-t pt-5 grid sm:grid-cols-2 gap-6 text-xs">
        <div>
          <h4 class="font-bold text-sm flex items-center gap-2 mb-2.5">
            <span style="color: var(--accent-primary);">🛏️</span> Beds and Bedding
          </h4>
          <ul id="rdmBeddingList" style="color: var(--text-secondary);" class="space-y-1.5 list-disc pl-4"></ul>
        </div>
        <div>
          <h4 class="font-bold text-sm flex items-center gap-2 mb-2.5">
            <span style="color: var(--accent-primary);">✨</span> Room Features & Bath
          </h4>
          <ul id="rdmFeaturesList" style="color: var(--text-secondary);" class="space-y-1.5 list-disc pl-4"></ul>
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

        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="border rounded-2xl p-4 flex flex-wrap items-center justify-between gap-3">
          <p style="color: var(--text-secondary);" class="text-xs">
            Stayed in this suite? Sign in to leave a star rating and feedback comment.
          </p>
          <button type="button" onclick="closeRoomDetailsModal(); openGuestModal('');"
                  class="bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider transition">
            Sign In to Rate
          </button>
        </div>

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

<!-- GUEST LOGIN / REGISTER MODAL -->
<div id="guestAuthModal"
     class="<?= $open_modal ? 'flex' : 'hidden' ?> fixed inset-0 z-50 items-center justify-center bg-black/70 backdrop-blur-sm p-4 overflow-y-auto">
  <div class="relative w-full max-w-md bg-white text-stone-900 rounded-3xl shadow-2xl border border-stone-200 overflow-hidden my-auto">
    <button type="button" onclick="closeGuestModal()"
            class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center text-sm transition">
      ✕
    </button>

    <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-8 py-6 text-center">
      <span class="text-[11px] uppercase tracking-[0.25em] text-[#CA9BF7] font-semibold">Guest Access</span>
      <h2 class="text-2xl font-bold mt-1">Sign In or Create Account</h2>
      <p class="text-xs text-white/80 mt-1">Access your reservations, alerts, and room reviews.</p>
    </div>

    <div class="grid grid-cols-2 border-b border-stone-200 text-xs uppercase tracking-wider font-bold">
      <button type="button" id="modal-tab-login" onclick="switchAuthTab('login')"
              class="py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-stone-50 transition">
        Login
      </button>
      <button type="button" id="modal-tab-register" onclick="switchAuthTab('register')"
              class="py-3.5 text-center border-b-2 border-transparent text-stone-400 hover:text-stone-700 transition">
        Register Account
      </button>
    </div>

    <div class="p-7 sm:p-8">
      <?php if ($auth_error): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-700 px-4 py-3 rounded-xl text-xs font-medium mb-5">
          <?= htmlspecialchars($auth_error) ?>
        </div>
      <?php endif; ?>

      <form id="modal-form-login" method="POST" action="index.php" class="space-y-4 text-sm">
        <input type="hidden" name="auth_action" value="login">
        <input type="hidden" name="after_login" id="after_login_login" value="">

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1.5">Email Address</label>
          <input type="email" name="email" required placeholder="juan@email.com"
                 class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5">
        </div>

        <div>
          <div class="flex items-center justify-between mb-1.5">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600">Password</label>
            <a href="/bella_vista/public/forgot_password.php"
               class="text-[11px] font-bold text-[#66315D] hover:underline">
              Forgot password?
            </a>
          </div>
          <div class="relative">
            <input type="password" name="password" id="loginPasswordInput" required placeholder="Enter your password"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5 pr-11">
            <button type="button" onclick="toggleModalPwd('loginPasswordInput', 'loginEyeIcon')"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center text-stone-400 hover:text-[#66315D]">
              <svg id="loginEyeIcon" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <button type="submit"
                class="w-full bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold py-3 rounded-xl shadow-sm transition mt-2">
          Sign In
        </button>
      </form>

     <form id="modal-form-register" method="POST" action="index.php" enctype="multipart/form-data" autocomplete="off" class="space-y-3.5 text-sm hidden">
        <input type="hidden" name="auth_action" value="register">
        <input type="hidden" name="after_login" id="after_login_register" value="">

        <div class="grid grid-cols-12 gap-2">
          <div class="col-span-8">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">First Name *</label>
            <input type="text" name="first_name" id="modalRegFirstName" required
                   placeholder="Jhay Fer"
                   value="<?= ($auth_mode === 'register') ? htmlspecialchars($_POST['first_name'] ?? '') : '' ?>"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
          </div>
          <div class="col-span-4">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">M.I. (Opt.)</label>
            <input type="text" name="middle_initial" id="modalRegMiddleInitial" maxlength="4"
                   placeholder="A"
                   value="<?= ($auth_mode === 'register') ? htmlspecialchars($_POST['middle_initial'] ?? '') : '' ?>"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5 uppercase">
          </div>
          <div class="col-span-8">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Surname *</label>
            <input type="text" name="last_name" id="modalRegLastName" required
                   placeholder="Camayang"
                   value="<?= ($auth_mode === 'register') ? htmlspecialchars($_POST['last_name'] ?? '') : '' ?>"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
          </div>
          <div class="col-span-4">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Suffix</label>
            <select name="suffix" id="modalRegSuffix"
                    class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-2.5 py-2.5 bg-white">
              <option value="">None</option>
              <option value="Jr." <?= (($_POST['suffix'] ?? '') === 'Jr.') ? 'selected' : '' ?>>Jr.</option>
              <option value="Sr." <?= (($_POST['suffix'] ?? '') === 'Sr.') ? 'selected' : '' ?>>Sr.</option>
              <option value="II"  <?= (($_POST['suffix'] ?? '') === 'II')  ? 'selected' : '' ?>>II</option>
              <option value="III" <?= (($_POST['suffix'] ?? '') === 'III') ? 'selected' : '' ?>>III</option>
              <option value="IV"  <?= (($_POST['suffix'] ?? '') === 'IV')  ? 'selected' : '' ?>>IV</option>
            </select>
          </div>
          <p id="modalNameError" class="hidden col-span-12 text-[11px] text-rose-600">First Name and Surname must contain letters only.</p>
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Date of Birth</label>
          <input type="date" name="birthday" id="modalRegBirthday" required
                 min="<?= $min_valid_dob ?>"
                 max="<?= $today_date ?>"
                 value="<?= ($auth_mode === 'register') ? htmlspecialchars($_POST['birthday'] ?? '') : '' ?>"
                 class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5">
          <p id="modalDobError" class="hidden text-[11px] text-rose-600 mt-1">
            You must be at least 18 years old to register.
          </p>
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Mobile Number *</label>
          <input type="tel" name="phone" id="modalRegPhone" required maxlength="11" inputmode="numeric" pattern="09[0-9]{9}"
                 placeholder="09171234567"
                 value="<?= ($auth_mode === 'register' && !empty($_POST['phone'])) ? htmlspecialchars($_POST['phone']) : '09' ?>"
                 class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5 tracking-wider font-medium">
          <p id="modalPhoneHint" class="hidden text-[11px] text-rose-600 mt-1">Must be exactly 11 digits starting with 09.</p>
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Email Address *</label>
          <input type="text" name="email" id="modalRegEmail" required autocomplete="off" inputmode="email"
                 placeholder="juan@gmail.com"
                 value="<?= ($auth_mode === 'register') ? htmlspecialchars($_POST['email'] ?? '') : '' ?>"
                 class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5">
          <p id="modalEmailHint" class="hidden text-[11px] text-rose-600 mt-1"></p>
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Create Password</label>
          <div class="relative">
            <input type="password" name="password" id="modalRegPassword" required minlength="8" autocomplete="new-password"
                   placeholder="At least 8 characters"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5 pr-11">
            <button type="button" onclick="toggleModalPwd('modalRegPassword', 'modalRegEye1')"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center text-stone-400 hover:text-[#66315D]">
              <svg id="modalRegEye1" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
          <div id="pwdStrengthBox" class="hidden mt-2 space-y-1.5">
            <div class="grid grid-cols-4 gap-1.5">
              <div id="strengthBar1" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
              <div id="strengthBar2" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
              <div id="strengthBar3" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
              <div id="strengthBar4" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
            </div>
            <div class="flex flex-wrap gap-1.5 text-[11px]">
              <span id="mRuleLen" class="px-2 py-0.5 rounded-md bg-stone-100 text-stone-500">8+ chars</span>
              <span id="mRuleUpper" class="px-2 py-0.5 rounded-md bg-stone-100 text-stone-500">Uppercase</span>
              <span id="mRuleLower" class="px-2 py-0.5 rounded-md bg-stone-100 text-stone-500">Lowercase</span>
              <span id="mRuleNum" class="px-2 py-0.5 rounded-md bg-stone-100 text-stone-500">Number</span>
            </div>
          </div>
        </div>

        <div>
          <div class="flex items-center justify-between mb-1">
            <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600">Confirm Password</label>
            <span id="modalConfirmBadge" class="hidden text-[11px] font-semibold"></span>
          </div>
          <div class="relative">
            <input type="password" name="confirm_password" id="modalRegConfirm" required minlength="8" autocomplete="new-password"
                   placeholder="Re-enter your password"
                   class="w-full border border-stone-300 focus:border-[#66315D] focus:outline-none rounded-xl px-4 py-2.5 pr-11">
            <button type="button" onclick="toggleModalPwd('modalRegConfirm', 'modalRegEye2')"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center text-stone-400 hover:text-[#66315D]">
              <svg id="modalRegEye2" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <input type="hidden" name="id_verified_token" id="modalIdVerifiedToken" value="">
        <input type="hidden" name="id_ocr_text" id="modalIdOcrText" value="">

        <div class="p-3.5 rounded-2xl bg-stone-50 border border-stone-200 space-y-3">
          <div>
            <span class="block text-[11px] font-bold uppercase tracking-wider text-[#66315D]">Valid Government ID Verification *</span>
            <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
          </div>

          <div class="grid grid-cols-2 gap-2.5">
            <div>
              <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
              <input type="file" name="id_front" id="modalIdFront" accept="image/jpeg,image/png,image/webp" required
                     class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-white">
              <img id="modalIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
            </div>
            <div>
              <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
              <input type="file" name="id_back" id="modalIdBack" accept="image/jpeg,image/png,image/webp" required
                     class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-white">
              <img id="modalIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
            </div>
          </div>

          <div id="modalIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
        </div>

        <button type="submit" id="modalRegSubmitBtn"
                class="w-full bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold py-3 rounded-xl shadow-sm transition mt-2 disabled:opacity-50 disabled:cursor-not-allowed">
          Create Account
        </button>
      </form>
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
  if (label) label.textContent = theme === 'dark' ? 'Light' : 'Dark';
  if (icon) {
    icon.innerHTML = theme === 'dark'
      ? '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>'
      : '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/>';
  }
}
function toggleBvTheme() {
  const current = document.documentElement.getAttribute('data-theme') || 'light';
  applyBvTheme(current === 'dark' ? 'light' : 'dark');
}
applyBvTheme(localStorage.getItem('bv_theme') || 'light');

// === SCROLL REVEAL ===
const observer = new IntersectionObserver((entries) => {
  entries.forEach(entry => {
    if (entry.isIntersecting) entry.target.classList.add('visible');
  });
}, { threshold: 0.1 });
document.querySelectorAll('.reveal-up').forEach(el => observer.observe(el));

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
  const maxExtraAllowed = roomObj ? Math.max(0, activeRoomRules.maxCap - activeRoomRules.baseCap) : 20;

  baseEl.max = maxAllowedTotal;
  addEl.max  = maxExtraAllowed;

  const rawBase = baseEl.value.trim();
  const rawAdd  = addEl.value.trim();

  let base = rawBase === '' ? 1 : Math.min(maxAllowedTotal, Math.max(1, parseInt(rawBase, 10) || 1));
  let add  = rawAdd === '' ? 0 : Math.min(maxExtraAllowed, Math.max(0, parseInt(rawAdd, 10) || 0));

  if (roomObj && (base + add) > activeRoomRules.maxCap) {
    add = Math.max(0, activeRoomRules.maxCap - base);
  }

  if (forceNormalize || rawBase !== '') baseEl.value = base;
  if (forceNormalize || rawAdd !== '')  addEl.value = add;

  const total = base + add;
  if (totalEl) totalEl.value = total;

  if (badgeEl) {
    const roomInfo = activeRoomLabel ? ` (${activeRoomLabel}: ${activeRoomRules.label})` : '';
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
  if (baseEl && baseEl.value.trim() === '') return;
  recalcTotalGuests(false);
  checkRooms();
}

function finalizeGuestInput() {
  recalcTotalGuests(true);
  checkRooms();
}

function onRoomRadioSelected(roomObj) {
  selectedRoomCodeFromCard = roomObj.room_code || '';
  applySelectedRoomGuestLimit(roomObj);
  updateDue(roomObj.downpayment, roomObj.grand_total, roomObj);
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
    photos: ['assets/images/family room B.png', 'assets/images/living room family room.png', 'assets/images/bathroom family room 2.png'],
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

let reviewsCache = {};
let activeRdmCategory = 'standard';
let activeRdmRoomCode = 'Room A';
let activeRdmPhotoIdx = 0;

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
        badge.innerHTML = `<span>★ ${info.avg_rating.toFixed(1)}</span><span class="opacity-75">(${info.review_count})</span>`;
      } else {
        badge.innerHTML = `<span>☆ No reviews</span>`;
      }
    });

    if (!document.getElementById('roomDetailsModal').classList.contains('hidden')) {
      renderModalReviews(activeRdmRoomCode);
    }
  } catch (e) {}
}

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

function closeRoomDetailsModal() {
  const modal = document.getElementById('roomDetailsModal');
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function setRoomDetailsPhoto(idx) {
  const photos = ROOM_CATALOG[activeRdmCategory]?.photos || [];
  if (!photos.length) return;
  activeRdmPhotoIdx = (idx + photos.length) % photos.length;
  document.getElementById('rdmHeroImg').src = photos[activeRdmPhotoIdx];
  document.getElementById('rdmDots').innerHTML = photos.map((_, i) => `
    <button type="button" onclick="setRoomDetailsPhoto(${i})"
            class="w-2 h-2 rounded-full transition ${i === activeRdmPhotoIdx ? 'bg-white scale-125' : 'bg-white/40'}"></button>
  `).join('');
}

function stepRoomDetailsPhoto(delta) {
  setRoomDetailsPhoto(activeRdmPhotoIdx + delta);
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
    summaryEl.innerHTML = `<span style="color: var(--text-muted);" class="text-xs font-semibold">No guest reviews yet for ${escapeHtml(roomCode)}</span>`;
  }

  if (!info.reviews || info.reviews.length === 0) {
    listEl.innerHTML = `
      <div style="background-color: var(--bg-primary); border-color: var(--border-subtle); color: var(--text-muted);"
           class="border rounded-2xl p-4 text-xs text-center">
        No feedback comments yet for ${escapeHtml(roomCode)}. Sign in after your stay to leave the first review!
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
      <p style="color: var(--text-secondary);" class="text-xs leading-relaxed pt-1">${escapeHtml(r.comment)}</p>
    </div>
  `).join('');
}

function filterSuites(cat, btn) {
  document.querySelectorAll('.suite-filter-btn').forEach(b => {
    b.className = 'suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider border hover:border-[#CA9BF7] transition';
    b.style.borderColor = 'var(--border-subtle)';
  });
  if (btn) {
    btn.className = 'suite-filter-btn px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider bg-[#66315D] text-white transition';
  }
  document.querySelectorAll('.suite-card').forEach(card => {
    card.style.display = (cat === 'all' || card.dataset.suiteCat === cat) ? '' : 'none';
  });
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

// === LIVE ROOM AVAILABILITY ===
const prefillRoomId = <?= (int)$prefill_room_id ?>;

async function checkRooms() {
  recalcTotalGuests();
  const checkIn   = document.getElementById('check_in').value;
  const checkOut  = document.getElementById('check_out').value;
  const guests    = document.getElementById('num_guests').value;
  const addGuests = document.getElementById('additional_guests')?.value || 0;
  const container = document.getElementById('room_results');
  if (!container) return;

  container.innerHTML = '<p style="color: var(--text-muted);" class="text-sm col-span-2">Checking real-time availability...</p>';

  const baseGuests = document.getElementById('base_guests').value;
const res = await fetch(`check_availability.php?check_in=${checkIn}&check_out=${checkOut}&base_guests=${baseGuests}&additional_guests=${addGuests}`);
  const data = await res.json();

  if (data.error) {
    container.innerHTML = `<p class="text-sm text-rose-500 font-semibold col-span-2">${data.error}</p>`;
    return;
  }

  if (data.rooms.length === 0) {
    container.innerHTML = `<p class="text-sm text-amber-500 font-semibold col-span-2">No rooms or facilities match ${guests} guests.</p>`;
    return;
  }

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
      return `
        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="border rounded-2xl p-4 flex flex-col justify-between gap-3">
          <div>
            <div class="flex items-center justify-between gap-2 font-bold">
              <span>${r.room_code} (${r.room_type})</span>
              <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase bg-rose-500/20 text-rose-500">
                Booked
              </span>
            </div>
            <p style="color: var(--text-secondary);" class="text-xs mt-1">${r.nights} night(s) • ₱${r.grand_total.toLocaleString()} • Up to ${r.max_capacity} pax</p>
            <p style="color: var(--text-muted);" class="text-[11px] mt-1">
              Already reserved for these dates. Sign in to join the waitlist for cancellation alerts.
            </p>
          </div>
          <button type="button" onclick="openGuestModal('booking')"
                  class="w-full bg-[#4D1C35] hover:bg-[#66315D] text-[#CA9BF7] font-bold py-2 px-3 rounded-xl text-xs transition">
            Sign In to Join Waitlist
          </button>
        </div>
      `;
    }

    const isChecked = defaultRoom && defaultRoom.room_id === r.room_id;
    return `
      <label style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
             class="border rounded-2xl p-4 cursor-pointer hover:border-[#CA9BF7] transition flex items-start gap-3">
        <input type="radio" name="room_id" value="${r.room_id}" ${isChecked ? 'checked' : ''}
               onchange='onRoomRadioSelected(${JSON.stringify(r)})' required class="mt-1 accent-[#66315D]">
        <div class="w-full">
          <div class="flex justify-between font-bold">
            <span>${r.room_code} (${r.room_type})</span>
            <span style="color: var(--accent-primary);">₱${r.grand_total.toLocaleString()}</span>
          </div>
          <p style="color: var(--text-secondary);" class="text-xs mt-1">${r.nights} night(s) • Capacity: up to ${r.max_capacity} pax</p>
          <p style="color: var(--text-muted);" class="text-xs mt-0.5">${r.extra_note}</p>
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

function updateDue(dp, total, meta = null) {
  const checkedRadio = document.querySelector('input[name="room_id"]:checked');
  let roomTitle = meta?.room_code ? `${meta.room_code} (${meta.room_type})` : 'Selected Room';
  if (checkedRadio && !meta?.room_code) {
    const titleSpan = checkedRadio.closest('label')?.querySelector('div > div > span:first-child > span:first-child')
               || checkedRadio.closest('label')?.querySelector('div > div > span:first-child');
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

// === GUEST MODAL & VALIDATION ===
const modalMaxAdultDob = <?= json_encode($max_adult_dob) ?>;

function toggleModalPwd(inputId, iconId) {
  const input = document.getElementById(inputId);
  const icon  = document.getElementById(iconId);
  if (input.type === 'password') {
    input.type = 'text';
    icon.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>`;
  } else {
    input.type = 'password';
    icon.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>`;
  }
}

function getModalAge(dobStr) {
  if (!dobStr) return null;
  const parts = dobStr.split('-').map(Number);
  if (parts.length !== 3) return null;
  const today = new Date();
  let age = today.getFullYear() - parts[0];
  const m = (today.getMonth() + 1) - parts[1];
  if (m < 0 || (m === 0 && today.getDate() < parts[2])) age--;
  return age;
}

const modalFirstName     = document.getElementById('modalRegFirstName');
const modalMiddleInitial = document.getElementById('modalRegMiddleInitial');
const modalLastName      = document.getElementById('modalRegLastName');
const modalNameError     = document.getElementById('modalNameError');

[modalFirstName, modalLastName].forEach(el => {
  el?.addEventListener('input', function () {
    this.value = this.value.replace(/[^A-Za-z\s.\-']/g, '');
    const valid = modalFirstName.value.trim().length >= 2 && modalLastName.value.trim().length >= 2;
    modalNameError.classList.toggle('hidden', valid || (modalFirstName.value === '' && modalLastName.value === ''));
  });
});
modalMiddleInitial?.addEventListener('input', function () {
  this.value = this.value.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 4);
});

const modalPhone     = document.getElementById('modalRegPhone');
const modalPhoneHint = document.getElementById('modalPhoneHint');

if (modalPhone) {
  const syncModalPhone = () => {
    let digits = modalPhone.value.replace(/\D/g, '');
    if (!digits.startsWith('09')) {
      if (digits.startsWith('9')) digits = '0' + digits;
      else if (digits.startsWith('0')) digits = '09' + digits.slice(1);
      else digits = '09' + digits;
    }
    digits = digits.slice(0, 11);
    modalPhone.value = digits;
    if (modalPhoneHint && digits.length === 11) modalPhoneHint.classList.add('hidden');
  };
  syncModalPhone();
  modalPhone.addEventListener('input', syncModalPhone);
  modalPhone.addEventListener('keydown', function (e) {
    if ((e.key === 'Backspace' || e.key === 'Delete') && this.selectionStart <= 2 && this.selectionEnd <= 2) {
      e.preventDefault();
    }
  });
  modalPhone.addEventListener('focus', function () {
    if (this.value.length < 2) syncModalPhone();
    const len = this.value.length;
    setTimeout(() => this.setSelectionRange(len, len), 0);
  });
}

const modalDobInput  = document.getElementById('modalRegBirthday');
const modalDobError  = document.getElementById('modalDobError');
const modalSubmitBtn = document.getElementById('modalRegSubmitBtn');

function validateModalDob() {
  const val = modalDobInput.value;
  const age = getModalAge(val);
  if (age === null) {
    modalDobError.classList.add('hidden');
    modalDobInput.classList.remove('border-rose-400');
    modalSubmitBtn.disabled = false;
    return true;
  }
  if (val > modalMaxAdultDob || age < 18) {
    modalDobError.classList.remove('hidden');
    modalDobInput.classList.add('border-rose-400');
    modalSubmitBtn.disabled = true;
    return false;
  } else {
    modalDobError.classList.add('hidden');
    modalDobInput.classList.remove('border-rose-400');
    modalSubmitBtn.disabled = false;
    return true;
  }
}
modalDobInput.addEventListener('input', validateModalDob);
modalDobInput.addEventListener('change', validateModalDob);
if (modalDobInput.value) validateModalDob();

const modalEmail = document.getElementById('modalRegEmail');
const modalEmailHint = document.getElementById('modalEmailHint');
const strictEmailRegex = /^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/;

function validateModalEmail() {
  const val = modalEmail.value.trim();
  if (!val) {
    modalEmailHint.classList.add('hidden');
    modalEmail.setCustomValidity('');
    return false;
  }
  if (val.endsWith('@bellavista.com')) {
    modalEmailHint.textContent = 'Staff domain (@bellavista.com) is reserved.';
    modalEmailHint.classList.remove('hidden');
    modalEmail.setCustomValidity('Staff domain (@bellavista.com) is reserved.');
    return false;
  }
  if (!strictEmailRegex.test(val)) {
    modalEmailHint.textContent = 'Please enter a complete email with a dot/domain (e.g., juan@gmail.com).';
    modalEmailHint.classList.remove('hidden');
    modalEmail.setCustomValidity('Please enter a complete email with a dot/domain (e.g., juan@gmail.com).');
    return false;
  }
  modalEmailHint.classList.add('hidden');
  modalEmail.setCustomValidity('');
  return true;
}

modalEmail.addEventListener('input', function () {
  let cleaned = this.value.toLowerCase().replace(/[^a-z0-9@._%+\-]/g, '');
  const parts = cleaned.split('@');
  if (parts.length > 2) cleaned = parts[0] + '@' + parts.slice(1).join('');
  this.value = cleaned;
  validateModalEmail();
});
modalEmail.addEventListener('blur', validateModalEmail);

const modalPwd          = document.getElementById('modalRegPassword');
const modalConfirm      = document.getElementById('modalRegConfirm');
const modalConfirmBadge = document.getElementById('modalConfirmBadge');
const strengthBox       = document.getElementById('pwdStrengthBox');

modalPwd.addEventListener('focus', () => strengthBox.classList.remove('hidden'));

function updatePill(id, ok) {
  const el = document.getElementById(id);
  el.className = ok
    ? 'px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 font-semibold border border-emerald-200'
    : 'px-2 py-0.5 rounded-md bg-stone-100 text-stone-500';
}

function checkModalPwdMatch() {
  if (!modalConfirm.value) {
    modalConfirmBadge.classList.add('hidden');
    return;
  }
  modalConfirmBadge.classList.remove('hidden');
  if (modalPwd.value === modalConfirm.value) {
    modalConfirmBadge.textContent = '✓ Matched';
    modalConfirmBadge.className = 'text-[11px] font-semibold text-emerald-600';
  } else {
    modalConfirmBadge.textContent = 'Does not match';
    modalConfirmBadge.className = 'text-[11px] font-semibold text-rose-600';
  }
}

modalPwd.addEventListener('input', function () {
  strengthBox.classList.remove('hidden');
  const v = this.value;
  const checks = [v.length >= 8, /[A-Z]/.test(v), /[a-z]/.test(v), /[0-9]/.test(v)];
  updatePill('mRuleLen', checks[0]);
  updatePill('mRuleUpper', checks[1]);
  updatePill('mRuleLower', checks[2]);
  updatePill('mRuleNum', checks[3]);

  const score = checks.filter(Boolean).length;
  const barColors = ['bg-rose-400', 'bg-amber-400', 'bg-lime-500', 'bg-emerald-600'];
  for (let i = 1; i <= 4; i++) {
    document.getElementById('strengthBar' + i).className = 'h-1 rounded-full transition-colors ' + (i <= score ? barColors[score - 1] : 'bg-stone-200');
  }
  checkModalPwdMatch();
});
modalConfirm.addEventListener('input', checkModalPwdMatch);

document.getElementById('modal-form-register').addEventListener('submit', function (e) {
  const fName = modalFirstName.value.trim();
  const lName = modalLastName.value.trim();
  const email = modalEmail.value.trim();
  const pwd   = modalPwd.value;
  const conf  = modalConfirm.value;

  if (fName.length < 2 || /[0-9]/.test(fName) || lName.length < 2 || /[0-9]/.test(lName)) {
    e.preventDefault();
    modalNameError.classList.remove('hidden');
    (fName.length < 2 ? modalFirstName : modalLastName).focus();
  } else if (!validateModalDob() || !modalDobInput.value) {
    e.preventDefault();
    modalDobInput.focus();
  } else if (modalPhone && !/^09[0-9]{9}$/.test(modalPhone.value)) {
    e.preventDefault();
    if (modalPhoneHint) modalPhoneHint.classList.remove('hidden');
    modalPhone.focus();
  } else if (!validateModalEmail()) {
    e.preventDefault();
    e.stopImmediatePropagation();
    modalEmail.focus();
  } else if (pwd.length < 8 || !/[A-Z]/.test(pwd) || !/[a-z]/.test(pwd) || !/[0-9]/.test(pwd)) {
    e.preventDefault();
    strengthBox.classList.remove('hidden');
    modalPwd.focus();
  } else if (pwd !== conf) {
    e.preventDefault();
    checkModalPwdMatch();
    modalConfirm.focus();
  }
});

function openGuestModal(afterLogin = '') {
  document.getElementById('after_login_login').value = afterLogin;
  document.getElementById('after_login_register').value = afterLogin;
  const modal = document.getElementById('guestAuthModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');
}
function closeGuestModal() {
  const modal = document.getElementById('guestAuthModal');
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}
function switchAuthTab(tab) {
  const isLogin = tab === 'login';
  document.getElementById('modal-form-login').classList.toggle('hidden', !isLogin);
  document.getElementById('modal-form-register').classList.toggle('hidden', isLogin);
  document.getElementById('modal-tab-login').className = isLogin
    ? 'py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-stone-50 transition'
    : 'py-3.5 text-center border-b-2 border-transparent text-stone-400 hover:text-stone-700 transition';
  document.getElementById('modal-tab-register').className = !isLogin
    ? 'py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-stone-50 transition'
    : 'py-3.5 text-center border-b-2 border-transparent text-stone-400 hover:text-stone-700 transition';
}

document.getElementById('guestAuthModal').addEventListener('click', function (e) {
  if (e.target === this) closeGuestModal();
});
document.getElementById('roomGalleryModal').addEventListener('click', function (e) {
  if (e.target === this) closeRoomGallery();
});

<?php if ($auth_mode === 'register'): ?>
switchAuthTab('register');
<?php endif; ?>

window.addEventListener('DOMContentLoaded', async () => {
  enforceBookingDateRules('main');
  init3DLookbookCards();
  setSelectedPreviewPhoto(0);
  await loadRoomReviews();
  checkRooms();
});

// === STRICT PAST-DATE & 2:00 PM CHECK-IN CUTOFF LOCKING ===
function getLocalTodayStr() {
  const now = new Date();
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

</script>

<script defer src="https://cdn.jsdelivr.net/npm/face-api.js@0.22.2/dist/face-api.min.js"></script>
<script defer src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
<script defer src="assets/js/id_verifier.js?v=7"></script>
<script>
window.addEventListener('DOMContentLoaded', () => {
  if (window.attachGuestIdVerifier) {
    attachGuestIdVerifier({
      formId: 'modal-form-register',
      firstNameInputId: 'modalRegFirstName',
      lastNameInputId: 'modalRegLastName',
      dobInputId: 'modalRegBirthday',
      frontInputId: 'modalIdFront',
      backInputId: 'modalIdBack',
      statusBoxId: 'modalIdVerifyStatus',
      tokenInputId: 'modalIdVerifiedToken',
      ocrInputId: 'modalIdOcrText',
      submitBtnId: 'modalRegSubmitBtn',
      frontPreviewId: 'modalIdFrontPrev',
      backPreviewId: 'modalIdBackPrev'
    });
  }
});
</script>

</body>
</html>