<?php
ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require '../config/session.php';
startRoleSession('owner');
if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    if (isset($_POST['ajax']) || isset($_GET['ajax'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Session expired. Please log in as Owner again.']);
        exit;
    }
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}

require '../config/db.php';
if (file_exists('../config/activity_log.php')) {
    require_once '../config/activity_log.php';
}

define('BV_PWD_CIPHER_KEY', hash('sha256', 'BELLA_VISTA_STAFF_VAULT_2026_KEY', true));

function encryptStaffPassword(string $plain): string {
    $iv = random_bytes(16);
    $encrypted = openssl_encrypt($plain, 'AES-256-CBC', BV_PWD_CIPHER_KEY, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $encrypted);
}

function decryptStaffPassword(?string $stored): string {
    if (!$stored) return '(Not recorded for legacy account)';
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) < 17) return '(Unavailable)';
    $iv = substr($raw, 0, 16);
    $cipher = substr($raw, 16);
    $plain = openssl_decrypt($cipher, 'AES-256-CBC', BV_PWD_CIPHER_KEY, OPENSSL_RAW_DATA, $iv);
    return $plain !== false ? $plain : '(Unavailable)';
}

function verifyCurrentOwnerPassword(PDO $pdo, int $owner_id, string $input_password): bool {
    if ($input_password === '') return false;
    $stmt = $pdo->prepare("SELECT password FROM users WHERE user_id = ? AND role = 'owner' LIMIT 1");
    $stmt->execute([$owner_id]);
    $hash = $stmt->fetchColumn();
    return $hash && password_verify($input_password, $hash);
}

function getNextPortalEmail(PDO $pdo, string $role): string {
    if ($role === 'owner') {
        $prefix = 'owner';
    } elseif ($role === 'manager') {
        $prefix = 'manager';
    } else {
        $prefix = 'staff';
    }

    $stmt = $pdo->prepare("SELECT email FROM users WHERE email LIKE ?");
    $stmt->execute(["{$prefix}%@bellavista.com"]);
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $usedNumbers = [];
    foreach ($existing as $em) {
        $clean = strtolower(trim($em));
        if ($clean === "{$prefix}@bellavista.com") {
            $usedNumbers[] = 1;
        } elseif (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)@bellavista\.com$/', $clean, $m)) {
            $usedNumbers[] = (int)$m[1];
        }
    }

    if (!in_array(1, $usedNumbers, true)) {
        return "{$prefix}@bellavista.com";
    }

    $next = 2;
    while (in_array($next, $usedNumbers, true)) {
        $next++;
    }
    return "{$prefix}{$next}@bellavista.com";
}

$knownPasswords = [
    'password',
    'password123',
    'admin123',
    'owner123',
    'manager123',
    'frontdesk123',
];

$legacyRows = $pdo->query("SELECT user_id, password FROM users WHERE staff_pass_vault IS NULL OR staff_pass_vault = ''")->fetchAll(PDO::FETCH_ASSOC);
foreach ($legacyRows as $lr) {
    foreach ($knownPasswords as $candidate) {
        if (password_verify($candidate, $lr['password'])) {
            updateRoleUser($pdo, (int)$lr['user_id'], [
                'staff_pass_vault' => encryptStaffPassword($candidate)
            ]);
            break;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'reveal_password') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json');

    $target_user_id = (int)($_POST['target_user_id'] ?? 0);
    $owner_password = $_POST['owner_password'] ?? '';

    if ($target_user_id <= 0 || $owner_password === '') {
        echo json_encode(['error' => 'Please enter your Owner password to unlock.']);
        exit;
    }

    if (!verifyCurrentOwnerPassword($pdo, (int)$_SESSION['owner_id'], $owner_password)) {
        echo json_encode(['error' => 'Incorrect Owner password. Access denied.']);
        exit;
    }

    $staffStmt = $pdo->prepare("SELECT full_name, email, staff_pass_vault FROM users WHERE user_id = ? AND role IN ('owner', 'manager', 'front_desk') LIMIT 1");
    $staffStmt->execute([$target_user_id]);
    $staffRow = $staffStmt->fetch(PDO::FETCH_ASSOC);

    if (!$staffRow) {
        echo json_encode(['error' => 'Account not found.']);
        exit;
    }

    if (function_exists('logActivity')) {
        try {
            logActivity($pdo, (int)$_SESSION['owner_id'], 'owner', "Owner unlocked password for account: {$staffRow['email']}");
        } catch (Throwable $ignore) {}
    }

    echo json_encode([
        'success'  => true,
        'password' => decryptStaffPassword($staffRow['staff_pass_vault'])
    ]);
    exit;
}

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_staff') {
    $full_name   = trim($_POST['full_name'] ?? '');
    $phone       = trim($_POST['phone'] ?? '');
    $raw_role    = $_POST['role'] ?? 'front_desk';
    $role        = in_array($raw_role, ['front_desk', 'manager', 'owner'], true) ? $raw_role : 'front_desk';
    $password    = $_POST['password'] ?? '';
    $verify_pass = $_POST['verify_password'] ?? '';
    $email       = getNextPortalEmail($pdo, $role);

    if ($full_name === '' || $phone === '' || $password === '') {
        $error = "Please fill in all required fields.";
    } elseif (preg_match('/[0-9]/', $full_name)) {
        $error = "Full Name must not contain numbers.";
    } elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
        $error = "Phone Number must be exactly 11 digits, start with 09, and contain numbers only.";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters.";
    } elseif (!verifyCurrentOwnerPassword($pdo, (int)$_SESSION['owner_id'], $verify_pass)) {
        $error = "Verification failed: Incorrect Owner password.";
    } else {
        try {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $vault  = encryptStaffPassword($password);

            createRoleUser($pdo, $role, [
                'full_name' => $full_name,
                'email' => $email,
                'phone' => $phone,
                'password' => $hashed,
                'staff_pass_vault' => $vault
            ]);

            $roleLabels = [
                'owner'      => 'Owner',
                'manager'    => 'Front Desk_Manager',
                'front_desk' => 'Front Desk Staff'
            ];
            $roleLabel = $roleLabels[$role];

            if (function_exists('logActivity')) {
                try {
                    logActivity($pdo, (int)$_SESSION['owner_id'], 'owner', "Created {$roleLabel} account: {$full_name} ({$email})");
                } catch (Throwable $ignore) {}
            }

            $success = "✓ {$roleLabel} account for {$full_name} created! Assigned Email: {$email}";
            $_POST = [];
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_staff') {
    $target_id   = (int)($_POST['user_id'] ?? 0);
    $verify_pass = $_POST['verify_password'] ?? '';

    $info = $pdo->prepare("SELECT full_name, email, role FROM users WHERE user_id = ? LIMIT 1");
    $info->execute([$target_id]);
    $target = $info->fetch(PDO::FETCH_ASSOC);

    if (!$target || !in_array($target['role'], ['owner', 'manager', 'front_desk'], true)) {
        $error = "Invalid account selected.";
    } elseif (strtolower(trim($target['email'])) === 'owner@bellavista.com') {
        $error = "Locked Account: The primary owner@bellavista.com account cannot be revoked.";
    } elseif ($target_id === (int)$_SESSION['owner_id']) {
        $error = "You cannot revoke your own currently logged-in Owner account.";
    } elseif (!verifyCurrentOwnerPassword($pdo, (int)$_SESSION['owner_id'], $verify_pass)) {
        $error = "Verification failed: Incorrect Owner password. Account was not revoked.";
    } else {
        deleteRoleUser($pdo, $target_id, ['owner', 'manager', 'front_desk']);

        if (function_exists('logActivity')) {
            try {
                logActivity($pdo, (int)$_SESSION['owner_id'], 'owner', "Revoked {$target['role']} account: {$target['full_name']} ({$target['email']})");
            } catch (Throwable $ignore) {}
        }
        $success = "✓ Account {$target['email']} has been revoked.";
    }
}

$unread_mgr_msgs = 0;
try {
    $unread_mgr_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE recipient_role = 'owner' AND is_read = 0")->fetchColumn();
} catch (Throwable $e) {}

$next_frontdesk_email = getNextPortalEmail($pdo, 'front_desk');
$next_manager_email   = getNextPortalEmail($pdo, 'manager');
$next_owner_email     = getNextPortalEmail($pdo, 'owner');

$staff_list = $pdo->query("
    SELECT user_id, full_name, email, phone, role, created_at
    FROM users
    WHERE role IN ('owner', 'manager', 'front_desk')
    ORDER BY FIELD(role, 'owner', 'manager', 'front_desk'), user_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$ownerCount     = count(array_filter($staff_list, fn($r) => $r['role'] === 'owner'));
$managerCount   = count(array_filter($staff_list, fn($r) => $r['role'] === 'manager'));
$frontDeskCount = count(array_filter($staff_list, fn($r) => $r['role'] === 'front_desk'));
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Staff & Access Control | Bella Vista Owner</title>
  <script src="https://cdn.tailwindcss.com"></script>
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

    @keyframes bvFadeIn {
      from { opacity: 0; transform: translateY(6px); }
      to   { opacity: 1; transform: translateY(0); }
    }
    .portal-smooth-enter {
      animation: bvFadeIn 0.28s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    ::-webkit-scrollbar { width: 8px; }
    ::-webkit-scrollbar-track { background: #130517; }
    ::-webkit-scrollbar-thumb { background: linear-gradient(180deg, #870CA1, #460354); border-radius: 99px; }

    .owner-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: border-color 0.3s ease, box-shadow 0.3s ease, background-color 0.3s ease;
    }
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
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- TOP COMMAND NAVIGATION BAR (UNIFIED WITH DASHBOARD) -->
  <nav style="background-color: var(--nav-bg);" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-[#DFB0ED]/20">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 h-20 flex items-center justify-between gap-3">
      <a href="/bella_vista/owner/dashboard.php" class="flex items-center gap-3.5 shrink-0 group">
        <div class="w-10 h-10 rounded-full border border-[#DFB0ED]/70 flex items-center justify-center bg-[#77098F]/30 group-hover:bg-[#77098F]/50 transition">
          <svg class="w-5 h-5 text-[#E9C6F5]" viewBox="0 0 40 40" fill="none">
            <path d="M5 29L9 13L16 21L20 9L24 21L31 13L35 29H5Z" stroke="currentColor" stroke-width="2.4" stroke-linejoin="round"/>
            <path d="M6 33H34" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/>
          </svg>
        </div>
        <div>
          <span class="font-serif text-2xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
          <span class="text-xs uppercase tracking-[0.22em] text-[#DFB0ED] block mt-0.5">Owner Executive Portal</span>
        </div>
      </a>

      <!-- Center Pill Navigation -->
      <div class="hidden xl:flex items-center gap-2.5 text-xs uppercase tracking-[0.12em] font-bold">
        <a href="/bella_vista/owner/dashboard.php"
           class="px-4 py-2 rounded-full border border-white/15 bg-white/5 hover:bg-white/15 text-white/90 inline-flex items-center gap-2 transition">
          <svg class="w-4 h-4 text-[#DFB0ED]" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>
          </svg>
          <span>Executive Desk</span>
        </a>

        <a href="/bella_vista/owner/manage_staff.php"
           class="owner-gold-pill px-4 py-2 rounded-full inline-flex items-center gap-2 shadow-sm">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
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
          <span class="<?= $unread_mgr_msgs > 0 ? '' : 'hidden' ?> px-2 py-0.5 rounded-full bg-[#E9C6F5] text-[#2B0236] text-xs font-extrabold"><?= $unread_mgr_msgs ?></span>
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
      <div>
        <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E9C6F5] font-bold mb-1.5">
          <span class="w-2 h-2 rounded-full bg-[#E9C6F5] animate-pulse"></span>
          Executive Access Control &bull; Staff &amp; Credential Vault
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          Manage <span class="italic font-medium text-[#E9C6F5]">Staff</span> &amp; Executive Accounts
        </h1>
        <p class="text-sm text-[#ECD5F5] mt-1.5 max-w-2xl">
          Provision Owner, Resort Manager, and Front Desk accounts with encrypted password vault oversight.
        </p>
      </div>

      <div class="flex flex-col sm:items-end gap-3">
        <div class="px-5 py-3 rounded-2xl border border-[#DFB0ED]/45 bg-black/20 backdrop-blur-md">
          <span class="block text-xs uppercase tracking-[0.22em] text-[#ECD5F5] font-bold">Active Role Portal</span>
          <span class="text-sm font-bold text-[#E9C6F5]">Owner Executive Workspace (Royal Aubergine Purple)</span>
        </div>
        <a href="/bella_vista/owner/dashboard.php"
           class="owner-gold-pill px-4 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow hover:opacity-95 transition">
          &larr; Back to Executive Desk
        </a>
      </div>
    </div>
  </header>

  <main class="portal-smooth-enter max-w-[1480px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8 flex-1">

    <!-- Executive KPI Summary Strip -->
    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#7A0C91]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Total Portal Accounts</p>
        <p class="font-serif text-3xl font-bold mt-1"><?= count($staff_list) ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Active executive &amp; staff logins</p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#DFB0ED]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Owner Accounts</p>
        <p style="color: var(--accent-gold);" class="font-serif text-3xl font-bold mt-1"><?= $ownerCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Full executive authority</p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-[#B95ED1]">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Resort Managers</p>
        <p style="color: var(--accent-primary);" class="font-serif text-3xl font-bold mt-1"><?= $managerCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Front Desk &amp; Operations</p>
      </div>

      <div class="owner-card p-5 rounded-2xl shadow-sm border-l-4 border-l-emerald-500/80">
        <p style="color: var(--text-muted);" class="text-xs uppercase tracking-[0.16em] font-bold">Front Desk Staff</p>
        <p class="font-serif text-3xl font-bold text-emerald-400 mt-1"><?= $frontDeskCount ?></p>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Room status &amp; inspection</p>
      </div>
    </div>


    <!-- Executive Account Provisioning Card -->
    <section class="owner-card rounded-3xl shadow-lg p-6 sm:p-8">
      <div style="border-color: var(--border-subtle);" class="flex flex-wrap items-center justify-between border-b pb-5 mb-6 gap-2">
        <div>
          <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Executive Provisioning</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Create Owner, Manager, or Front Desk Account</h2>
        </div>
        <span style="background-color: var(--bg-secondary); border-color: var(--border-subtle); color: var(--text-secondary);"
              class="text-xs px-3.5 py-1.5 rounded-full border font-semibold">
          🔒 Owner Password Authorization Required
        </span>
      </div>

      <form method="POST" id="createStaffForm" autocomplete="off" class="grid md:grid-cols-3 gap-5 text-sm">
        <input type="hidden" name="action" value="create_staff">
        <input type="hidden" name="verify_password" id="createVerifyPassword">

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">
            Full Name * <span style="color: var(--text-muted);" class="text-[10px] font-normal normal-case">(No numbers)</span>
          </label>
          <input type="text" name="full_name" id="fullNameInput" required
                 placeholder="e.g. Juan Dela Cruz"
                 pattern="^[A-Za-z\s.\-']+$"
                 title="Full Name must not contain numbers."
                 value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border focus:border-[#DFB0ED] focus:outline-none rounded-xl px-4 py-3">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Portal Role *</label>
          <select name="role" id="roleSelect" onchange="updateEmailPreview()" required
                  style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                  class="w-full border focus:border-[#DFB0ED] focus:outline-none rounded-xl px-4 py-3 font-semibold">
            <option value="front_desk" <?= (($_POST['role'] ?? 'front_desk') === 'front_desk') ? 'selected' : '' ?>>Staff</option>
            <option value="manager" <?= (($_POST['role'] ?? '') === 'manager') ? 'selected' : '' ?>>FrontDesk_Manager</option>
            <option value="owner" <?= (($_POST['role'] ?? '') === 'owner') ? 'selected' : '' ?>>Owner (Executive)</option>
          </select>
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Auto-Assigned Email *</label>
          <input type="email" id="emailPreview" readonly
                 value="<?= htmlspecialchars($next_frontdesk_email) ?>"
                 style="background-color: var(--bg-secondary); border-color: var(--accent-gold); color: var(--accent-gold);"
                 class="w-full border font-mono font-bold rounded-xl px-4 py-3 cursor-not-allowed">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">
            Phone Number * <span style="color: var(--text-muted);" class="text-[10px] font-normal normal-case">(11 digits, starts 09)</span>
          </label>
          <input type="text" name="phone" id="phoneInput" required
                 placeholder="09XXXXXXXXX"
                 maxlength="11"
                 inputmode="numeric"
                 pattern="^09[0-9]{9}$"
                 title="Must be 11 digits starting with 09 (numbers only)."
                 value="<?= htmlspecialchars($_POST['phone'] ?? '09') ?>"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border focus:border-[#DFB0ED] focus:outline-none rounded-xl px-4 py-3 font-mono">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Password *</label>
          <div class="relative">
            <input type="password" name="password" id="createPwdInput" required minlength="6" autocomplete="new-password"
                   placeholder="Min. 6 characters"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border focus:border-[#DFB0ED] focus:outline-none rounded-xl px-4 py-3 pr-11">
            <button type="button" onclick="toggleInputPassword('createPwdInput', 'createEyeIcon')"
                    style="color: var(--text-muted);"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center hover:opacity-80"
                    title="Show / Hide Password">
              <svg id="createEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <div class="flex items-end">
          <button type="button" onclick="openVerifyModal('create')"
                  class="w-full owner-gold-pill font-bold py-3 px-6 rounded-full text-xs uppercase tracking-wider hover:opacity-95 transition cursor-pointer shadow-md">
            + Provision Account
          </button>
        </div>
      </form>
    </section>

    <!-- Full-Width Executive Directory Table -->
    <section class="owner-card rounded-3xl shadow-lg overflow-hidden">
      <div class="owner-table-head text-white px-6 py-5 flex flex-wrap justify-between items-center gap-2">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold">Credential Oversight</span>
          <h2 class="text-2xl font-bold text-white mt-0.5">Master Portal Directory &amp; Credential Vault</h2>
          <p class="text-xs text-[#ECD5F5]">Complete list of Owner, Manager, and Front Desk accounts across Bella Vista.</p>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider border-b border-[var(--border-subtle)]">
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
            <?php if (empty($staff_list)): ?>
              <tr>
                <td colspan="6" style="color: var(--text-muted);" class="p-6 text-center">No accounts created yet.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($staff_list as $s): ?>
                <?php
                  $emLower     = strtolower(trim($s['email']));
                  $isMainOwner = ($emLower === 'owner@bellavista.com');
                  $role        = $s['role'];
                ?>
                <tr class="hover:bg-white/5 transition">
                  <td class="p-4 font-bold"><?= htmlspecialchars($s['full_name']) ?></td>
                  <td style="color: var(--accent-primary);" class="p-4 font-mono text-xs font-semibold"><?= htmlspecialchars($s['email']) ?></td>
                  <td style="color: var(--text-secondary);" class="p-4 font-mono text-xs"><?= htmlspecialchars($s['phone'] ?: '—') ?></td>
                  <td class="p-4">
                    <?php if ($role === 'owner'): ?>
                      <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-[#DFB0ED]/20 text-[#E9C6F5] border border-[#DFB0ED]/35">Owner</span>
                    <?php elseif ($role === 'manager'): ?>
                      <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-[#7A0C91]/25 text-[#DFB0ED] border border-[#B95ED1]/35">Manager</span>
                    <?php else: ?>
                      <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">Staff</span>
                    <?php endif; ?>
                  </td>
                  <td class="p-4">
                    <div id="pwdCell-<?= (int)$s['user_id'] ?>" class="inline-flex items-center gap-2">
                      <span style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="font-mono text-xs px-3 py-1.5 rounded-lg border tracking-widest">••••••••</span>
                      <button type="button"
                              onclick="openUnlockModal(<?= (int)$s['user_id'] ?>, '<?= htmlspecialchars(addslashes($s['full_name'])) ?>')"
                              class="owner-plum-btn hover:opacity-90 text-xs font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider shadow-sm transition inline-flex items-center gap-1.5">
                        View
                      </button>
                    </div>
                  </td>
                  <td class="p-4 text-right">
                    <?php if ($isMainOwner): ?>
                      <span class="inline-block px-3 py-1 rounded-full text-xs font-bold bg-[#DFB0ED]/15 text-[#E9C6F5] border border-[#DFB0ED]/30">
                        Locked (Primary Owner)
                      </span>
                    <?php else: ?>
                      <form id="revokeForm_<?= (int)$s['user_id'] ?>" method="POST" class="inline">
                        <input type="hidden" name="action" value="revoke_staff">
                        <input type="hidden" name="user_id" value="<?= (int)$s['user_id'] ?>">
                        <input type="hidden" name="verify_password" id="revokeVerifyPassword_<?= (int)$s['user_id'] ?>">
                        <button type="button"
                                onclick="openVerifyModal('revoke', <?= (int)$s['user_id'] ?>, '<?= htmlspecialchars($s['email'], ENT_QUOTES) ?>')"
                                class="border border-rose-400/45 bg-rose-500/10 hover:bg-rose-600 text-rose-400 hover:text-white text-xs font-bold px-4 py-1.5 rounded-full uppercase tracking-wider transition">
                          Revoke
                        </button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <!-- Royal Aubergine Footer -->
  <footer class="bg-[#130517] text-white/80 border-t border-[#DFB0ED]/15 mt-12">
    <div class="max-w-[1480px] mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
      <div class="flex items-center gap-3">
        <div class="w-8 h-8 rounded-full border border-[#DFB0ED]/60 flex items-center justify-center">
          <span class="font-serif font-bold text-[#E9C6F5] text-xs">BV</span>
        </div>
        <span class="font-serif text-base font-bold tracking-[0.16em] text-white">BELLA VISTA &bull; OWNER EXECUTIVE PORTAL</span>
      </div>
      <p class="text-[#AC84B8]">&copy; <?= date('Y') ?> Bella Vista Hotel &amp; Events Place. Executive Governance Suite.</p>
    </div>
  </footer>

  <!-- Modal 1: Owner Password Verification to Unlock Staff Password -->
  <div id="unlockModal" class="hidden fixed inset-0 bg-black/80 backdrop-blur-sm flex items-center justify-center p-4 z-[115]">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl max-w-md w-full overflow-hidden shadow-2xl border">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold block">Vault Authentication</span>
          <h3 class="font-serif text-xl font-bold">Owner Authentication Required</h3>
        </div>
        <button type="button" onclick="closeUnlockModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <div class="p-6 space-y-4 text-sm">
        <p class="text-xs opacity-85">
          Enter your <strong>Owner Password</strong> to view the password for <strong id="modalStaffName" class="text-[#DFB0ED]"></strong>:
        </p>

        <div id="modalError" class="hidden bg-rose-500/20 border border-rose-500 text-rose-400 px-3.5 py-2.5 rounded-xl text-xs font-bold"></div>

        <form id="unlockForm" class="space-y-4">
          <input type="hidden" id="modalTargetUserId">
          <div class="relative">
            <input type="password" id="ownerVerifyPwd" required placeholder="Enter your Owner password"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-2.5 pr-12 text-sm">
            <button type="button" onclick="toggleInputPassword('ownerVerifyPwd', 'modalEyeIcon')"
                    style="color: var(--text-muted);"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center hover:opacity-80">
              <svg id="modalEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>

          <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="closeUnlockModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
            <button type="submit" id="unlockSubmitBtn" class="owner-gold-pill px-5 py-2 rounded-full text-xs font-extrabold uppercase">
              Verify &amp; Show Password
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal 2: Owner Password Verification for Account Create / Revoke -->
  <div id="verifyModal" class="hidden fixed inset-0 bg-black/80 backdrop-blur-sm z-[115] flex items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl max-w-md w-full overflow-hidden shadow-2xl border">
      <div class="owner-table-head text-white px-6 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold block">Owner Security Verification</span>
          <h3 class="font-serif text-xl font-bold" id="verifyModalTitle">Verify Owner Password</h3>
        </div>
        <button type="button" onclick="closeVerifyModal()" class="text-sm font-bold px-2.5 py-1 rounded-full bg-white/10 hover:bg-white/20">X</button>
      </div>
      <div class="p-6 space-y-4 text-sm">
        <p class="text-xs opacity-85" id="verifyModalDesc">Enter your Owner password to authorize this action.</p>

        <div>
          <label class="block text-xs font-bold uppercase mb-1">Your Owner Password *</label>
          <div class="relative">
            <input type="password" id="verifyModalPasswordInput" placeholder="Enter your Owner password"
                   onkeydown="if(event.key==='Enter'){ event.preventDefault(); submitVerifiedAction(); }"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-2.5 pr-12 text-sm">
            <button type="button" onclick="toggleInputPassword('verifyModalPasswordInput', 'verifyModalEyeIcon')"
                    style="color: var(--text-muted);"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center hover:opacity-80">
              <svg id="verifyModalEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-1">
          <button type="button" onclick="closeVerifyModal()" class="px-4 py-2 rounded-full border text-xs font-bold">Cancel</button>
          <button type="button" onclick="submitVerifiedAction()" class="owner-gold-pill px-5 py-2 rounded-full text-xs font-extrabold uppercase">
            Confirm &amp; Proceed
          </button>
        </div>
      </div>
    </div>
  </div>

  <script>
    function applyBvTheme(theme) {
      document.documentElement.setAttribute('data-theme', theme);
      localStorage.setItem('bv_owner_theme', theme);
      const icon = document.getElementById('themeIcon');
      const label = document.getElementById('themeLabel');
      if (icon && label) {
        icon.textContent = theme === 'dark' ? 'Light' : 'Dark';
        label.textContent = 'Mode';
      }
    }
    function toggleBvTheme() {
      const current = document.documentElement.getAttribute('data-theme') || 'dark';
      applyBvTheme(current === 'dark' ? 'light' : 'dark');
    }
    applyBvTheme(localStorage.getItem('bv_owner_theme') || 'dark');

    const nextEmails = {
      front_desk: <?= json_encode($next_frontdesk_email) ?>,
      manager: <?= json_encode($next_manager_email) ?>,
      owner: <?= json_encode($next_owner_email) ?>
    };

    function updateEmailPreview() {
      const role = document.getElementById('roleSelect').value;
      document.getElementById('emailPreview').value = nextEmails[role] || nextEmails.front_desk;
    }

    function toggleInputPassword(inputId, iconId) {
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

    const fullNameInput = document.getElementById('fullNameInput');
    fullNameInput.addEventListener('input', function () {
      this.value = this.value.replace(/[0-9]/g, '');
    });

    const phoneInput = document.getElementById('phoneInput');
    phoneInput.addEventListener('input', function () {
      let digits = this.value.replace(/\D/g, '');
      if (!digits.startsWith('09')) {
        digits = '09' + digits.replace(/^0+/, '').replace(/^9/, '');
      }
      this.value = digits.slice(0, 11);
    });

    let pendingMode = null;
    let pendingUserId = null;

    function openVerifyModal(mode, userId = null, targetEmail = '') {
      if (mode === 'create') {
        const nameVal  = fullNameInput.value.trim();
        const phoneVal = phoneInput.value.trim();
        const passVal  = document.getElementById('createPwdInput').value;
        const role     = document.getElementById('roleSelect').value;
        const previewEmail = document.getElementById('emailPreview').value;

        if (!nameVal || /[0-9]/.test(nameVal)) {
          alert('Please enter a valid Full Name (letters only, no numbers).');
          fullNameInput.focus();
          return;
        }
        if (!/^09[0-9]{9}$/.test(phoneVal)) {
          alert('Phone Number must be exactly 11 digits starting with 09 (numbers only).');
          phoneInput.focus();
          return;
        }
        if (passVal.length < 6) {
          alert('Password must be at least 6 characters.');
          document.getElementById('createPwdInput').focus();
          return;
        }

        const roleTitles = {
          owner: 'Authorize New Owner Account',
          manager: 'Authorize New Manager Account',
          front_desk: 'Authorize New Front Desk Account'
        };
        document.getElementById('verifyModalTitle').textContent = roleTitles[role] || 'Authorize Account Creation';
        document.getElementById('verifyModalDesc').textContent =
          `Enter your Owner password to create ${previewEmail}.`;
      } else if (mode === 'revoke') {
        document.getElementById('verifyModalTitle').textContent = 'Authorize Account Revocation';
        document.getElementById('verifyModalDesc').textContent =
          `Enter your Owner password to permanently revoke ${targetEmail}.`;
      }

      pendingMode = mode;
      pendingUserId = userId;
      const input = document.getElementById('verifyModalPasswordInput');
      input.value = '';
      input.type = 'password';
      document.getElementById('verifyModal').classList.remove('hidden');
      setTimeout(() => input.focus(), 50);
    }

    function closeVerifyModal() {
      document.getElementById('verifyModal').classList.add('hidden');
      pendingMode = null;
      pendingUserId = null;
    }

    function submitVerifiedAction() {
      const pass = document.getElementById('verifyModalPasswordInput').value;
      if (!pass) {
        alert('Please enter your Owner password.');
        return;
      }
      if (pendingMode === 'create') {
        document.getElementById('createVerifyPassword').value = pass;
        document.getElementById('createStaffForm').submit();
      } else if (pendingMode === 'revoke' && pendingUserId) {
        document.getElementById('revokeVerifyPassword_' + pendingUserId).value = pass;
        document.getElementById('revokeForm_' + pendingUserId).submit();
      }
    }

    function openUnlockModal(userId, staffName) {
      document.getElementById('modalTargetUserId').value = userId;
      document.getElementById('modalStaffName').textContent = staffName;
      document.getElementById('ownerVerifyPwd').value = '';
      document.getElementById('ownerVerifyPwd').type = 'password';
      document.getElementById('modalError').classList.add('hidden');
      document.getElementById('unlockModal').classList.remove('hidden');
      setTimeout(() => document.getElementById('ownerVerifyPwd').focus(), 100);
    }

    function closeUnlockModal() {
      document.getElementById('unlockModal').classList.add('hidden');
    }

    function hideStaffPassword(userId, staffName) {
      const cell = document.getElementById('pwdCell-' + userId);
      const safeName = staffName.replace(/'/g, "\\'");
      cell.innerHTML = `
        <span style="background-color: var(--bg-secondary); border-color: var(--border-subtle);" class="font-mono text-xs px-3 py-1.5 rounded-lg border tracking-widest">••••••••</span>
        <button type="button"
                onclick="openUnlockModal(${userId}, '${safeName}')"
                class="owner-plum-btn hover:opacity-90 text-xs font-bold px-3.5 py-1.5 rounded-full uppercase tracking-wider shadow-sm transition inline-flex items-center gap-1.5">
          View
        </button>
      `;
    }

    document.getElementById('unlockForm').addEventListener('submit', async function (e) {
      e.preventDefault();
      const targetUserId = document.getElementById('modalTargetUserId').value;
      const ownerPwd     = document.getElementById('ownerVerifyPwd').value;
      const staffName    = document.getElementById('modalStaffName').textContent;
      const errBox       = document.getElementById('modalError');
      const btn          = document.getElementById('unlockSubmitBtn');

      errBox.classList.add('hidden');
      btn.disabled = true;
      btn.textContent = 'Verifying...';

      try {
        const body = new URLSearchParams({
          ajax: 'reveal_password',
          target_user_id: targetUserId,
          owner_password: ownerPwd
        });
        const res  = await fetch('/bella_vista/owner/manage_staff.php', { method: 'POST', body, cache: 'no-store' });
        const data = await res.json();

        if (data.success) {
          const cell = document.getElementById('pwdCell-' + targetUserId);
          const safeName = staffName.replace(/'/g, "\\'");
          const escPwd = String(data.password)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');

          cell.innerHTML = `
            <span class="font-mono text-xs font-bold bg-[#DFB0ED]/20 text-[#E9C6F5] px-3 py-1 rounded-full border border-[#DFB0ED]/35">${escPwd}</span>
            <button type="button"
                    onclick="hideStaffPassword(${targetUserId}, '${safeName}')"
                    class="owner-plum-btn hover:opacity-90 text-xs font-bold px-3 py-1 rounded-full transition">
              Hide
            </button>
          `;
          closeUnlockModal();
        } else {
          errBox.textContent = data.error || 'Verification failed.';
          errBox.classList.remove('hidden');
        }
      } catch (err) {
        errBox.textContent = 'Network error: ' + err.message;
        errBox.classList.remove('hidden');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Verify & Show Password';
      }
    });

    updateEmailPreview();
  </script>
</body>
</html>