<?php
session_start();

if (empty($_SESSION['guest_email'])) {
    header("Location: /bella_vista/public/guest_login.php");
    exit;
}

require '../config/db.php';
require '../config/filipino_food_menu.php';

$guest_email = $_SESSION['guest_email'];
$pinoyFoodMenu = bellavistaFilipinoFoodMenu();

$success = '';
$error   = '';
$booking = null;
$my_requests = [];

unset($_SESSION['guest_lookup']); // Clear any old session lookup from previous logins

// 1. Handle Booking Lookup (Strictly restricted to the logged-in guest's account)
$ref_filter = trim($_GET['ref'] ?? $_POST['booking_ref'] ?? '');

if ($ref_filter !== '') {
    $stmt = $pdo->prepare("
        SELECT b.*, r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.guest_email = ? AND b.booking_ref = ?
        ORDER BY FIELD(b.status, 'checked_in', 'confirmed', 'pending_verification', 'checked_out', 'cancelled'), b.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$guest_email, $ref_filter]);
} else {
    $stmt = $pdo->prepare("
        SELECT b.*, r.room_code
        FROM bookings b
        JOIN rooms r ON b.room_id = r.room_id
        WHERE b.guest_email = ?
        ORDER BY FIELD(b.status, 'checked_in', 'confirmed', 'pending_verification', 'checked_out', 'cancelled'), b.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$guest_email]);
}
$booking = $stmt->fetch();
$search_query = $booking['booking_ref'] ?? $ref_filter;

$booking_status       = strtolower(trim($booking['status'] ?? ''));
$can_use_service_desk = !empty($booking) && in_array($booking_status, ['confirmed', 'checked_in'], true);

// 2. Handle Filipino food order submission (Only for Confirmed / Checked-In bookings)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_request') {
    $rawBookingRef = $_POST['booking_ref'] ?? '';
    $booking_ref = is_string($rawBookingRef) ? trim($rawBookingRef) : '';
    $submittedOrder = $_POST['order'] ?? [];
    $rawRemovalNote = $_POST['remove_note'] ?? '';
    $removalNote = is_string($rawRemovalNote) ? trim($rawRemovalNote) : '';

    $verifyStmt = $pdo->prepare("SELECT guest_name, status FROM bookings WHERE booking_ref = ? AND guest_email = ? LIMIT 1");
    $verifyStmt->execute([$booking_ref, $guest_email]);
    $verifiedBooking = $verifyStmt->fetch(PDO::FETCH_ASSOC);
    $dbStatus = strtolower(trim((string)($verifiedBooking['status'] ?? '')));

    if (!$booking_ref || !in_array($dbStatus, ['confirmed', 'checked_in'], true)) {
        $error = "Food orders are only available once your reservation is Confirmed by Management.";
    } elseif (!is_array($submittedOrder) || !is_string($rawRemovalNote)) {
        $error = "Please submit a valid food order.";
    } else {
        $orderResult = buildBellavistaFilipinoFoodOrder($submittedOrder, $removalNote);
        if ($orderResult['error'] !== '') {
            $error = $orderResult['error'];
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO guest_messages (booking_ref, guest_name, guest_email, subject, message)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $booking_ref,
                $verifiedBooking['guest_name'],
                $guest_email,
                'Guest Request: Filipino Food Order',
                $orderResult['details']
            ]);

            $success = "Your Filipino food order has been sent to Management for review before it is sent to Front Desk.";
        }
    }
}

// 3. Load ONLY the logged-in guest's Sent Requests History
$stmt = $pdo->prepare("
    SELECT * FROM guest_messages
    WHERE guest_email = ?
    ORDER BY created_at DESC
");
$stmt->execute([$guest_email]);
$my_requests = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Guest Food Menu | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-stone-100 min-h-screen">
  <!-- Top Navigation Bar (Matching Bella Vista Dashboard Layout) -->
  <nav class="bg-[#1B3B2B] text-white px-8 py-4 flex justify-between items-center">
    <span class="font-bold">BELLA VISTA • Guest Portal</span>
    <div class="flex items-center gap-4 text-sm">
      <a href="/bella_vista/public/index.php" class="text-[#C5A059] underline">Home & Rooms</a>
      <a href="/bella_vista/public/guest_dashboard.php" class="text-[#C5A059] underline">My Dashboard</a>
      <a href="/bella_vista/public/contact_manager.php" class="text-[#C5A059] underline">Contact Manager</a>
      <a href="/bella_vista/public/guest_logout.php" class="text-red-300 hover:text-red-200 underline">Logout</a>
    </div>
  </nav>

  <main class="max-w-6xl mx-auto p-8 space-y-8">
    <!-- Header & Booking Lookup Bar -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div>
        <h1 class="text-2xl font-bold text-[#1B3B2B]">Guest Food Menu & Reservation Portal</h1>
        <p class="text-xs text-stone-500">Choose from Filipino dishes and beverages or check your reservation status.</p>
      </div>

      <form method="GET" class="flex items-center gap-2">
        <input type="text" name="ref" value="<?= htmlspecialchars($search_query) ?>"
               placeholder="Enter your Booking Ref..."
               class="border border-stone-300 bg-white rounded-lg px-3 py-2 text-sm w-64">
        <button type="submit"
                class="bg-[#1B3B2B] hover:bg-[#27523c] text-[#C5A059] font-bold px-4 py-2 rounded-lg text-sm transition">
          Find Booking
        </button>
      </form>
    </div>

    <?php if ($success || $error): ?>
      <div id="sdCenterNotifModal" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/65 backdrop-blur-sm p-4">
        <div class="relative w-full max-w-md bg-white rounded-3xl shadow-2xl border-t-4 <?= $success ? 'border-emerald-600' : 'border-red-600' ?> p-7 text-center space-y-4">
          <div class="w-12 h-12 mx-auto rounded-full flex items-center justify-center text-xl font-bold <?= $success ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' ?>">
            <?= $success ? '✓' : '!' ?>
          </div>
          <h3 class="text-lg font-bold text-[#1B3B2B]">
            <?= $success ? 'Request Sent' : 'Action Required' ?>
          </h3>
          <p class="text-sm text-stone-700 leading-relaxed">
            <?= htmlspecialchars($success ?: $error) ?>
          </p>
          <button type="button" onclick="document.getElementById('sdCenterNotifModal').remove()"
                  class="bg-[#1B3B2B] hover:bg-[#27523c] text-[#C5A059] font-bold px-6 py-2.5 rounded-full text-xs uppercase tracking-wider transition">
            OK
          </button>
        </div>
      </div>
    <?php endif; ?>

    <!-- Active Reservation Summary Card (Shown if Booking Found) -->
    <?php if ($booking): ?>
      <div class="bg-white rounded-2xl shadow overflow-hidden border border-stone-200">
        <div class="bg-[#1B3B2B] text-white px-6 py-3 flex justify-between items-center text-sm">
          <span class="font-bold">Your Reservation: <?= htmlspecialchars($booking['booking_ref']) ?></span>
          <span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-[#C5A059] text-[#1B3B2B]">
            <?= htmlspecialchars(str_replace('_', ' ', $booking['status'])) ?>
          </span>
        </div>
        <div class="p-6 grid sm:grid-cols-4 gap-4 text-sm">
          <div>
            <p class="text-xs uppercase text-stone-400 font-bold">Guest Name</p>
            <p class="font-semibold text-stone-800"><?= htmlspecialchars($booking['guest_name']) ?></p>
          </div>
          <div>
            <p class="text-xs uppercase text-stone-400 font-bold">Assigned Room</p>
            <p class="font-semibold text-stone-800"><?= htmlspecialchars($booking['room_code']) ?></p>
          </div>
          <div>
            <p class="text-xs uppercase text-stone-400 font-bold">Stay Dates</p>
            <p class="font-semibold text-stone-800"><?= htmlspecialchars($booking['check_in']) ?> → <?= htmlspecialchars($booking['check_out']) ?></p>
          </div>
          <div>
            <p class="text-xs uppercase text-stone-400 font-bold">Total Amount</p>
            <p class="font-bold text-emerald-700">₱<?= number_format($booking['grand_total'], 2) ?></p>
          </div>
        </div>
      </div>
    <?php endif; ?>

   <!-- Filipino food menu (Only shown if Confirmed / Checked-In) -->
    <?php if ($can_use_service_desk): ?>
      <div class="bg-white rounded-2xl shadow p-6 border border-stone-200">
        <h2 class="text-lg font-bold text-[#1B3B2B] mb-1">Filipino Food Menu</h2>
        <p class="text-xs text-stone-500 mb-5">Choose quantities by meal. Management reviews orders before sending them to Front Desk.</p>

        <form method="POST" class="space-y-5 text-sm">
          <input type="hidden" name="action" value="submit_request">
          <input type="hidden" name="booking_ref" value="<?= htmlspecialchars($booking['booking_ref']) ?>">

          <p class="text-xs text-stone-500">
            Reservation <?= htmlspecialchars($booking['booking_ref']) ?> · Room <?= htmlspecialchars($booking['room_code']) ?>.
            Set each quantity to 0 if you do not want that item.
          </p>

          <div class="grid lg:grid-cols-2 gap-4">
            <?php foreach ($pinoyFoodMenu as $category => $items): ?>
              <fieldset class="rounded-xl border border-stone-200 p-4">
                <legend class="px-2 font-bold text-[#1B3B2B]"><?= htmlspecialchars($category) ?></legend>
                <div class="grid sm:grid-cols-2 gap-3">
                  <?php foreach ($items as $itemKey => $item): ?>
                    <label class="rounded-lg border border-stone-200 bg-stone-50 p-3 flex flex-col justify-between gap-3">
                      <span>
                        <span class="block font-bold text-stone-800"><?= htmlspecialchars($item['name']) ?></span>
                        <span class="block text-xs text-stone-500 mt-0.5"><?= htmlspecialchars($item['description']) ?></span>
                      </span>
                      <span class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-stone-600">Quantity</span>
                        <input type="number" name="order[<?= htmlspecialchars($itemKey) ?>]" min="0" max="20" value="0" inputmode="numeric" aria-label="Quantity of <?= htmlspecialchars($item['name']) ?>"
                               class="w-20 rounded-lg border border-stone-300 bg-white px-2 py-1.5 text-center font-bold">
                      </span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>
            <?php endforeach; ?>
          </div>

          <div>
            <label for="serviceDeskRemovalNote" class="block text-xs font-bold uppercase text-stone-600 mb-1">Notes for items to remove</label>
            <textarea id="serviceDeskRemovalNote" name="remove_note" rows="3" maxlength="500"
                      placeholder="For example: no onions in the bistek; no bagoong in the pinakbet."
                      class="w-full border border-stone-300 rounded-lg px-3 py-2"></textarea>
          </div>

          <div class="flex justify-end">
            <button type="submit"
                    class="bg-[#1B3B2B] hover:bg-[#27523c] text-[#C5A059] font-bold px-6 py-2.5 rounded-lg transition">
              Send Order for Manager Review
            </button>
          </div>
        </form>
      </div>

    <?php elseif ($booking): ?>
      <div class="bg-amber-50 border border-amber-300 text-amber-900 rounded-2xl p-6 text-sm shadow-sm">
        <p class="font-bold text-base mb-1">Service Desk Unavailable (Reservation Not Yet Confirmed)</p>
        <p>
          Your reservation <strong><?= htmlspecialchars($booking['booking_ref']) ?></strong> for
          <strong><?= htmlspecialchars($booking['room_code']) ?></strong> is currently
          <span class="uppercase font-bold"><?= htmlspecialchars(str_replace('_', ' ', $booking['status'])) ?></span>.
          Food ordering will unlock once Management confirms your reservation.
        </p>
      </div>

    <?php else: ?>
      <div class="bg-white border border-stone-200 text-stone-600 rounded-2xl p-6 text-sm text-center shadow-sm">
        No active reservation found for <strong><?= htmlspecialchars($guest_email) ?></strong>. Once you book a room and Management confirms it, the food menu will appear here.
      </div>
    <?php endif; ?>

    <!-- Sent Requests Status Table -->
    <div class="bg-white rounded-2xl shadow overflow-x-auto border border-stone-200">
      <div class="p-6 border-b">
        <h2 class="text-lg font-bold text-[#1B3B2B]">Your Requests &amp; Orders</h2>
      </div>
      <table class="w-full text-left text-sm">
        <thead class="bg-[#1B3B2B] text-white">
          <tr>
            <th class="p-3">Date & Time</th>
            <th class="p-3">Request / Order</th>
            <th class="p-3">Details</th>
            <th class="p-3">Status</th>
          </tr>
        </thead>
        <tbody id="liveServiceHistory" class="divide-y">
          <?php if (empty($my_requests)): ?>
            <tr>
              <td colspan="4" class="p-6 text-center text-stone-500">
                No requests or orders yet.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($my_requests as $req): ?>
              <tr>
                <td class="p-3 text-xs text-stone-500"><?= htmlspecialchars($req['created_at']) ?></td>
                <td class="p-3 font-bold text-[#1B3B2B]"><?= htmlspecialchars($req['subject']) ?></td>
                <td class="p-3 text-stone-700 whitespace-pre-line"><?= htmlspecialchars($req['message']) ?></td>
                <td class="p-3">
                  <?php if ($req['status'] === 'forwarded'): ?>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-emerald-100 text-emerald-800">
                      Dispatched to Staff
                    </span>
                  <?php elseif ($req['status'] === 'read'): ?>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-blue-100 text-blue-800">
                      Seen by Manager
                    </span>
                  <?php else: ?>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-amber-100 text-amber-800">
                      Pending
                    </span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </main>

<script>
function escapeServiceDeskHtml(value) {
  const escaped = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
  return String(value ?? '').replace(/[&<>"']/g, character => escaped[character]);
}

async function syncServiceDeskHistory() {
  const res = await fetch('/bella_vista/public/realtime_api.php?action=guest_state');
  const data = await res.json();
  if (!data.logged_in || !data.messages) return;

  const tbody = document.getElementById('liveServiceHistory');
  if (!tbody) return;

  if (data.messages.length === 0) {
    tbody.innerHTML = `<tr><td colspan="4" class="p-6 text-center text-stone-500">No requests or orders yet.</td></tr>`;
    return;
  }

  tbody.innerHTML = [...data.messages].reverse().map(req => {
    const badge = req.status === 'forwarded'
      ? `<span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-emerald-100 text-emerald-800">Dispatched to Staff</span>`
      : (req.status === 'read'
          ? `<span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-blue-100 text-blue-800">Seen by Manager</span>`
          : `<span class="px-2.5 py-0.5 rounded-full text-xs font-bold uppercase bg-amber-100 text-amber-800">Pending</span>`);

    return `
      <tr>
        <td class="p-3 text-xs text-stone-500">${escapeServiceDeskHtml(req.created_at)}</td>
        <td class="p-3 font-bold text-[#1B3B2B]">${escapeServiceDeskHtml(req.subject)}</td>
        <td class="p-3 text-stone-700 whitespace-pre-line">${escapeServiceDeskHtml(req.message)}</td>
        <td class="p-3">${badge}</td>
      </tr>`;
  }).join('');
}

setInterval(syncServiceDeskHistory, 3000);
</script>
</body>
</html>