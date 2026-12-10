<?php
require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    header("Location: ../public/staff_login.php");
    exit;
}
require '../config/db.php';
require '../config/activity_log.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['room_id'])) {
    $room_id   = (int)$_POST['room_id'];
    $base_rate = (float)$_POST['base_rate'];
    $extra     = (float)$_POST['extra_person_rate'];
    $status    = $_POST['status'] === 'maintenance' ? 'maintenance' : 'available';

    $old = $pdo->prepare("SELECT room_code, base_rate, status FROM rooms WHERE room_id = ?");
    $old->execute([$room_id]);
    $prev = $old->fetch();

    $stmt = $pdo->prepare("UPDATE rooms SET base_rate = ?, extra_person_rate = ?, status = ? WHERE room_id = ?");
    $stmt->execute([$base_rate, $extra, $status, $room_id]);

    logActivity($pdo, $_SESSION['staff_id'], 'manager', "Updated {$prev['room_code']}: rate {$prev['base_rate']} -> {$base_rate}, status -> {$status}");
    header("Location: manage_rooms.php?saved=1");
    exit;
}

$rooms = $pdo->query("SELECT * FROM rooms ORDER BY room_id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Rooms & Rates | Bella Vista Hotel & Events Place</title>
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
        Sanctuary Inventory &amp; Tariff
      </div>
      <h1 class="text-3xl md:text-5xl font-bold leading-tight">
        Manage Rooms &amp; <span class="italic font-medium text-[#E2B488]">Rates</span>
      </h1>
      <p class="text-sm text-white/85 mt-1.5">
        Adjust nightly base rates, extra guest fees, and room availability status in real time.
      </p>
    </div>
  </header>

  <main class="max-w-[1440px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-6 flex-1">
    <?php if (isset($_GET['saved'])): ?>
      <div class="bg-emerald-950 border border-emerald-500 text-emerald-100 px-5 py-4 rounded-2xl text-sm font-semibold shadow-lg">
        Room rates and availability updated successfully.
      </div>
    <?php endif; ?>

    <section class="luxury-card rounded-3xl shadow-xl overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="mgr-table-head text-white text-xs uppercase tracking-wider">
            <tr>
              <th class="p-4">Code</th>
              <th class="p-4">Type</th>
              <th class="p-4">Base Rate (&#8369;)</th>
              <th class="p-4">Extra Pax Rate (&#8369;)</th>
              <th class="p-4">Status</th>
              <th class="p-4">Save</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-[var(--border-subtle)]">
            <?php foreach ($rooms as $r): ?>
              <tr>
                <form method="POST">
                  <td style="color: var(--accent-primary);" class="p-4 font-bold"><?= htmlspecialchars($r['room_code']) ?></td>
                  <td class="p-4 font-medium"><?= htmlspecialchars($r['room_type']) ?></td>
                  <td class="p-4">
                    <input type="number" step="0.01" name="base_rate" value="<?= $r['base_rate'] ?>"
                           style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                           class="border rounded-xl px-3.5 py-2 w-32 font-mono focus:outline-none focus:border-[#E5A0B6]">
                  </td>
                  <td class="p-4">
                    <input type="number" step="0.01" name="extra_person_rate" value="<?= $r['extra_person_rate'] ?>"
                           style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                           class="border rounded-xl px-3.5 py-2 w-28 font-mono focus:outline-none focus:border-[#E5A0B6]">
                  </td>
                  <td class="p-4">
                    <select name="status"
                            style="background-color: var(--bg-primary); border-color: var(--border-subtle);"
                            class="border rounded-xl px-3.5 py-2 font-medium focus:outline-none focus:border-[#E5A0B6]">
                      <option value="available" <?= $r['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                      <option value="maintenance" <?= $r['status'] === 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                    </select>
                  </td>
                  <td class="p-4">
                    <input type="hidden" name="room_id" value="<?= $r['room_id'] ?>">
                    <button class="mgr-cta-rose font-bold px-4 py-2 rounded-full text-xs uppercase tracking-wider hover:opacity-95 transition shadow-sm">
                      Update
                    </button>
                  </td>
                </form>
              </tr>
            <?php endforeach; ?>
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
</script>
</body>
</html>