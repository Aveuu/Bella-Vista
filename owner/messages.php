<?php
ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require '../config/session.php';
startRoleSession('owner');
if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    if (isset($_GET['ajax']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']))) {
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

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS owner_manager_messages (
            msg_id INT AUTO_INCREMENT PRIMARY KEY,
            sender_id INT NOT NULL,
            sender_role ENUM('owner', 'manager') NOT NULL,
            recipient_role ENUM('owner', 'manager') NOT NULL,
            subject VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            read_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
} catch (Throwable $e) {}

if (isset($_GET['ajax']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']))) {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json');
    $act = $_POST['ajax'] ?? $_GET['ajax'] ?? '';

    try {
        if ($act === 'state') {
            $msgs = $pdo->query("
                SELECT m.*, u.full_name AS sender_name, u.email AS sender_email
                FROM owner_manager_messages m
                LEFT JOIN users u ON m.sender_id = u.user_id
                WHERE m.sender_role IN ('owner', 'manager')
                  AND m.recipient_role IN ('owner', 'manager')
                ORDER BY m.created_at DESC, m.msg_id DESC
                LIMIT 50
            ")->fetchAll(PDO::FETCH_ASSOC);

            $unread = 0;
            foreach ($msgs as $m) {
                if ($m['sender_role'] === 'manager' && $m['recipient_role'] === 'owner' && (int)$m['is_read'] === 0) {
                    $unread++;
                }
            }
            echo json_encode(['success' => true, 'messages' => $msgs, 'unread_count' => $unread]);
            exit;
        }

        if ($act === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $subject = trim($_POST['subject'] ?? '');
            $message = trim($_POST['message'] ?? '');
            if ($subject === '' || $message === '') {
                echo json_encode(['error' => 'Please enter both Subject and Message.']);
                exit;
            }

            $ins = $pdo->prepare("
                INSERT INTO owner_manager_messages (sender_id, sender_role, recipient_role, subject, message, is_read)
                VALUES (?, 'owner', 'manager', ?, ?, 0)
            ");
            $ins->execute([(int)$_SESSION['owner_id'], $subject, $message]);

            if (function_exists('logActivity')) {
                try {
                    logActivity($pdo, (int)$_SESSION['owner_id'], 'owner', "Owner sent message to Manager: {$subject}");
                } catch (Throwable $ignore) {}
            }

            echo json_encode(['success' => true]);
            exit;
        }

        if ($act === 'mark_read' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $msg_id = (int)($_POST['msg_id'] ?? 0);
            if ($msg_id > 0) {
                $pdo->prepare("UPDATE owner_manager_messages SET is_read = 1, read_at = NOW() WHERE msg_id = ? AND recipient_role = 'owner'")
                    ->execute([$msg_id]);
            }
            echo json_encode(['success' => true]);
            exit;
        }

        echo json_encode(['error' => 'Unknown action']);
    } catch (Throwable $e) {
        echo json_encode(['error' => 'Database Error: ' . $e->getMessage()]);
    }
    exit;
}

$unread_mgr_msgs = 0;
try {
    $unread_mgr_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE sender_role = 'manager' AND recipient_role = 'owner' AND is_read = 0")->fetchColumn();
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manager Messages | Bella Vista Owner</title>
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
      <!-- Brand Identity -->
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
           class="owner-gold-pill px-4 py-2 rounded-full inline-flex items-center gap-2 shadow-sm">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
          </svg>
          <span>Manager Messages</span>
          <span id="navUnreadMgrBadge" class="<?= $unread_mgr_msgs > 0 ? '' : 'hidden' ?> px-2 py-0.5 rounded-full bg-[#2B0236] text-[#E9C6F5] text-xs font-extrabold"><?= $unread_mgr_msgs ?></span>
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
          Executive Communications Channel &bull; Real-Time Sync
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          Executive Messages <span class="italic font-medium text-[#E9C6F5]">(Owner &harr; Manager)</span>
        </h1>
        <p class="text-sm text-[#ECD5F5] mt-1.5 max-w-2xl">
          Direct real-time communication channel with Resort Management for approvals, reports, and directives.
        </p>
      </div>

      <div class="flex flex-col sm:items-end gap-3">
        <div class="px-5 py-3 rounded-2xl border border-[#DFB0ED]/45 bg-black/20 backdrop-blur-md">
          <span class="block text-xs uppercase tracking-[0.22em] text-[#ECD5F5] font-bold">Active Role Portal</span>
          <span class="text-sm font-bold text-[#E9C6F5]">Owner Executive Workspace (Royal Aubergine Purple)</span>
        </div>

        <div class="flex items-center gap-2.5">
          <span id="omUnreadBadge"
                class="owner-gold-pill px-4 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow">
            <?= $unread_mgr_msgs ?> Unread
          </span>
          <a href="/bella_vista/owner/dashboard.php"
             class="px-4 py-1.5 rounded-full border border-white/25 bg-white/10 hover:bg-white/20 text-xs font-bold uppercase tracking-wider transition">
            &larr; Executive Desk
          </a>
        </div>
      </div>
    </div>
  </header>

  <main class="portal-smooth-enter max-w-[1480px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8 flex-1">

    <!-- Toast & Error Alerts -->
    <div id="omToast" class="hidden bg-emerald-900/90 border border-emerald-400/50 text-emerald-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"></div>
    <div id="omError" class="hidden bg-rose-900/90 border border-rose-400/50 text-rose-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"></div>

    <!-- 1. Compose Message / Reply to Manager -->
    <section id="composeCard" class="owner-card rounded-3xl shadow-lg overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">New Directive</span>
        <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Send Directive / Reply to Manager</h2>
        <p style="color: var(--text-secondary);" class="text-xs mt-0.5">Messages are delivered immediately to the Manager's Executive Inbox.</p>
      </div>

      <form id="omForm" class="p-7 space-y-5 text-sm">
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Subject *</label>
          <input type="text" id="omSubject" required placeholder="e.g. Weekend Promo Approval / Staff Schedule"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#DFB0ED] transition">
        </div>
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Message *</label>
          <textarea id="omMessage" rows="3" required placeholder="Write your message or reply for the Manager..."
                    style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#DFB0ED] transition"></textarea>
        </div>
        <div class="flex justify-end">
          <button type="submit" id="omSendBtn"
                  class="owner-gold-pill hover:opacity-95 font-bold px-7 py-3 rounded-full text-xs uppercase tracking-[0.16em] shadow-lg transition cursor-pointer">
            Send to Manager
          </button>
        </div>
      </form>
    </section>

    <!-- 2. Messages & Reports from Resort Manager Inbox Table -->
    <section id="inboxSection" class="owner-card rounded-3xl shadow-lg overflow-hidden">
      <div class="owner-table-head text-white px-7 py-5 flex flex-wrap justify-between items-center gap-3">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold">Incoming Reports</span>
          <h2 class="text-2xl font-bold text-white mt-0.5">Messages &amp; Reports from Resort Manager</h2>
          <p class="text-xs text-[#ECD5F5] mt-0.5">Direct messages and replies sent by Management &bull; Click Mark as Read or Reply</p>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider border-b border-[var(--border-subtle)]">
            <tr>
              <th class="p-4">Date &amp; Time</th>
              <th class="p-4">From</th>
              <th class="p-4">Subject &amp; Message</th>
              <th class="p-4">Status</th>
              <th class="p-4 text-right">Action</th>
            </tr>
          </thead>
          <tbody id="omInboxTableBody" class="divide-y divide-[var(--border-subtle)]">
            <tr>
              <td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">Loading manager messages...</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 3. Full Conversation Thread -->
    <section id="threadSection" class="owner-card rounded-3xl shadow-lg overflow-hidden">
      <div class="owner-table-head text-white px-7 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E9C6F5] font-bold">Complete History</span>
          <h2 class="text-2xl font-bold text-white">Full Message Thread (Sent &amp; Received)</h2>
        </div>
        <span class="text-xs text-[#E9C6F5] font-semibold flex items-center gap-1.5">
          <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
          Real-time sync
        </span>
      </div>
      <div id="omThreadBody" class="p-7 space-y-4">
        <p style="color: var(--text-muted);" class="text-xs text-center">Loading messages...</p>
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

  <script>
    // === THEME SWITCHER (Synced across all Owner Portal pages) ===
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

    function showToast(msg) {
      const el = document.getElementById('omToast');
      el.textContent = msg;
      el.classList.remove('hidden');
      setTimeout(() => el.classList.add('hidden'), 3500);
    }

    function showError(msg) {
      const el = document.getElementById('omError');
      el.textContent = msg;
      el.classList.remove('hidden');
    }

    function esc(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function replyToSubject(subj) {
      const cleanSubj = subj.startsWith('Re: ') ? subj : 'Re: ' + subj;
      document.getElementById('omSubject').value = cleanSubj;
      document.getElementById('composeCard').scrollIntoView({ behavior: 'smooth' });
      document.getElementById('omMessage').focus();
    }

    document.getElementById('omForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      document.getElementById('omError').classList.add('hidden');

      const subject = document.getElementById('omSubject').value.trim();
      const message = document.getElementById('omMessage').value.trim();
      const btn     = document.getElementById('omSendBtn');
      if (!subject || !message) return;

      btn.disabled = true;
      btn.textContent = 'Sending...';

      try {
        const body = new URLSearchParams({ ajax: 'send', subject, message });
        const res  = await fetch('/bella_vista/owner/messages.php', { method: 'POST', body });
        const raw  = await res.text();
        let data;
        try {
          data = JSON.parse(raw);
        } catch (parseErr) {
          showError('Server returned unexpected response: ' + raw);
          return;
        }

        if (data.success) {
          document.getElementById('omSubject').value = '';
          document.getElementById('omMessage').value = '';
          showToast('✓ Message sent to Manager!');
          await loadMessages();
        } else {
          showError(data.error || 'Failed to send message.');
        }
      } catch (err) {
        showError('Network error: ' + err.message);
      } finally {
        btn.disabled = false;
        btn.textContent = 'Send to Manager';
      }
    });

    async function markAsRead(msgId) {
      const body = new URLSearchParams({ ajax: 'mark_read', msg_id: msgId });
      await fetch('/bella_vista/owner/messages.php', { method: 'POST', body });
      loadMessages();
    }

    async function loadMessages() {
      try {
        const res  = await fetch('/bella_vista/owner/messages.php?ajax=state&t=' + Date.now(), { cache: 'no-store' });
        const data = await res.json();
        if (!data.success) {
          if (data.error) showError(data.error);
          return;
        }

        document.getElementById('omUnreadBadge').textContent = `${data.unread_count} Unread`;
        const navBadge = document.getElementById('navUnreadMgrBadge');
        if (navBadge) {
          if (Number(data.unread_count) > 0) {
            navBadge.textContent = data.unread_count;
            navBadge.classList.remove('hidden');
          } else {
            navBadge.classList.add('hidden');
          }
        }

        const incomingMsgs = data.messages.filter(m => m.sender_role === 'manager' && m.recipient_role === 'owner');
        const inboxBody = document.getElementById('omInboxTableBody');

        if (!incomingMsgs.length) {
          inboxBody.innerHTML = `<tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">No messages or replies from the Manager yet.</td></tr>`;
        } else {
          inboxBody.innerHTML = incomingMsgs.map(m => {
            const isUnread = Number(m.is_read) === 0;
            const safeSubjAttr = esc(m.subject).replace(/'/g, "\\'");
            return `
              <tr class="${isUnread ? 'bg-[#7A0C91]/15' : 'hover:bg-white/5'} transition">
                <td style="color: var(--text-muted);" class="p-4 text-xs whitespace-nowrap">${esc(m.created_at)}</td>
                <td class="p-4">
                  <span style="color: var(--accent-primary);" class="font-bold">${esc(m.sender_name || 'Bella Vista Manager')}</span><br>
                  <span style="color: var(--text-muted);" class="text-xs font-mono">${esc(m.sender_email || 'manager@bellavista.com')}</span>
                </td>
                <td class="p-4">
                  <p class="font-bold">${esc(m.subject)}</p>
                  <p style="color: var(--text-secondary);" class="text-xs whitespace-pre-line mt-0.5">${esc(m.message)}</p>
                </td>
                <td class="p-4">
                  ${isUnread
                    ? '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-[#DFB0ED]/20 text-[#E9C6F5] border border-[#DFB0ED]/35">Unread</span>'
                    : '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">✓ Read</span>'}
                </td>
                <td class="p-4 text-right space-x-2 whitespace-nowrap">
                  ${isUnread
                    ? `<button type="button" onclick="markAsRead(${m.msg_id})" class="owner-plum-btn hover:opacity-90 text-xs font-bold px-3.5 py-1.5 rounded-full transition">Mark as Read</button>`
                    : ''}
                  <button type="button" onclick="replyToSubject('${safeSubjAttr}')" class="owner-gold-pill text-xs font-extrabold px-3.5 py-1.5 rounded-full hover:opacity-95 transition">
                    Reply
                  </button>
                </td>
              </tr>
            `;
          }).join('');
        }

        const box = document.getElementById('omThreadBody');
        if (!data.messages.length) {
          box.innerHTML = `<p style="color: var(--text-muted);" class="text-xs text-center py-4">No messages between Owner and Manager yet.</p>`;
          return;
        }

        const omOnlyMsgs = data.messages.filter(m => ['owner', 'manager'].includes(m.sender_role) && ['owner', 'manager'].includes(m.recipient_role));
        box.innerHTML = omOnlyMsgs.map(m => {
          const isIncoming = m.recipient_role === 'owner';
          const isUnread   = isIncoming && Number(m.is_read) === 0;
          const senderTag  = m.sender_role === 'owner'
            ? `Owner (${esc(m.sender_email || 'owner@bellavista.com')})`
            : `Manager (${esc(m.sender_email || 'manager@bellavista.com')})`;

          const cardStyle = isIncoming
            ? (isUnread
                ? 'background-color: rgba(122, 12, 145, 0.14); border-color: rgba(223, 176, 237, 0.45);'
                : 'background-color: var(--bg-secondary); border-color: var(--border-subtle);')
            : 'background-color: rgba(94, 6, 112, 0.10); border-color: rgba(223, 176, 237, 0.30);';

          return `
            <div style="${cardStyle}" class="p-5 rounded-2xl border transition">
              <div class="flex flex-wrap justify-between items-center gap-2 mb-1.5">
                <span style="color: ${m.sender_role === 'owner' ? 'var(--accent-primary)' : 'var(--accent-gold)'};" class="text-xs font-bold uppercase tracking-wider">
                  From: ${senderTag}
                </span>
                <span style="color: var(--text-muted);" class="text-xs">${esc(m.created_at)}</span>
              </div>
              <p class="font-bold text-base">${esc(m.subject)}</p>
              <p style="color: var(--text-secondary);" class="text-sm whitespace-pre-line mt-1 leading-relaxed">${esc(m.message)}</p>
              <div class="mt-3 flex items-center justify-between">
                <span class="text-xs ${Number(m.is_read) === 1 ? 'text-emerald-400 font-semibold' : 'text-[#E9C6F5] font-semibold'}">
                  ${Number(m.is_read) === 1 ? `✓ Read (${esc(m.read_at || '')})` : '● Unread'}
                </span>
              </div>
            </div>
          `;
        }).join('');
      } catch (err) {
        console.error(err);
      }
    }

    loadMessages();
    setInterval(loadMessages, 2000);
  </script>
</body>
</html>