<?php
require '../config/session.php';
startRoleSession('manager');
if (!isset($_SESSION['staff_id']) || ($_SESSION['role'] ?? '') !== 'manager') {
    header("Location: /bella_vista/public/staff_login.php");
    exit;
}

require '../config/db.php';

$ref = trim($_GET['ref'] ?? '');
$id  = (int)($_GET['booking_id'] ?? 0);

if ($ref !== '') {
    $stmt = $pdo->prepare("
        SELECT b.*, r.room_code, r.room_type
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.booking_ref = ?
    ");
    $stmt->execute([$ref]);
} else {
    $stmt = $pdo->prepare("
        SELECT b.*, r.room_code, r.room_type
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.booking_id = ?
    ");
    $stmt->execute([$id]);
}

$b = $stmt->fetch();
if (!$b) {
    die("Receipt not found.");
}

$balance = max(0, ($b['grand_total'] ?? 0) - ($b['downpayment'] ?? 0));
$is_settled = in_array(strtolower(trim($b['status'])), ['checked_in', 'checked_out'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Official Receipt • <?= htmlspecialchars($b['booking_ref']) ?> | Bella Vista</title>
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
      --border-subtle: rgba(142, 131, 133, 0.24);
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
      --border-subtle: rgba(202, 155, 247, 0.22);
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      background-color: var(--bg-primary);
      color: var(--text-primary);
      transition: background-color 0.4s ease, color 0.4s ease;
    }

    h1, h2, h3, .font-serif {
      font-family: 'Cormorant Garamond', serif;
    }

    .gold-hairline {
      height: 1px;
      background: linear-gradient(90deg, transparent, rgba(197, 160, 89, 0.8), transparent);
    }

    @media print {
      .no-print { display: none !important; }
      body {
        background: #FFFFFF !important;
        color: #1A1418 !important;
        padding: 0 !important;
        margin: 0 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
      }
      .receipt-sheet {
        box-shadow: none !important;
        border: 1px solid #C5A059 !important;
        max-width: 100% !important;
        margin: 0 !important;
        background: #FFFFFF !important;
        color: #1A1418 !important;
      }
      .print-light-box {
        background: #FAF7F9 !important;
        color: #1A1418 !important;
      }
    }
  </style>
</head>
<body class="antialiased min-h-screen py-8 px-4 sm:px-6 flex flex-col items-center justify-center">

  <!-- Top Action Bar (Hidden when printing) -->
  <div class="no-print w-full max-w-2xl mb-5 flex flex-wrap items-center justify-between gap-3">
    <a href="/bella_vista/manager/dashboard.php"
       style="background-color: var(--bg-card); border-color: var(--border-subtle);"
       class="border px-4 py-2 rounded-full text-xs font-bold uppercase tracking-wider hover:opacity-85 transition inline-flex items-center gap-1.5 shadow-sm">
      ← Back to Dashboard
    </a>

    <div class="flex items-center gap-2.5">
      <button type="button" id="themeToggleBtn" onclick="toggleBvTheme()"
              style="background-color: var(--bg-card); border-color: var(--border-subtle);"
              class="border px-3.5 py-2 rounded-full text-xs font-semibold flex items-center gap-1.5 shadow-sm transition">
        <span id="themeIcon">🌙</span>
        <span id="themeLabel">Dark</span>
      </button>

      <button type="button" onclick="window.print()"
              class="bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] text-[#1E0733] font-bold px-5 py-2 rounded-full text-xs uppercase tracking-wider hover:opacity-95 transition shadow-md inline-flex items-center gap-1.5">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
        </svg>
        Print / Save PDF
      </button>
    </div>
  </div>

  <!-- Luxury Official Receipt Card -->
  <div style="background-color: var(--bg-card); border-color: var(--border-subtle);"
       class="receipt-sheet w-full max-w-2xl rounded-3xl shadow-2xl border overflow-hidden relative">

    <!-- Royal Plum & Champagne Gold Crest Header -->
    <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-8 py-8 relative overflow-hidden">
      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-6 relative z-10">
        <div class="flex items-center gap-4">
          <div class="w-14 h-14 rounded-full border-2 border-[#C5A059] flex items-center justify-center bg-white/5 shrink-0">
            <svg class="w-7 h-7 text-[#E2BE72]" viewBox="0 0 40 40" fill="none">
              <path d="M4 30L15 12L23 24L29 16L36 30H4Z" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/>
              <path d="M20 6C23 9 23 13 20 16C17 13 17 9 20 6Z" fill="currentColor"/>
            </svg>
          </div>
          <div>
            <span class="font-serif text-3xl font-bold tracking-[0.18em] block leading-none text-white">BELLA VISTA</span>
            <span class="text-[10px] uppercase tracking-[0.28em] text-[#E2BE72] font-semibold block mt-1">Hotel & Events Place</span>
            <span class="text-[11px] text-white/70 block mt-0.5">Official Reservation & Payment Receipt</span>
          </div>
        </div>

        <div class="sm:text-right bg-white/10 backdrop-blur-sm border border-[#E2BE72]/40 rounded-2xl px-4 py-3">
          <span class="text-[10px] uppercase tracking-[0.24em] text-[#E2BE72] font-bold block">Booking Reference</span>
          <p class="font-mono text-base font-bold tracking-wider text-white mt-0.5"><?= htmlspecialchars($b['booking_ref']) ?></p>
          <span class="text-[10px] text-white/65 block mt-0.5">Issued: <?= date('M d, Y') ?></span>
        </div>
      </div>
    </div>

    <!-- Champagne Gold Accent Strip -->
    <div class="h-1.5 bg-gradient-to-r from-[#C5A059] via-[#E2BE72] to-[#CA9BF7]"></div>

    <!-- Receipt Body -->
    <div class="p-8 space-y-7">

      <!-- Guest & Stay Metadata Grid -->
      <div class="grid sm:grid-cols-2 gap-5 text-sm">
        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="print-light-box p-4 rounded-2xl border">
          <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.22em] font-bold">Billed To Guest</p>
          <p class="font-serif text-xl font-bold mt-1"><?= htmlspecialchars($b['guest_name']) ?></p>
          <p style="color: var(--text-muted);" class="text-xs mt-0.5"><?= htmlspecialchars($b['guest_email']) ?></p>
          <?php if (!empty($b['guest_phone'])): ?>
            <p style="color: var(--text-muted);" class="text-xs font-mono mt-0.5"><?= htmlspecialchars($b['guest_phone']) ?></p>
          <?php endif; ?>
        </div>

        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="print-light-box p-4 rounded-2xl border sm:text-right flex flex-col justify-between">
          <div>
            <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.22em] font-bold">Reservation Status</p>
            <div class="mt-1.5">
              <span class="inline-block px-3.5 py-1 rounded-full text-xs font-bold uppercase tracking-wider
                <?= $is_settled ? 'bg-emerald-500/20 text-emerald-600' : 'bg-[#66315D]/15 text-[#66315D] dark:text-[#CA9BF7]' ?>">
                <?= htmlspecialchars(str_replace('_', ' ', $b['status'])) ?>
              </span>
            </div>
          </div>
          <div class="mt-3">
            <p style="color: var(--text-muted);" class="text-[11px]">
              Payment Method: <strong style="color: var(--text-primary);"><?= htmlspecialchars($b['payment_method'] ?? 'QR / Bank Transfer') ?></strong>
            </p>
          </div>
        </div>

        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="print-light-box p-4 rounded-2xl border">
          <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.22em] font-bold">Suite / Venue Reserved</p>
          <p class="font-bold text-base mt-1"><?= htmlspecialchars($b['room_code']) ?></p>
          <p style="color: var(--text-secondary);" class="text-xs"><?= htmlspecialchars($b['room_type'] ?? 'Luxury Suite') ?></p>
        </div>

        <div style="background-color: var(--bg-secondary); border-color: var(--border-subtle);"
             class="print-light-box p-4 rounded-2xl border sm:text-right">
          <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.22em] font-bold">Scheduled Stay Dates</p>
          <p class="font-bold text-sm mt-1">
            <?= date('M d, Y', strtotime($b['check_in'])) ?> → <?= date('M d, Y', strtotime($b['check_out'])) ?>
          </p>
          <?php
            $recGuests   = max(1, (int)($b['num_guests'] ?? $b['guests_count'] ?? 1));
            $recExtraPax = (int)($b['extra_pax_count'] ?? 0);
            $recExtraFee = (float)($b['extra_pax_fee'] ?? 0);
            $recDmgFee   = (float)($b['damage_fee'] ?? 0);
            $recRoomSub  = max(0, (float)$b['grand_total'] - $recExtraFee);
            $recFinalTot = (float)$b['grand_total'] + $recDmgFee;
            $balance     = max(0, $recFinalTot - (float)($b['downpayment'] ?? 0));
          ?>
          <p style="color: var(--text-muted);" class="text-xs mt-0.5">
            <?= $recGuests ?> Registered Guest(s) <?= $recExtraPax > 0 ? "(+{$recExtraPax} Additional Pax)" : '' ?>
          </p>
        </div>
      </div>

      <div class="gold-hairline"></div>

      <!-- Financial Breakdown -->
      <div class="space-y-3 text-sm">
        <p style="color: var(--accent-gold);" class="text-[10px] uppercase tracking-[0.24em] font-bold">Financial Statement</p>

        <div class="flex justify-between items-center py-1.5">
          <span style="color: var(--text-secondary);">Base Room Accommodation</span>
          <span class="font-semibold text-sm">₱<?= number_format($recRoomSub, 2) ?></span>
        </div>

        <?php if ($recExtraPax > 0 || $recExtraFee > 0): ?>
        <div class="flex justify-between items-center py-1.5">
          <span style="color: var(--text-secondary);">Additional Guest Fee (+<?= $recExtraPax ?> Extra Pax)</span>
          <span class="font-semibold text-amber-500 text-sm">+ ₱<?= number_format($recExtraFee, 2) ?></span>
        </div>
        <?php endif; ?>

        <?php if ($recDmgFee > 0): ?>
        <div class="flex justify-between items-center py-1.5">
          <span style="color: var(--text-secondary);">Destruction / Policy Violation Fine</span>
          <span class="font-semibold text-rose-500 text-sm">+ ₱<?= number_format($recDmgFee, 2) ?></span>
        </div>
        <?php endif; ?>

        <div style="border-color: var(--border-subtle);" class="flex justify-between items-center py-2 border-t">
          <span class="font-bold">Grand Total Charges</span>
          <span style="color: var(--accent-gold);" class="font-bold text-base">₱<?= number_format($recFinalTot, 2) ?></span>
        </div>

        <div class="flex justify-between items-center py-1.5">
          <div>
            <span style="color: var(--text-secondary);">Verified Downpayment</span>
            <span style="color: var(--accent-primary);" class="block text-xs font-mono font-semibold">
              Ref No: <?= htmlspecialchars($b['payment_ref_no'] ?: 'N/A') ?>
            </span>
          </div>
          <span class="font-bold text-emerald-500 text-base">- ₱<?= number_format($b['downpayment'], 2) ?></span>
        </div>

        <div style="background-color: var(--bg-secondary); border-color: var(--accent-gold);"
             class="print-light-box mt-4 p-5 rounded-2xl border flex flex-wrap justify-between items-center gap-2">
          <div>
            <span class="text-xs uppercase tracking-[0.18em] font-bold block">Remaining Balance Due</span>
            <span style="color: var(--text-muted);" class="text-[11px]">
              <?= $is_settled ? 'Full balance settled upon check-in' : 'Payable upon Front Desk arrival' ?>
            </span>
          </div>
          <div class="text-right">
            <?php if ($is_settled): ?>
              <span class="font-serif text-2xl font-bold text-emerald-500">₱0.00</span>
              <span class="block text-[10px] uppercase tracking-widest font-bold text-emerald-500">✓ Fully Paid</span>
            <?php else: ?>
              <span style="color: var(--accent-gold);" class="font-serif text-3xl font-bold">₱<?= number_format($balance, 2) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Official Footer & Signature / Seal -->
      <div style="border-color: var(--border-subtle);" class="pt-6 border-t flex flex-col sm:flex-row sm:items-end justify-between gap-6 text-xs">
        <div style="color: var(--text-muted);" class="space-y-1 max-w-sm">
          <p class="font-semibold" style="color: var(--text-primary);">Thank you for choosing Bella Vista Hotel & Events Place.</p>
          <p>Please present this official receipt and a valid government ID at the Front Desk upon check-in.</p>
        </div>

        <div class="sm:text-right shrink-0">
          <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full border border-[#C5A059]/60 bg-[#C5A059]/10">
            <span class="w-2 h-2 rounded-full bg-[#C5A059]"></span>
            <span style="color: var(--accent-gold);" class="text-[10px] font-bold uppercase tracking-[0.2em]">Verified Official Document</span>
          </div>
          <p style="color: var(--text-muted);" class="text-[10px] mt-1.5">System-Generated Receipt • No Signature Required</p>
        </div>
      </div>

    </div>
  </div>

  <script>
    function applyBvTheme(theme) {
      document.documentElement.setAttribute('data-theme', theme);
      localStorage.setItem('bv_theme', theme);
      const icon = document.getElementById('themeIcon');
      const label = document.getElementById('themeLabel');
      if (icon && label) {
        if (theme === 'dark') {
          icon.textContent = '☀️';
          label.textContent = 'Light';
        } else {
          icon.textContent = '🌙';
          label.textContent = 'Dark';
        }
      }
    }
    function toggleBvTheme() {
      const current = document.documentElement.getAttribute('data-theme') || 'light';
      applyBvTheme(current === 'dark' ? 'light' : 'dark');
    }
    applyBvTheme(localStorage.getItem('bv_theme') || 'light');
  </script>
</body>
</html>