<?php
// manager/_nav.php — Unified Burgundy & Rose-Gold Champagne Top Navbar for all Manager Pages
$currentMgrPage = basename($_SERVER['PHP_SELF']);
$navUnreadGuest = 0;
$navUnreadOwner = 0;
if (isset($pdo)) {
    try {
        $navUnreadGuest = (int)$pdo->query("SELECT COUNT(*) FROM guest_messages WHERE status = 'unread'")->fetchColumn();
        $navUnreadOwner = (int)$pdo->query("SELECT COUNT(*) FROM owner_manager_messages WHERE recipient_role = 'manager' AND is_read = 0")->fetchColumn();
    } catch (Throwable $e) {}
}

$mgrTopLinks = [
    [
        'file'  => 'dashboard.php',
        'href'  => '/bella_vista/manager/dashboard.php',
        'label' => 'Operations Desk',
        'svg'   => '<svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/></svg>'
    ],
    [
        'file'  => 'messages.php',
        'href'  => '/bella_vista/manager/messages.php',
        'label' => 'Guest Messages',
        'badge' => $navUnreadGuest,
        'svg'   => '<svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>'
    ],
    [
        'file'  => 'manage_staff.php',
        'href'  => '/bella_vista/manager/manage_staff.php',
        'label' => 'Add Staff',
        'svg'   => '<svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>'
    ],
    [
        'file'  => 'manage_rooms.php',
        'href'  => '/bella_vista/manager/manage_rooms.php',
        'label' => 'Rooms & Rates',
        'svg'   => '<svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>'
    ],
    [
        'file'  => 'owner_messages.php',
        'href'  => '/bella_vista/manager/owner_messages.php',
        'label' => 'Owner Messages',
        'badge' => $navUnreadOwner,
        'svg'   => '<svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>'
    ],
];
?>
<nav style="background-color: var(--nav-bg, rgba(46, 13, 27, 0.96));" class="backdrop-blur-xl text-white sticky top-0 z-50 border-b border-white/10">
  <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-3 flex flex-wrap items-center justify-between gap-3">
    <!-- Brand -->
    <a href="/bella_vista/manager/dashboard.php" class="flex items-center gap-3.5 group">
      <div class="w-16 h-16 rounded-full border-2 border-[#E2B488]/80 flex items-center justify-center bg-white/15 overflow-hidden p-0.5 shadow-lg group-hover:bg-[#E2B488]/25 transition shrink-0">
        <img src="/bella_vista/public/assets/images/logo.png" alt="Bella Vista Logo" class="w-full h-full object-contain scale-110">
      </div>
      <div>
        <span class="font-serif text-2xl sm:text-3xl font-bold tracking-[0.16em] block leading-none text-white">BELLA VISTA</span>
        <span class="text-[10px] uppercase tracking-[0.28em] text-[#E2B488] block mt-1">Manager Portal</span>
      </div>
    </a>

    <!-- Top Options with Monochrome SVG Icons & Labels (Synced across all Manager pages) -->
    <div class="flex flex-wrap items-center gap-1.5 sm:gap-2">
      <?php foreach ($mgrTopLinks as $item): ?>
        <?php
          $isActive = ($currentMgrPage === $item['file']);
          $badgeId  = $item['file'] === 'messages.php'
            ? 'navGuestMsgBadge'
            : ($item['file'] === 'owner_messages.php' ? 'navOwnerMsgBadge' : '');
          $badgeVal = (int)($item['badge'] ?? 0);
        ?>
        <a href="<?= $item['href'] ?>"
           class="px-3.5 py-2 rounded-full text-[11px] font-bold uppercase tracking-wider inline-flex items-center gap-2 transition <?= $isActive
             ? 'bg-[linear-gradient(90deg,#E5A0B6_0%,#E2B488_100%)] text-[#260A16] shadow-md'
             : 'bg-white/10 hover:bg-white/20 text-white/90 border border-white/15' ?>">
          <?= $item['svg'] ?>
          <span><?= $item['label'] ?></span>
          <?php if ($badgeId !== ''): ?>
            <span id="<?= $badgeId ?>"
                  class="<?= $badgeVal > 0 ? '' : 'hidden' ?> px-2 py-0.5 rounded-full text-[10px] font-extrabold <?= $isActive ? 'bg-[#260A16] text-[#E2B488]' : 'bg-amber-400 text-[#260A16]' ?>">
              <?= $badgeVal ?>
            </span>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>

    <!-- Theme Switcher & Logout -->
    <div class="flex items-center gap-2">
      <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
              class="px-3.5 py-2 rounded-full border border-white/20 bg-white/10 hover:bg-white/20 text-xs font-semibold flex items-center gap-1.5 transition">
        <svg class="w-3.5 h-3.5 text-[#E2B488]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>
        </svg>
        <span id="themeIcon">Dark</span>
        <span id="themeLabel" class="hidden sm:inline">Mode</span>
      </button>

      <a href="/bella_vista/manager/logout.php"
         class="px-3.5 py-2 rounded-full border border-rose-400/50 bg-rose-500/15 hover:bg-rose-500/30 text-rose-200 hover:text-white text-[11px] font-bold uppercase tracking-wider transition">
        Logout
      </a>
    </div>
  </div>
</nav>

<!-- GLOBAL REAL-TIME GUEST MESSAGE POP-UP MODAL FOR MANAGER -->
<div id="mgrGuestAlertModal" class="hidden fixed inset-0 z-[160] bg-black/80 backdrop-blur-sm items-center justify-center p-4">
  <div class="relative w-full max-w-md bg-[#280F1B] text-white border-2 border-[#E2B488] rounded-3xl shadow-2xl overflow-hidden">
    <div style="background: linear-gradient(125deg, #2B0B19 0%, #521831 55%, #752748 100%);"
         class="px-6 py-4 flex items-center justify-between border-b border-white/15">
      <div class="flex items-center gap-2.5">
        <span class="w-2.5 h-2.5 rounded-full bg-amber-400 animate-ping"></span>
        <div>
          <span class="block text-[11px] uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">New Guest Message</span>
          <h3 id="mgrGuestModalSubject" class="font-serif text-xl font-bold text-[#E2B488] leading-snug">Guest Request</h3>
        </div>
      </div>
      <button type="button" onclick="closeMgrGuestAlertModal()"
              class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-xs font-bold">X</button>
    </div>

    <div class="p-6 space-y-3 text-sm">
      <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-white/80">
        <span>From: <strong id="mgrGuestModalSender" class="text-white">—</strong></span>
        <span id="mgrGuestModalRef" class="hidden font-mono font-bold px-2.5 py-0.5 rounded-full bg-white/10 text-[#E2B488]"></span>
      </div>
      <div class="p-4 rounded-2xl bg-white/5 border border-white/15 text-white/90 text-sm whitespace-pre-line leading-relaxed max-h-48 overflow-y-auto"
           id="mgrGuestModalBody"></div>
    </div>

    <div class="px-6 py-4 border-t border-white/10 flex flex-wrap justify-end gap-2.5">
      <button type="button" onclick="closeMgrGuestAlertModal()"
              class="px-4 py-2.5 rounded-full border border-white/25 hover:bg-white/10 text-xs font-bold uppercase tracking-wider">
        Dismiss
      </button>
      <a href="/bella_vista/manager/messages.php"
         style="background: linear-gradient(90deg, #E5A0B6 0%, #E2B488 100%); color: #260A16;"
         class="px-5 py-2.5 rounded-full text-xs font-extrabold uppercase tracking-wider shadow hover:opacity-95 transition">
        Open Guest Messages &rarr;
      </a>
    </div>
  </div>
</div>

<script>
  function closeMgrGuestAlertModal() {
    const m = document.getElementById('mgrGuestAlertModal');
    if (!m) return;
    m.classList.add('hidden');
    m.classList.remove('flex');
  }

  function showMgrGuestAlertModal(msg) {
    const m = document.getElementById('mgrGuestAlertModal');
    if (!m || !msg) return;
    document.getElementById('mgrGuestModalSubject').textContent = msg.subject || 'New Guest Request';
    document.getElementById('mgrGuestModalSender').textContent  = `${msg.guest_name || 'Guest'} (${msg.guest_email || ''})`;
    document.getElementById('mgrGuestModalBody').textContent    = msg.message || '';

    const refEl = document.getElementById('mgrGuestModalRef');
    if (msg.booking_ref) {
      refEl.textContent = msg.booking_ref;
      refEl.classList.remove('hidden');
    } else {
      refEl.classList.add('hidden');
    }

    m.classList.remove('hidden');
    m.classList.add('flex');
  }

  async function pollManagerGuestMessages() {
    try {
      const res = await fetch('/bella_vista/public/realtime_api.php?action=manager_messages_state&t=' + Date.now(), { cache: 'no-store' });
      const data = await res.json();
      if (!data.success || !Array.isArray(data.messages)) return;

      const unreadMsgs = data.messages.filter(m => String(m.status).toLowerCase() === 'unread');
      const badge = document.getElementById('navGuestMsgBadge');
      if (badge) {
        badge.textContent = unreadMsgs.length;
        badge.classList.toggle('hidden', unreadMsgs.length === 0);
      }

      if (unreadMsgs.length > 0) {
        // Kunin ang pinakabagong unread message (highest message_id)
        const newest = unreadMsgs.reduce((acc, cur) => Number(cur.message_id) > Number(acc.message_id) ? cur : acc, unreadMsgs[0]);
        const newestId = Number(newest.message_id);
        const seenIds = JSON.parse(sessionStorage.getItem('bv_mgr_seen_guest_msg_ids') || '[]').map(Number);

        if (!seenIds.includes(newestId)) {
          seenIds.push(newestId);
          sessionStorage.setItem('bv_mgr_seen_guest_msg_ids', JSON.stringify(seenIds.slice(-50)));
          showMgrGuestAlertModal(newest);
        }
      }
    } catch (e) {}
  }

  pollManagerGuestMessages();
  setInterval(pollManagerGuestMessages, 3000);
</script>