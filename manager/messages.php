<?php
require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}
if (!empty($_SERVER['PATH_INFO'])) {
    header("Location: /bella_vista/manager/messages.php");
    exit;
}

require '../config/db.php';
require '../config/activity_log.php';
date_default_timezone_set('Asia/Manila');

// Ensure staff_status & staff_note columns exist on guest_messages
try {
    $gmCols = $pdo->query("SHOW COLUMNS FROM guest_messages")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('staff_status', $gmCols, true)) {
        $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_status VARCHAR(30) NULL AFTER status");
    }
    if (!in_array('staff_note', $gmCols, true)) {
        $pdo->exec("ALTER TABLE guest_messages ADD COLUMN staff_note TEXT NULL AFTER staff_status");
    }
} catch (Throwable $e) {}

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'notify_staff') {
    $booking_ref = trim($_POST['booking_ref'] ?? '');
    $title       = trim($_POST['title'] ?? '');
    $body        = trim($_POST['body'] ?? '');
    $msg_id      = (int)($_POST['message_id'] ?? 0);

    if (!$title || !$body) {
        $error = "Please enter both a notification title and instructions for the staff.";
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO staff_notifications (sender_id, target_role, booking_ref, title, body)
            VALUES (?, 'front_desk', ?, ?, ?)
        ");
        $stmt->execute([$_SESSION['staff_id'], $booking_ref ?: null, $title, $body]);

        if ($msg_id > 0) {
            $pdo->prepare("UPDATE guest_messages SET status = 'forwarded', forwarded_at = NOW() WHERE message_id = ?")->execute([$msg_id]);
        }

        logActivity($pdo, $_SESSION['staff_id'], 'manager', "Sent Staff notification: {$title}");
        $success = "Notification sent to Staff.";
    }
}

$messages = $pdo->query("
    SELECT gm.*,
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

$sent_notifs = $pdo->query("SELECT * FROM staff_notifications ORDER BY notif_id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Guest Messages &amp; Staff Alerts | Bella Vista Hotel &amp; Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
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
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.35s ease, color 0.35s ease;
    }
    h1, h2, h3, .font-serif { font-family: 'Cormorant Garamond', serif; }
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
    .mgr-primary-btn {
      background: linear-gradient(90deg, #591B36 0%, #7D2A4E 100%);
      color: #FFFFFF;
    }
    .mgr-cta-rose {
      background: linear-gradient(90deg, #E5A0B6 0%, #E2B488 100%);
      color: #260A16;
    }
    .filter-pill-active {
      background: linear-gradient(90deg, #E5A0B6 0%, #E2B488 100%);
      color: #260A16;
      border-color: transparent;
    }
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- Unified Manager Navigation -->
  <?php include __DIR__ . '/_nav.php'; ?>

  <!-- Editorial Header Strip -->
  <header class="mgr-header-gradient text-white border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-9 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div>
        <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E2B488] font-bold mb-1.5">
          <span class="w-2 h-2 rounded-full bg-[#E5A0B6] animate-pulse"></span>
          Concierge &amp; Staff Dispatch &bull; Live Sync
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          Guest Messages &amp; <span class="italic font-medium text-[#E2B488]">Staff Alerts</span>
        </h1>
        <p class="text-sm text-white/85 mt-1.5">
          Organized by Guest &amp; Booking Reference — track Staff replies (On the Way, Not Available, Delivered) in real time.
        </p>
      </div>
      <span class="inline-flex items-center gap-2 self-start md:self-auto px-4 py-2 rounded-full border border-emerald-400/35 bg-emerald-500/15 text-emerald-200 text-xs font-bold uppercase tracking-wider">
        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-ping"></span>
        Live Staff Reply Sync
      </span>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-10 flex-1">
    <?php if ($success): ?>
      <div class="bg-emerald-950 border border-emerald-500 text-emerald-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="bg-rose-950 border border-rose-500 text-rose-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Send Notification to Staff -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Staff Dispatch</span>
        <h2 class="text-3xl font-bold mt-0.5">Notify Staff</h2>
        <p style="color: var(--text-secondary);" class="text-sm mt-0.5">Send operational instructions, VIP arrival notes, or guest requests directly to the Staff portal.</p>
      </div>

      <form method="POST" id="notifyForm" class="p-7 grid md:grid-cols-2 gap-5 text-sm">
        <input type="hidden" name="action" value="notify_staff">
        <input type="hidden" name="message_id" id="notif_msg_id" value="0">

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Alert Title *</label>
          <input type="text" name="title" id="notif_title" required placeholder="e.g. Early Check-In Approved for Room A"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition">
        </div>
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Related Booking Ref (Optional)</label>
          <input type="text" name="booking_ref" id="notif_ref" placeholder="e.g. BV-20261120-B4128"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition">
        </div>
        <div class="md:col-span-2">
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Instructions for Staff *</label>
          <textarea name="body" id="notif_body" rows="3" required placeholder="Write clear instructions for Staff..."
                    style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition"></textarea>
        </div>
        <div class="md:col-span-2 flex justify-end">
          <button type="submit" class="mgr-primary-btn hover:opacity-95 font-bold px-7 py-3 rounded-full text-xs uppercase tracking-[0.18em] shadow-lg transition">
            Notify to Staff
          </button>
        </div>
      </form>
    </section>

    <!-- Incoming Guest Messages (Grouped by Guest / Booking Ref + Live Staff Replies) -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="mgr-table-head text-white px-7 py-5 space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
          <div>
            <span class="text-xs uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Organized Per Guest Thread</span>
            <h2 class="text-3xl font-bold text-[#E2B488] mt-0.5">Guest Messages &amp; Staff Progress Inbox</h2>
          </div>

          <!-- Search Box -->
          <div class="w-full lg:w-80">
            <input type="text" id="mgrGuestSearchInput" oninput="renderGroupedGuestThreads()"
                   placeholder="Search guest name, room, ref, or item..."
                   class="w-full bg-black/25 border border-white/20 text-white placeholder-white/55 rounded-full px-4 py-2 text-xs focus:outline-none focus:border-[#E2B488]">
          </div>
        </div>

        <!-- Status Filter Tabs -->
        <div class="flex flex-wrap items-center gap-2 text-xs font-bold" id="mgrFilterTabs">
          <button type="button" data-filter="all" onclick="setMgrThreadFilter('all')"
                  class="mgr-filter-btn filter-pill-active px-3.5 py-1.5 rounded-full border border-white/20 uppercase tracking-wider transition">
            All Guests (<span id="cnt-all">0</span>)
          </button>
          <button type="button" data-filter="needs_dispatch" onclick="setMgrThreadFilter('needs_dispatch')"
                  class="mgr-filter-btn px-3.5 py-1.5 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 uppercase tracking-wider transition">
            Needs Dispatch (<span id="cnt-needs_dispatch">0</span>)
          </button>
          <button type="button" data-filter="on_the_way" onclick="setMgrThreadFilter('on_the_way')"
                  class="mgr-filter-btn px-3.5 py-1.5 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 uppercase tracking-wider transition">
            On the Way (<span id="cnt-on_the_way">0</span>)
          </button>
          <button type="button" data-filter="not_available" onclick="setMgrThreadFilter('not_available')"
                  class="mgr-filter-btn px-3.5 py-1.5 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 uppercase tracking-wider transition">
            Not Available / Replied (<span id="cnt-not_available">0</span>)
          </button>
          <button type="button" data-filter="delivered" onclick="setMgrThreadFilter('delivered')"
                  class="mgr-filter-btn px-3.5 py-1.5 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 uppercase tracking-wider transition">
            Delivered (<span id="cnt-delivered">0</span>)
          </button>
        </div>
      </div>

      <div id="groupedGuestThreadsContainer" class="p-6 space-y-4">
        <p style="color: var(--text-muted);" class="text-center text-sm py-4">Loading organized guest threads...</p>
      </div>
    </section>

    <!-- Sent Notifications Log -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="p-6 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Dispatch Log</span>
        <h2 class="text-3xl font-bold mt-0.5">Recent Notifications Sent to Staff</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="mgr-table-head text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Sent At</th>
              <th class="p-4">Ref</th>
              <th class="p-4">Title &amp; Message</th>
              <th class="p-4">Staff Status &amp; Reply</th>
            </tr>
          </thead>
          <tbody id="mgrSentNotifsBody" class="divide-y divide-[var(--border-subtle)]">
            <?php foreach ($sent_notifs as $n): ?>
              <?php
                $actTaken = $n['action_taken'] ?? '';
                if ($actTaken === 'delivered') {
                    $stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-sky-500/20 text-sky-500 dark:text-sky-300">Delivered</span>';
                } elseif ($actTaken === 'on_the_way') {
                    $stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">On the Way</span>';
                } elseif ($actTaken === 'not_available') {
                    $stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-rose-500/20 text-rose-600 dark:text-rose-400">Not Available</span>';
                } elseif (!empty($n['is_read'])) {
                    $stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">Acknowledged</span>';
                } else {
                    $stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-amber-500/20 text-amber-600 dark:text-amber-400">Unread</span>';
                }
              ?>
              <tr>
                <td style="color: var(--text-muted);" class="p-4 text-xs font-medium whitespace-nowrap">
                  <?= date('M d, Y h:i A', strtotime($n['created_at'])) ?>
                </td>
                <td style="color: var(--accent-primary);" class="p-4 font-mono text-xs font-bold"><?= htmlspecialchars($n['booking_ref'] ?: '—') ?></td>
                <td class="p-4">
                  <p class="font-bold"><?= htmlspecialchars($n['title']) ?></p>
                  <p style="color: var(--text-secondary);" class="text-xs whitespace-pre-line"><?= htmlspecialchars($n['body']) ?></p>
                </td>
                <td class="p-4">
                  <?= $stPill ?>
                  <?php if (!empty($n['acknowledged_at'])): ?>
                    <div style="color: var(--text-muted);" class="text-xs mt-1">
                      <?= date('M d, Y h:i A', strtotime($n['acknowledged_at'])) ?>
                    </div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($sent_notifs)): ?>
              <tr><td colspan="4" style="color: var(--text-muted);" class="p-6 text-center">No notifications sent yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <footer class="bg-[#1B0911] text-white/80 border-t border-white/10 mt-12">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
      <div class="flex items-center gap-3">
        <div class="w-8 h-8 rounded-full border border-[#E2B488]/70 flex items-center justify-center">
          <span class="font-serif font-bold text-[#E2B488] text-xs">BV</span>
        </div>
        <span class="font-serif text-base font-bold tracking-[0.16em] text-white">BELLA VISTA &bull; MANAGER PORTAL</span>
      </div>
      <p class="text-white/60">&copy; <?= date('Y') ?> Bella Vista Hotel &amp; Events Place. Operations Suite.</p>
    </div>
  </footer>

  <!-- Centered Custom Notification Modal -->
<div id="mgrCenterPopup" class="hidden fixed inset-0 z-[120] items-center justify-center bg-black/75 backdrop-blur-sm p-4">
  <div id="mgrPopupCard" class="relative w-full max-w-md rounded-3xl shadow-2xl border border-amber-400/50 bg-[#261115] text-white p-7 text-center space-y-4">
    <div id="mgrPopupBadge" class="w-12 h-12 mx-auto rounded-full flex items-center justify-center text-lg font-bold bg-amber-500/20 border border-amber-400 text-amber-300">
      ✓
    </div>
    <span id="mgrPopupSub" class="block text-xs uppercase tracking-[0.24em] font-bold text-amber-300">
      Staff Dispatched
    </span>
    <h3 id="mgrPopupTitle" class="font-serif text-2xl font-bold">Notification Sent</h3>
    <p id="mgrPopupBody" class="text-sm text-white/85 leading-relaxed whitespace-pre-line"></p>
    <button type="button" onclick="closeMgrCenterPopup()"
            class="bg-gradient-to-r from-amber-300 to-amber-200 text-[#261115] font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow-lg hover:opacity-95 transition">
      Acknowledge
    </button>
  </div>
</div>

<script>
let allGuestMessagesData = <?= json_encode($messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let currentMgrFilter = 'all';
const openThreadKeys = new Set();

function showMgrCenterPopup(title, body, isError = false) {
  const modal = document.getElementById('mgrCenterPopup');
  const card  = document.getElementById('mgrPopupCard');
  const badge = document.getElementById('mgrPopupBadge');
  const sub   = document.getElementById('mgrPopupSub');

  if (!modal) return;

  if (isError) {
    card.className  = 'relative w-full max-w-md rounded-3xl shadow-2xl border border-rose-400/50 bg-rose-950 text-white p-7 text-center space-y-4';
    badge.className = 'w-12 h-12 mx-auto rounded-full flex items-center justify-center text-lg font-bold bg-rose-500/20 border border-rose-400 text-rose-300';
    badge.textContent = '!';
    sub.className   = 'block text-xs uppercase tracking-[0.24em] font-bold text-rose-300';
    sub.textContent = 'Manager Alert';
  } else {
    card.className  = 'relative w-full max-w-md rounded-3xl shadow-2xl border border-amber-400/50 bg-[#261115] text-white p-7 text-center space-y-4';
    badge.className = 'w-12 h-12 mx-auto rounded-full flex items-center justify-center text-lg font-bold bg-amber-500/20 border border-amber-400 text-amber-300';
    badge.textContent = '✓';
    sub.className   = 'block text-xs uppercase tracking-[0.24em] font-bold text-amber-300';
    sub.textContent = 'Staff Dispatched';
  }

  document.getElementById('mgrPopupTitle').textContent = title;
  document.getElementById('mgrPopupBody').textContent  = body;

  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeMgrCenterPopup() {
  const modal = document.getElementById('mgrCenterPopup');
  if (!modal) return;
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function applyBvTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  localStorage.setItem('bv_theme', theme);
  const icon = document.getElementById('themeIcon');
  const label = document.getElementById('themeLabel');
  if (icon && label) {
    icon.textContent = theme === 'dark' ? 'Light' : 'Dark';
    label.textContent = 'Mode';
  }
}
function toggleBvTheme() {
  applyBvTheme((document.documentElement.getAttribute('data-theme') || 'light') === 'dark' ? 'light' : 'dark');
}
applyBvTheme(localStorage.getItem('bv_theme') || 'light');

function setMgrThreadFilter(filterKey) {
  currentMgrFilter = filterKey;
  document.querySelectorAll('.mgr-filter-btn').forEach(btn => {
    if (btn.dataset.filter === filterKey) {
      btn.classList.add('filter-pill-active');
      btn.classList.remove('bg-white/10');
    } else {
      btn.classList.remove('filter-pill-active');
      btn.classList.add('bg-white/10');
    }
  });
  renderGroupedGuestThreads();
}

function toggleGuestThread(groupKey) {
  if (openThreadKeys.has(groupKey)) {
    openThreadKeys.delete(groupKey);
  } else {
    openThreadKeys.add(groupKey);
  }
  renderGroupedGuestThreads();
}

function getStaffReplyBadgeHtml(m) {
  const stStaff = (m.staff_status || '').toLowerCase();
  if (stStaff === 'delivered') {
    return `<span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-sky-500/20 text-sky-400 border border-sky-400/40">Staff: Delivered</span>`;
  }
  if (stStaff === 'on_the_way') {
    return `<span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-emerald-500/20 text-emerald-400 border border-emerald-400/40">Staff: On the Way</span>`;
  }
  if (stStaff === 'not_available') {
    return `<span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-rose-500/20 text-rose-400 border border-rose-400/40">Staff: Not Available</span>`;
  }
  if (stStaff === 'replied') {
    return `<span class="px-3 py-0.5 rounded-full text-[11px] font-extrabold uppercase bg-purple-500/20 text-purple-300 border border-purple-400/40">Guest Replied</span>`;
  }
  if (m.status === 'forwarded') {
    return `<span class="px-3 py-0.5 rounded-full text-[11px] font-bold uppercase bg-amber-500/15 text-amber-400 border border-amber-400/30">Awaiting Staff Action</span>`;
  }
  return '';
}

function renderGroupedGuestThreads() {
  const container = document.getElementById('groupedGuestThreadsContainer');
  if (!container) return;

  const query = (document.getElementById('mgrGuestSearchInput')?.value || '').trim().toLowerCase();

  // Group messages by booking_ref (or guest_email if no booking_ref)
  const groupsMap = new Map();
  for (const m of allGuestMessagesData) {
    const key = (m.booking_ref && m.booking_ref.trim() !== '')
      ? m.booking_ref.trim()
      : ('EMAIL:' + (m.guest_email || 'unknown').toLowerCase());

    if (!groupsMap.has(key)) {
      groupsMap.set(key, {
        key,
        booking_ref: m.booking_ref || 'General Inquiry',
        room_code: m.room_code || '',
        guest_name: m.guest_name || 'Guest',
        guest_email: m.guest_email || '',
        items: []
      });
    }
    const grp = groupsMap.get(key);
    if (!grp.room_code && m.room_code) grp.room_code = m.room_code;
    grp.items.push(m);
  }

  const allGroups = Array.from(groupsMap.values());

  // Compute filter counts across groups
  let cAll = allGroups.length;
  let cNeeds = 0, cOtw = 0, cNa = 0, cDel = 0;

  allGroups.forEach(g => {
    const hasNeeds = g.items.some(i => i.status !== 'forwarded');
    const hasOtw   = g.items.some(i => i.staff_status === 'on_the_way');
    const hasNa    = g.items.some(i => i.staff_status === 'not_available' || i.staff_status === 'replied');
    const hasDel   = g.items.some(i => i.staff_status === 'delivered');

    if (hasNeeds) cNeeds++;
    if (hasOtw)   cOtw++;
    if (hasNa)    cNa++;
    if (hasDel)   cDel++;
  });

  document.getElementById('cnt-all').textContent = cAll;
  document.getElementById('cnt-needs_dispatch').textContent = cNeeds;
  document.getElementById('cnt-on_the_way').textContent = cOtw;
  document.getElementById('cnt-not_available').textContent = cNa;
  document.getElementById('cnt-delivered').textContent = cDel;

  // Apply filter & search
  const filteredGroups = allGroups.filter(g => {
    if (currentMgrFilter === 'needs_dispatch' && !g.items.some(i => i.status !== 'forwarded')) return false;
    if (currentMgrFilter === 'on_the_way' && !g.items.some(i => i.staff_status === 'on_the_way')) return false;
    if (currentMgrFilter === 'not_available' && !g.items.some(i => i.staff_status === 'not_available' || i.staff_status === 'replied')) return false;
    if (currentMgrFilter === 'delivered' && !g.items.some(i => i.staff_status === 'delivered')) return false;

    if (query !== '') {
      const hay = [
        g.guest_name,
        g.guest_email,
        g.booking_ref,
        g.room_code,
        ...g.items.map(i => `${i.subject} ${i.message} ${i.staff_note || ''}`)
      ].join(' ').toLowerCase();
      if (!hay.includes(query)) return false;
    }
    return true;
  });

  if (filteredGroups.length === 0) {
    container.innerHTML = `<p style="color: var(--text-muted);" class="text-center text-sm py-6">No matching guest requests found.</p>`;
    return;
  }

  // Auto-open the first thread on initial render if none opened yet
  if (openThreadKeys.size === 0 && filteredGroups.length > 0) {
    openThreadKeys.add(filteredGroups[0].key);
  }

  container.innerHTML = filteredGroups.map(g => {
    const isOpen = openThreadKeys.has(g.key);
    const unreadCnt = g.items.filter(i => i.status !== 'forwarded').length;
    const latest = g.items[0];
    const latestStaffBadge = getStaffReplyBadgeHtml(latest);

    const itemsHtml = g.items.map(m => {
      const isForwarded = m.status === 'forwarded';
      const isFoodOrder = /filipino food order/i.test(m.subject || '');
      const staffBadge  = getStaffReplyBadgeHtml(m);
      const staffNoteBox = m.staff_note ? `
        <div class="mt-2.5 p-3 rounded-xl border ${m.staff_status === 'not_available' ? 'bg-rose-500/10 border-rose-500/35 text-rose-300' : 'bg-emerald-500/10 border-emerald-500/35 text-emerald-300'} text-xs">
          <span class="font-extrabold uppercase tracking-wider block text-[10px]">Staff Reply / Note to Guest:</span>
          <p class="mt-0.5 font-medium">${escapeMgrHtml(m.staff_note)}</p>
        </div>
      ` : '';

      const cleanSub = String(m.subject || '').replace(/^(Guest Request:\s*)+/i, '').trim();
      const alertTitle = 'Guest Request: ' + cleanSub;
      const alertBody  = `Guest ${m.guest_name} wrote:\n${m.message}`;

      const actionArea = isForwarded
        ? `<div class="flex flex-col items-end gap-1 shrink-0">
             <span class="px-3.5 py-1 rounded-full text-[11px] font-bold uppercase tracking-wider bg-emerald-500/20 text-emerald-500">
               Sent to Staff
             </span>
             ${m.forwarded_at ? `<span style="color: var(--text-muted);" class="text-[11px]">${escapeMgrHtml(m.forwarded_at)}</span>` : ''}
           </div>`
        : `<button type="button" onclick="forwardToStaff(this)"
                   data-message-id="${Number(m.message_id)}"
                   data-booking-ref="${escapeMgrHtml(m.booking_ref || '')}"
                   data-title="${escapeMgrHtml(alertTitle)}"
                   data-body="${escapeMgrHtml(alertBody)}"
                   class="mgr-cta-rose px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider hover:opacity-95 transition shadow-sm shrink-0">
             ${isFoodOrder ? 'Approve & Send to Staff' : 'Notify Staff'}
           </button>`;

      return `
        <div id="msg-card-${Number(m.message_id)}" style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
             class="p-4 rounded-2xl border flex flex-col md:flex-row md:items-start md:justify-between gap-4 ${!isForwarded ? 'ring-1 ring-amber-400/40' : ''}">
          <div class="space-y-1 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase ${!isForwarded ? 'bg-amber-500/20 text-amber-500' : 'bg-emerald-500/15 text-emerald-500'}">
                ${isForwarded ? 'Dispatched' : (isFoodOrder ? 'Order Needs Review' : 'New Request')}
              </span>
              ${staffBadge}
              <span class="font-bold text-sm">${escapeMgrHtml(m.subject)}</span>
              <span style="color: var(--text-muted);" class="text-xs">&bull; ${escapeMgrHtml(m.created_at)}</span>
            </div>
            <p style="color: var(--text-secondary);" class="text-sm pt-1 whitespace-pre-line leading-relaxed">${escapeMgrHtml(m.message)}</p>
            ${staffNoteBox}
          </div>
          ${actionArea}
        </div>
      `;
    }).join('');

    return `
      <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
           class="rounded-2xl border overflow-hidden transition">
        <!-- Guest Summary Header Bar (Click to Expand/Collapse) -->
        <button type="button" onclick="toggleGuestThread('${escapeMgrHtml(g.key)}')"
                class="w-full px-5 py-4 flex flex-wrap items-center justify-between gap-3 text-left hover:bg-white/5 transition">
          <div class="flex flex-wrap items-center gap-2.5">
            <span class="w-8 h-8 rounded-full bg-[#6E2543] text-white font-bold text-xs flex items-center justify-center shrink-0">
              ${escapeMgrHtml((g.guest_name || 'G').charAt(0).toUpperCase())}
            </span>
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-bold text-base">${escapeMgrHtml(g.guest_name)}</span>
                ${g.room_code ? `<span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#6E2543] text-white">${escapeMgrHtml(g.room_code)}</span>` : ''}
                <span style="color: var(--accent-primary);" class="font-mono text-xs font-bold">${escapeMgrHtml(g.booking_ref)}</span>
              </div>
              <p style="color: var(--text-muted);" class="text-xs">
                ${escapeMgrHtml(g.guest_email)} &bull; Latest: "${escapeMgrHtml(latest.message.slice(0, 60))}${latest.message.length > 60 ? '...' : ''}"
              </p>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            ${unreadCnt > 0
              ? `<span class="px-3 py-1 rounded-full text-xs font-extrabold uppercase bg-amber-500 text-[#1B0911]">${unreadCnt} Unsent</span>`
              : `<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-500">All Dispatched</span>`}
            ${latestStaffBadge}
            <span style="border-color: var(--border-subtle);" class="px-3 py-1 rounded-full border text-xs font-bold">
              ${g.items.length} ${g.items.length === 1 ? 'Message' : 'Messages'} ${isOpen ? '▲' : '▼'}
            </span>
          </div>
        </button>

        <!-- Collapsible Request Thread -->
        <div class="${isOpen ? 'block' : 'hidden'} px-5 pb-5 pt-2 space-y-3 border-t border-[var(--border-subtle)]">
          ${itemsHtml}
        </div>
      </div>
    `;
  }).join('');
}

function forwardToStaff(button) {
  const msgId = Number(button.dataset.messageId) || 0;
  const ref = button.dataset.bookingRef || '';
  const title = button.dataset.title || '';
  const body = button.dataset.body || '';
  const cleanTitle = String(title || '').replace(/^(Guest Request:\s*)+/i, 'Guest Request: ');
  document.getElementById('notif_msg_id').value = msgId;
  document.getElementById('notif_ref').value    = ref;
  document.getElementById('notif_title').value  = cleanTitle;
  document.getElementById('notif_body').value   = body;
  document.getElementById('notifyForm').scrollIntoView({ behavior: 'smooth' });
  document.getElementById('notif_body').focus();
}

document.getElementById('notifyForm').addEventListener('submit', async function (e) {
  e.preventDefault();

  const btn = this.querySelector('button[type="submit"]');
  const originalText = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Sending...';

  try {
    const formData = new FormData(this);
    formData.set('action', 'manager_send_notif');

    const res = await fetch('/bella_vista/public/realtime_api.php?action=manager_send_notif', {
      method: 'POST',
      body: new URLSearchParams(formData)
    });

    const rawText = await res.text();
    let data;
    try {
      data = JSON.parse(rawText);
    } catch (parseErr) {
      showMgrCenterPopup('Server Error', 'Server returned invalid JSON:\n' + rawText, true);
      return;
    }

    if (!data.success) {
      showMgrCenterPopup('Unable to Send', data.error || 'Failed to send notification.', true);
      return;
    }

    const sentAtLabel = data.sent_at || new Date().toLocaleString('en-US', {
      month: 'short', day: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true
    });
    showMgrCenterPopup('Notification Sent', `Sent to Staff at ${sentAtLabel}.`, false);
    this.reset();
    document.getElementById('notif_msg_id').value = '0';
    await syncManagerMessagesLive();

  } catch (err) {
    showMgrCenterPopup('Request Failed', err.message, true);
  } finally {
    btn.disabled = false;
    btn.textContent = originalText;
  }
});

async function syncManagerMessagesLive() {
  try {
    const res = await fetch('/bella_vista/public/realtime_api.php?action=manager_messages_state&t=' + Date.now(), { cache: 'no-store' });
    const data = await res.json();
    if (!data.success) return;

    if (Array.isArray(data.messages)) {
      allGuestMessagesData = data.messages;
      renderGroupedGuestThreads();
    }

    const logBody = document.getElementById('mgrSentNotifsBody');
    if (logBody && Array.isArray(data.notifications)) {
      if (data.notifications.length === 0) {
        logBody.innerHTML = `<tr><td colspan="4" style="color: var(--text-muted);" class="p-6 text-center">No notifications sent yet.</td></tr>`;
      } else {
        logBody.innerHTML = data.notifications.map(n => {
          const act = n.action_taken || '';
          let stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-amber-500/20 text-amber-500">Unread</span>';
          if (act === 'delivered') {
            stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-sky-500/20 text-sky-400">Delivered</span>';
          } else if (act === 'on_the_way') {
            stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-400">On the Way</span>';
          } else if (act === 'not_available') {
            stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-rose-500/20 text-rose-400">Not Available</span>';
          } else if (Number(n.is_read) === 1) {
            stPill = '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-400">Acknowledged</span>';
          }

          return `
            <tr>
              <td style="color: var(--text-muted);" class="p-4 text-xs font-medium whitespace-nowrap">${escapeMgrHtml(n.created_at)}</td>
              <td style="color: var(--accent-primary);" class="p-4 font-mono text-xs font-bold">${escapeMgrHtml(n.booking_ref || '—')}</td>
              <td class="p-4">
                <p class="font-bold">${escapeMgrHtml(n.title)}</p>
                <p style="color: var(--text-secondary);" class="text-xs whitespace-pre-line">${escapeMgrHtml(n.body)}</p>
              </td>
              <td class="p-4">
                ${stPill}
                ${n.acknowledged_at ? `<div style="color: var(--text-muted);" class="text-xs mt-1">${escapeMgrHtml(n.acknowledged_at)}</div>` : ''}
              </td>
            </tr>
          `;
        }).join('');
      }
    }
  } catch (e) {}
}

function escapeMgrHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

renderGroupedGuestThreads();
setInterval(syncManagerMessagesLive, 3000);
</script>
</body>
</html>
```[cite: 12, 13]