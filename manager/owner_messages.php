<?php
ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    if (isset($_GET['ajax']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']))) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Session expired or overwritten by another login. Please log in as Manager again.']);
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
                ORDER BY m.created_at DESC, m.msg_id DESC
                LIMIT 50
            ")->fetchAll(PDO::FETCH_ASSOC);

            $unread = 0;
            foreach ($msgs as $m) {
                if ($m['recipient_role'] === 'manager' && (int)$m['is_read'] === 0) {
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
                VALUES (?, 'manager', 'owner', ?, ?, 0)
            ");
            $ins->execute([(int)$_SESSION['staff_id'], $subject, $message]);

            if (function_exists('logActivity')) {
                try {
                    logActivity($pdo, (int)$_SESSION['staff_id'], 'manager', "Manager sent message to Owner: {$subject}");
                } catch (Throwable $ignore) {}
            }

            echo json_encode(['success' => true]);
            exit;
        }

        if ($act === 'mark_read' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $msg_id = (int)($_POST['msg_id'] ?? 0);
            if ($msg_id > 0) {
                $pdo->prepare("UPDATE owner_manager_messages SET is_read = 1, read_at = NOW() WHERE msg_id = ? AND recipient_role = 'manager'")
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
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Owner &amp; Manager Messages | Bella Vista Hotel & Events Place</title>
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
    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    ::-webkit-scrollbar { width: 8px; }
    ::-webkit-scrollbar-track { background: #1B0911; }
    ::-webkit-scrollbar-thumb { background: linear-gradient(180deg, #E5A0B6, #E2B488); border-radius: 99px; }

    .luxury-card {
      background-color: var(--bg-card);
      border: 1px solid var(--border-subtle);
      transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.35s ease, border-color 0.35s ease, background-color 0.35s ease;
    }
    .luxury-card:hover {
      border-color: rgba(229, 160, 182, 0.45);
      box-shadow: 0 20px 42px -16px rgba(43, 11, 25, 0.22);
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
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- Unified Manager Navigation -->
  <?php include __DIR__ . '/_nav.php'; ?>

  <!-- Editorial Burgundy & Rose-Gold Hero Strip -->
  <header class="mgr-header-gradient text-white border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-9 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
      <div>
        <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E2B488] font-bold mb-1.5">
          <span class="w-2 h-2 rounded-full bg-[#E5A0B6]"></span>
          Executive Communications Channel
        </div>
        <h1 class="text-3xl md:text-5xl font-bold leading-tight">
          Owner &amp; Manager <span class="italic font-medium text-[#E2B488]">Messages</span>
        </h1>
        <p class="text-sm text-white/85 mt-1.5">
          Direct real-time communication channel with the Resort Owner for daily reports and directive acknowledgements.
        </p>
      </div>

      <div class="flex items-center gap-3 self-start sm:self-center">
        <span id="omUnreadBadge"
              class="mgr-cta-rose px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider shadow-lg">
          0 Unread
        </span>
      </div>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-10 flex-1">

    <!-- Toast & Error Alerts -->
    <div id="omToast" class="hidden bg-emerald-950 border border-emerald-500 text-emerald-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"></div>
    <div id="omError" class="hidden bg-rose-950 border border-rose-500 text-rose-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg"></div>

    <!-- 1. Compose Message / Reply to Owner -->
    <section id="composeCard" class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Executive Report</span>
        <h2 class="text-3xl font-bold mt-0.5">Send Report / Reply to Owner</h2>
        <p style="color: var(--text-secondary);" class="text-sm mt-0.5">Messages are delivered immediately to the Owner's Executive Portal.</p>
      </div>

      <form id="omForm" class="p-7 space-y-5 text-sm">
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Subject *</label>
          <input type="text" id="omSubject" required placeholder="e.g. Re: Weekend Promo / Daily Occupancy Report"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition">
        </div>
        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Message *</label>
          <textarea id="omMessage" rows="3" required placeholder="Write your message or reply for the Owner..."
                    style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                    class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition"></textarea>
        </div>
        <div class="flex justify-end">
          <button type="submit" id="omSendBtn"
                  class="mgr-primary-btn hover:opacity-95 font-bold px-7 py-3 rounded-full text-xs uppercase tracking-[0.18em] shadow-lg transition cursor-pointer">
            Send to Owner
          </button>
        </div>
      </form>
    </section>

    <!-- 2. Messages & Directives from Resort Owner Inbox Table -->
    <section id="inboxSection" class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="mgr-table-head text-white px-7 py-5 flex flex-wrap justify-between items-center gap-3">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Owner Directives</span>
          <h2 class="text-3xl font-bold text-[#E2B488] mt-0.5">Messages &amp; Directives from Resort Owner</h2>
          <p class="text-xs text-white/80 mt-0.5">Direct messages and directives sent by the Owner &bull; Click Mark as Read or Reply</p>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead style="background-color: var(--bg-secondary); color: var(--text-secondary);" class="text-xs uppercase tracking-wider">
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
              <td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">Loading owner messages...</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 3. Full Conversation Thread -->
    <section id="threadSection" class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="mgr-table-head text-white px-7 py-4 flex justify-between items-center">
        <div>
          <span class="text-xs uppercase tracking-[0.22em] text-[#E5A0B6] font-bold">Complete History</span>
          <h2 class="text-3xl font-bold text-white">Full Message Thread (Sent &amp; Received)</h2>
        </div>
        <span class="text-xs text-[#E2B488] font-semibold flex items-center gap-1.5">
          <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
          Real-time sync
        </span>
      </div>
      <div id="omThreadBody" class="p-7 space-y-4">
        <p style="color: var(--text-muted);" class="text-xs text-center">Loading messages...</p>
      </div>
    </section>

  </main>

  <!-- Manager Footer -->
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

  <script>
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
      const current = document.documentElement.getAttribute('data-theme') || 'light';
      applyBvTheme(current === 'dark' ? 'light' : 'dark');
    }
    applyBvTheme(localStorage.getItem('bv_theme') || 'light');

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
        const res  = await fetch('/bella_vista/manager/owner_messages.php', { method: 'POST', body });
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
          showToast('Message sent to Owner.');
          await loadMessages();
        } else {
          showError(data.error || 'Failed to send message.');
        }
      } catch (err) {
        showError('Network error: ' + err.message);
      } finally {
        btn.disabled = false;
        btn.textContent = 'Send to Owner';
      }
    });

    async function markAsRead(msgId) {
      const body = new URLSearchParams({ ajax: 'mark_read', msg_id: msgId });
      await fetch('/bella_vista/manager/owner_messages.php', { method: 'POST', body });
      loadMessages();
    }

    async function loadMessages() {
      try {
        const res  = await fetch('/bella_vista/manager/owner_messages.php?ajax=state&t=' + Date.now(), { cache: 'no-store' });
        const data = await res.json();
        if (!data.success) {
          if (data.error) showError(data.error);
          return;
        }

        document.getElementById('omUnreadBadge').textContent = `${data.unread_count} Unread`;

        const incomingMsgs = data.messages.filter(m => m.recipient_role === 'manager');
        const inboxBody = document.getElementById('omInboxTableBody');

        if (!incomingMsgs.length) {
          inboxBody.innerHTML = `<tr><td colspan="5" style="color: var(--text-muted);" class="p-6 text-center text-xs">No messages or directives from the Owner yet.</td></tr>`;
        } else {
          inboxBody.innerHTML = incomingMsgs.map(m => {
            const isUnread = Number(m.is_read) === 0;
            const safeSubjAttr = esc(m.subject).replace(/'/g, "\\'");
            return `
              <tr class="${isUnread ? 'bg-amber-500/10' : ''} transition">
                <td style="color: var(--text-muted);" class="p-4 text-xs whitespace-nowrap">${esc(m.created_at)}</td>
                <td class="p-4">
                  <span style="color: var(--accent-primary);" class="font-bold">${esc(m.sender_name || 'Bella Vista Owner')}</span><br>
                  <span style="color: var(--text-muted);" class="text-xs font-mono">${esc(m.sender_email || 'owner@bellavista.com')}</span>
                </td>
                <td class="p-4">
                  <p class="font-bold">${esc(m.subject)}</p>
                  <p style="color: var(--text-secondary);" class="text-xs whitespace-pre-line mt-0.5">${esc(m.message)}</p>
                </td>
                <td class="p-4">
                  ${isUnread
                    ? '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-amber-500/20 text-amber-600 dark:text-amber-400">Unread</span>'
                    : '<span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">Read</span>'}
                </td>
                <td class="p-4 text-right space-x-2 whitespace-nowrap">
                  ${isUnread
                    ? `<button type="button" onclick="markAsRead(${m.msg_id})" class="mgr-primary-btn hover:opacity-90 text-xs font-bold px-3.5 py-1.5 rounded-full transition">Mark as Read</button>`
                    : ''}
                  <button type="button" onclick="replyToSubject('${safeSubjAttr}')" class="mgr-cta-rose text-xs font-bold px-3.5 py-1.5 rounded-full hover:opacity-95 transition">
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

        box.innerHTML = data.messages.map(m => {
          const isIncoming = m.recipient_role === 'manager';
          const isUnread   = isIncoming && Number(m.is_read) === 0;
          const senderEmail = m.sender_email ? m.sender_email : (m.sender_role === 'owner' ? 'owner@bellavista.com' : 'manager@bellavista.com');
          const senderTag  = m.sender_role === 'owner'
            ? `Owner (${esc(senderEmail)})`
            : `Manager (${esc(senderEmail)})`;

          const cardStyle = isIncoming
            ? (isUnread
                ? 'background-color: rgba(245, 158, 11, 0.08); border-color: rgba(245, 158, 11, 0.45);'
                : 'background-color: var(--bg-secondary); border-color: var(--border-subtle);')
            : 'background-color: rgba(110, 37, 67, 0.10); border-color: rgba(229, 160, 182, 0.35);';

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
                <span class="text-xs uppercase tracking-wider ${Number(m.is_read) === 1 ? 'text-emerald-600 dark:text-emerald-400 font-bold' : 'text-amber-600 dark:text-amber-400 font-bold'}">
                  ${Number(m.is_read) === 1 ? `Read (${esc(m.read_at || '')})` : 'Unread'}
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