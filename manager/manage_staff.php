<?php
ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    if (isset($_POST['ajax']) || isset($_GET['ajax'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Session expired. Please log in as Manager again.']);
        exit;
    }
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}

require '../config/db.php';
if (file_exists('../config/activity_log.php')) {
    require_once '../config/activity_log.php';
}

function verifyCurrentManagerPassword(PDO $pdo, int $manager_id, string $input_password): bool {
    if ($input_password === '') return false;
    $stmt = $pdo->prepare("SELECT password FROM users WHERE user_id = ? AND role = 'manager' LIMIT 1");
    $stmt->execute([$manager_id]);
    $hash = $stmt->fetchColumn();
    return $hash && password_verify($input_password, $hash);
}

function getNextStaffEmail(PDO $pdo): string {
    $stmt = $pdo->prepare("SELECT email FROM users WHERE email LIKE 'staff%@bellavista.com'");
    $stmt->execute();
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $usedNumbers = [];
    foreach ($existing as $em) {
        if (preg_match('/^staff(\d+)@bellavista\.com$/i', trim($em), $m)) {
            $usedNumbers[] = (int)$m[1];
        }
    }

    $next = 1;
    while (in_array($next, $usedNumbers, true)) {
        $next++;
    }
    return "staff{$next}@bellavista.com";
}

$success = '';
$error   = '';

// ONLY ALLOWED ACTION: CREATE STAFF
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_staff') {
    $full_name   = trim($_POST['full_name'] ?? '');
    $phone       = trim($_POST['phone'] ?? '');
    $password    = $_POST['password'] ?? '';
    $role        = 'front_desk';
    $verify_pass = $_POST['verify_password'] ?? '';
    $email       = getNextStaffEmail($pdo);

    if (($_POST['role'] ?? 'front_desk') !== 'front_desk') {
        $error = "Access Restricted: Only the Superadmin (Owner) can create new Manager or Admin accounts.";
    } elseif ($full_name === '' || $phone === '' || $password === '') {
        $error = "Please fill in Full Name, Phone Number, and Password.";
    } elseif (preg_match('/[0-9]/', $full_name)) {
        $error = "Full Name must not contain numbers.";
    } elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
        $error = "Phone Number must be exactly 11 digits, start with 09, and contain numbers only.";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters.";
    } elseif (!verifyCurrentManagerPassword($pdo, (int)$_SESSION['staff_id'], $verify_pass)) {
        $error = "Verification failed: Incorrect Manager password.";
    } else {
        try {
            $hashed = password_hash($password, PASSWORD_DEFAULT);

            createRoleUser($pdo, 'front_desk', [
                'full_name' => $full_name,
                'email' => $email,
                'phone' => $phone,
                'password' => $hashed
            ]);

            if (function_exists('logActivity')) {
                try {
                    logActivity($pdo, (int)$_SESSION['staff_id'], 'manager', "Created Staff account: {$full_name} ({$email})");
                } catch (Throwable $ignore) {}
            }
            $success = "Staff account created. Login Email: {$email}";
            $_POST = [];
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $error = "Access Restricted: Managers are only permitted to add new Staff accounts.";
}

$next_staff_email = getNextStaffEmail($pdo);

$staffList = $pdo->query("
    SELECT user_id, full_name, email, phone, role, created_at
    FROM users
    WHERE role = 'front_desk'
    ORDER BY user_id ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Staff | Bella Vista Hotel & Events Place</title>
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
  </style>
</head>
<body class="antialiased min-h-screen flex flex-col">

  <!-- Unified Manager Navigation -->
  <?php include __DIR__ . '/_nav.php'; ?>

  <!-- Editorial Header Strip -->
  <header class="mgr-header-gradient text-white border-b border-white/10">
    <div class="max-w-[1440px] mx-auto px-4 sm:px-6 lg:px-8 py-9">
      <div class="inline-flex items-center gap-2.5 text-xs uppercase tracking-[0.24em] text-[#E2B488] font-bold mb-1.5">
        <span class="w-2 h-2 rounded-full bg-[#E5A0B6]"></span>
        Staff Personnel Control
      </div>
      <h1 class="text-3xl md:text-5xl font-bold leading-tight">
        Manage <span class="italic font-medium text-[#E2B488]">Staff</span>
      </h1>
      <p class="text-sm text-white/85 mt-1.5">
        Provision new Staff accounts (Room Inspection &amp; Reception) and view the active personnel directory.
      </p>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-10 flex-1">
    <?php if (!empty($success) || !empty($error)): ?>
      <div id="portalCenterNotifModal" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/75 backdrop-blur-sm p-4">
        <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="relative w-full max-w-md rounded-3xl shadow-2xl border-t-4 <?= !empty($success) ? 'border-emerald-600' : 'border-rose-600' ?> p-7 text-center space-y-4">
          <div class="w-12 h-12 mx-auto rounded-full flex items-center justify-center <?= !empty($success) ? 'bg-emerald-500/20 text-emerald-600 dark:text-emerald-400' : 'bg-rose-500/20 text-rose-600 dark:text-rose-400' ?>">
            <?php if (!empty($success)): ?>
              <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            <?php else: ?>
              <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <?php endif; ?>
          </div>
          <span class="block text-xs uppercase tracking-[0.24em] font-bold <?= !empty($success) ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-500' ?>">
            <?= !empty($success) ? 'Operation Confirmed' : 'System Alert' ?>
          </span>
          <p class="text-sm font-semibold leading-relaxed">
            <?= htmlspecialchars(!empty($success) ? $success : $error) ?>
          </p>
          <button type="button" onclick="document.getElementById('portalCenterNotifModal').remove()"
                  class="mgr-primary-btn hover:opacity-95 font-bold px-7 py-2.5 rounded-full text-xs uppercase tracking-wider shadow transition">
            Acknowledge
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- Add New Staff Account Form -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div style="border-color: var(--border-subtle);" class="px-7 py-5 border-b">
        <span style="color: var(--accent-gold);" class="text-xs uppercase tracking-[0.22em] font-bold">Account Provisioning</span>
        <h2 class="text-3xl font-bold mt-0.5">Add New Staff Account</h2>
      </div>

      <form id="createStaffForm" method="POST" autocomplete="off" class="p-7 grid md:grid-cols-2 gap-5 text-sm">
        <input type="hidden" name="action" value="create_staff">
        <input type="hidden" name="role" value="front_desk">
        <input type="hidden" name="verify_password" id="createVerifyPassword">

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">
            Full Name * <span style="color: var(--text-muted);" class="font-normal lowercase">(Letters only, no numbers)</span>
          </label>
          <input type="text" name="full_name" id="createFullName" required
                 pattern="^[A-Za-z\s.\-']+$"
                 title="Full Name must not contain numbers."
                 placeholder="e.g. Maria Santos"
                 value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 focus:outline-none focus:border-[#E5A0B6] transition">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Auto-Assigned Email Address *</label>
          <input type="email" id="emailPreview" readonly
                 value="<?= htmlspecialchars($next_staff_email) ?>"
                 style="background-color: var(--bg-secondary); border-color: var(--border-subtle); color: var(--accent-primary);"
                 class="w-full border font-mono font-bold rounded-xl px-4 py-3 cursor-not-allowed">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">
            Phone Number * <span style="color: var(--text-muted);" class="font-normal lowercase">(11 digits starting with 09)</span>
          </label>
          <input type="text" name="phone" id="createPhone" required
                 maxlength="11" inputmode="numeric" pattern="^09[0-9]{9}$"
                 title="Must be 11 digits starting with 09 (numbers only)."
                 value="<?= htmlspecialchars($_POST['phone'] ?? '09') ?>"
                 placeholder="09170000000"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 font-mono focus:outline-none focus:border-[#E5A0B6] transition">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Role *</label>
          <input type="text" readonly
                 value="Staff (Room Inspection and Reception)"
                 style="background-color: var(--bg-secondary); border-color: var(--border-subtle); color: var(--text-secondary);"
                 class="w-full border rounded-xl px-4 py-3 font-semibold cursor-not-allowed">
        </div>

        <div>
          <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Password *</label>
          <div class="relative">
            <input type="password" name="password" id="createTempPassword" required minlength="6" autocomplete="new-password" placeholder="Enter temporary password"
                   style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                   class="w-full border rounded-xl px-4 py-3 pr-11 focus:outline-none focus:border-[#E5A0B6] transition">
            <button type="button" onclick="toggleInputPassword('createTempPassword', 'createEyeIcon')"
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
          <button type="button" onclick="openVerifyModal()"
                  class="w-full mgr-primary-btn hover:opacity-95 font-bold py-3 px-6 rounded-full text-xs uppercase tracking-[0.18em] shadow-lg transition">
            Create Staff Account
          </button>
        </div>
      </form>
    </section>

    <!-- Staff Directory Table (Read-Only: No Password View, No Revoke/Remove) -->
    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="mgr-table-head text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Full Name</th>
              <th class="p-4">Email</th>
              <th class="p-4">Phone</th>
              <th class="p-4">Role</th>
              <th class="p-4">Created</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-[var(--border-subtle)]">
            <?php if (empty($staffList)): ?>
              <tr>
                <td colspan="5" style="color: var(--text-muted);" class="p-6 text-center">No staff accounts found.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($staffList as $s): ?>
                <tr>
                  <td class="p-4 font-bold"><?= htmlspecialchars($s['full_name']) ?></td>
                  <td style="color: var(--accent-primary);" class="p-4 font-mono text-xs font-semibold"><?= htmlspecialchars($s['email']) ?></td>
                  <td style="color: var(--text-secondary);" class="p-4 font-mono text-xs"><?= htmlspecialchars($s['phone'] ?: '—') ?></td>
                  <td class="p-4">
                    <span class="px-3 py-1 rounded-full text-xs font-bold uppercase bg-emerald-500/20 text-emerald-600 dark:text-emerald-400">
                      STAFF (ROOM INSPECTION &amp; RECEPTION)
                    </span>
                  </td>
                  <td style="color: var(--text-muted);" class="p-4 text-xs"><?= htmlspecialchars($s['created_at']) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <!-- Manager Password Verification Modal (Create Only) -->
  <div id="verifyModal" class="hidden fixed inset-0 bg-black/75 backdrop-blur-sm z-50 flex items-center justify-center p-4">
    <div style="background-color: var(--bg-card); border-color: var(--border-subtle);" class="rounded-3xl max-w-md w-full p-6 shadow-2xl border space-y-4">
      <div>
        <span style="color: var(--accent-gold);" class="text-xs font-bold uppercase tracking-[0.22em]">Security Verification</span>
        <h3 class="font-serif text-2xl font-bold mt-0.5">Authorize New Staff Account</h3>
        <p style="color: var(--text-secondary);" class="text-xs mt-1" id="modalDesc">Enter your Manager password to authorize this action.</p>
      </div>

      <div>
        <label style="color: var(--text-secondary);" class="block text-xs font-bold uppercase tracking-wider mb-1.5">Your Manager Password *</label>
        <div class="relative">
          <input type="password" id="modalPasswordInput" placeholder="Enter your password"
                 onkeydown="if(event.key==='Enter'){ event.preventDefault(); submitVerifiedAction(); }"
                 style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                 class="w-full border rounded-xl px-4 py-3 pr-11 text-sm focus:outline-none focus:border-[#E5A0B6]">
          <button type="button" onclick="toggleInputPassword('modalPasswordInput', 'verifyEyeIcon')"
                  style="color: var(--text-muted);" class="absolute inset-y-0 right-0 px-3.5 flex items-center">
            <svg id="verifyEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
              <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
            </svg>
          </button>
        </div>
      </div>

      <div class="flex justify-end gap-2 pt-2">
        <button type="button" onclick="closeVerifyModal()"
                style="border-color: var(--border-subtle);"
                class="px-4 py-2 rounded-full border text-xs font-bold hover:opacity-80 transition">
          Cancel
        </button>
        <button type="button" onclick="submitVerifiedAction()"
                class="mgr-cta-rose px-5 py-2 rounded-full text-xs font-bold hover:opacity-95 transition">
          Confirm &amp; Create
        </button>
      </div>
    </div>
  </div>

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
      applyBvTheme((document.documentElement.getAttribute('data-theme') || 'light') === 'dark' ? 'light' : 'dark');
    }
    applyBvTheme(localStorage.getItem('bv_theme') || 'light');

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

    const fullNameInput = document.getElementById('createFullName');
    fullNameInput.addEventListener('input', function () {
      this.value = this.value.replace(/[0-9]/g, '');
    });

    const phoneInput = document.getElementById('createPhone');
    phoneInput.addEventListener('input', function () {
      let digits = this.value.replace(/\D/g, '');
      if (!digits.startsWith('09')) {
        digits = '09' + digits.replace(/^0+/, '').replace(/^9/, '');
      }
      this.value = digits.slice(0, 11);
    });

    function openVerifyModal() {
      const name = fullNameInput.value.trim();
      const phone = phoneInput.value.trim();
      const pass = document.getElementById('createTempPassword').value;
      const previewEmail = document.getElementById('emailPreview').value;

      if (!name || /[0-9]/.test(name)) {
        alert('Full Name is required and must not contain numbers.');
        fullNameInput.focus();
        return;
      }
      if (!/^09[0-9]{9}$/.test(phone)) {
        alert('Phone Number must be 11 digits starting with 09 (numbers only).');
        phoneInput.focus();
        return;
      }
      if (pass.length < 6) {
        alert('Password must be at least 6 characters.');
        document.getElementById('createTempPassword').focus();
        return;
      }

      document.getElementById('modalDesc').textContent =
        `Enter your Manager password to create ${previewEmail}.`;

      const input = document.getElementById('modalPasswordInput');
      input.value = '';
      input.type = 'password';
      document.getElementById('verifyModal').classList.remove('hidden');
      setTimeout(() => input.focus(), 50);
    }

    function closeVerifyModal() {
      document.getElementById('verifyModal').classList.add('hidden');
    }

    function submitVerifiedAction() {
      const pass = document.getElementById('modalPasswordInput').value;
      if (!pass) {
        alert('Please enter your Manager password.');
        return;
      }
      document.getElementById('createVerifyPassword').value = pass;
      document.getElementById('createStaffForm').submit();
    }
  </script>
</body>
</html>