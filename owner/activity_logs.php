<?php
require '../config/session.php';
startRoleSession('owner');
if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}

if (!empty($_SERVER['PATH_INFO'])) {
    header("Location: /bella_vista/owner/activity_logs.php");
    exit;
}

require '../config/db.php';

$roleFilter = $_GET['role'] ?? 'all';
$validRoles = ['all', 'owner', 'manager', 'front_desk', 'guest'];
if (!in_array($roleFilter, $validRoles, true)) {
    $roleFilter = 'all';
}

if ($roleFilter === 'all') {
    $logs = $pdo->query("
        SELECT l.*, u.full_name
        FROM activity_logs l
        LEFT JOIN users u ON l.user_id = u.user_id
        ORDER BY l.created_at DESC
        LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("
        SELECT l.*, u.full_name
        FROM activity_logs l
        LEFT JOIN users u ON l.user_id = u.user_id
        WHERE l.role = ?
        ORDER BY l.created_at DESC
        LIMIT 200
    ");
    $stmt->execute([$roleFilter]);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$unread_mgr_msgs = 0;
try {
    $unread_mgr_msgs = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE recipient_role = 'owner' AND is_read = 0")->fetchColumn();
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>System Activity Logs | Bella Vista Owner</title>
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
           class="owner-gold-pill px-4 py-2 rounded-full inline-flex items-center gap-2 shadow-sm">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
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
          Executive Security &amp; Compliance Trail &bull; Audit Log
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          System Audit &amp; <span class="italic font-medium text-[#E9C6F5]">Activity</span> Logs
        </h1>
        <p class="text-sm text-[#ECD5F5] mt-1.5 max-w-2xl">
          Chronological audit trail of logins, payment approvals, check-in/out operations, and executive actions.
        </p>
      </div>

      <div class="flex flex-col sm:items-end gap-3">
        <!-- Role Filter Pills -->
        <div class="inline-flex flex-wrap bg-black/20 backdrop-blur-md p-1 rounded-full border border-white/15 gap-1">
          <?php
            $filterLabels = [
              'all'        => 'All Logs',
              'owner'      => 'Owner',
              'manager'    => 'Manager',
              'front_desk' => 'Front Desk',
              'guest'      => 'Guest'
            ];
            foreach ($filterLabels as $fKey => $fText):
          ?>
            <a href="?role=<?= $fKey ?>"
               class="px-3.5 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider transition <?= $roleFilter === $fKey ? 'owner-gold-pill shadow' : 'text-white/85 hover:text-white' ?>">
              <?= $fText ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </header>

  <main class="portal-smooth-enter max-w-[1480px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex-1">
    <section class="owner-card rounded-3xl shadow-lg overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="p-6 border-b flex flex-wrap justify-between items-center gap-2">
        <div>
          <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Latest 200 Events</span>
          <h2 class="text-2xl md:text-3xl font-bold mt-0.5">Recorded System Actions</h2>
        </div>
        <span class="owner-gold-pill px-4 py-1.5 rounded-full text-xs font-extrabold uppercase tracking-wider">
          <?= count($logs) ?> Entries Displayed
        </span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="owner-table-head text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Timestamp</th>
              <th class="p-4">Role</th>
              <th class="p-4">User</th>
              <th class="p-4">Action</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-[var(--border-subtle)]">
            <?php if (empty($logs)): ?>
              <tr>
                <td colspan="4" style="color: var(--text-muted);" class="p-8 text-center">No activity logs recorded for this filter yet.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($logs as $l): ?>
                <?php
                  $r = strtolower($l['role'] ?? 'system');
                  $badgeClass = match ($r) {
                      'owner'      => 'bg-[#DFB0ED]/20 text-[#E9C6F5] border-[#DFB0ED]/35',
                      'manager'    => 'bg-[#7A0C91]/25 text-[#DFB0ED] border-[#B95ED1]/35',
                      'front_desk' => 'bg-sky-500/15 text-sky-400 border-sky-500/30',
                      'guest'      => 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30',
                      default      => 'bg-stone-500/15 text-stone-400 border-stone-500/30',
                  };
                ?>
                <tr class="hover:bg-white/5 transition">
                  <td style="color: var(--text-muted);" class="p-4 font-mono text-xs whitespace-nowrap"><?= htmlspecialchars($l['created_at']) ?></td>
                  <td class="p-4">
                    <span class="px-3 py-1 rounded-full text-xs font-bold uppercase border <?= $badgeClass ?>">
                      <?= htmlspecialchars(str_replace('_', ' ', $r)) ?>
                    </span>
                  </td>
                  <td class="p-4 font-semibold"><?= htmlspecialchars($l['full_name'] ?? 'Public / System') ?></td>
                  <td style="color: var(--text-secondary);" class="p-4"><?= htmlspecialchars($l['action']) ?></td>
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
  </script>
</body>
</html>