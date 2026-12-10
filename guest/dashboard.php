<?php
session_start();
if (!isset($_SESSION['guest_id']) || ($_SESSION['role'] ?? '') !== 'guest') {
    header("Location: ../public/guest_login.php");
    exit;
}
require '../config/db.php';

$guest_id = $_SESSION['guest_id'];
$guest_email = $_SESSION['guest_email'];

// Fetch bookings linked to guest_id OR matching their registered email
$stmt = $pdo->prepare("
    SELECT b.*, r.room_code, r.room_type
    FROM bookings b
    JOIN rooms r ON b.room_id = r.room_id
    WHERE b.guest_id = ? OR b.guest_email = ?
    ORDER BY b.created_at DESC
");
$stmt->execute([$guest_id, $guest_email]);
$bookings = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>My Reservations | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#F9F6F0] min-h-screen">
  <nav class="bg-[#1B3B2B] text-white px-8 py-4 flex justify-between items-center">
    <span class="font-bold text-lg">BELLA VISTA • Guest Portal</span>
    <div class="flex items-center gap-4 text-sm">
      <span>Welcome, <?= htmlspecialchars($_SESSION['guest_name']) ?></span>
      <a href="../public/index.php" class="underline text-[#C5A059]">Book Another Stay</a>
      <a href="logout.php" class="bg-red-600 px-3 py-1.5 rounded-lg">Logout</a>
    </div>
  </nav>

  <main class="max-w-5xl mx-auto p-8">
    <h1 class="text-2xl font-bold text-[#1B3B2B] mb-6">My Reservations</h1>

    <?php if (isset($_GET['msg'])): ?>
      <div class="bg-amber-100 border border-amber-400 text-amber-900 px-4 py-3 rounded-lg mb-4 text-sm">
        <?= htmlspecialchars($_GET['msg']) ?>
      </div>
    <?php endif; ?>

    <div class="space-y-4">
      <?php foreach ($bookings as $b): ?>
        <?php
          $days_until = (int)(new DateTime('today'))->diff(new DateTime($b['check_in']))->format('%r%a');
          $can_cancel = in_array($b['status'], ['pending_verification', 'confirmed']) && $days_until >= 3;
        ?>
        <div class="bg-white p-6 rounded-2xl shadow border border-stone-200 flex flex-wrap justify-between items-center gap-4">
          <div>
            <span class="text-xs font-bold uppercase px-2.5 py-1 rounded-full bg-stone-100 text-[#1B3B2B]">
              <?= htmlspecialchars($b['booking_ref']) ?> • <?= strtoupper(str_replace('_', ' ', $b['status'])) ?>
            </span>
            <h3 class="text-xl font-bold text-[#1B3B2B] mt-2"><?= htmlspecialchars($b['room_code']) ?> (<?= htmlspecialchars($b['room_type']) ?>)</h3>
            <p class="text-sm text-stone-600">Check-in: <strong><?= $b['check_in'] ?></strong> (2:00 PM) → Check-out: <strong><?= $b['check_out'] ?></strong> (12:00 NN) • <?= $b['num_guests'] ?> pax</p>
            <p class="text-xs text-stone-500 mt-1">QR Payment Ref: <?= htmlspecialchars($b['payment_ref_no']) ?> • Downpayment: ₱<?= number_format($b['downpayment'], 2) ?> / Total: ₱<?= number_format($b['grand_total'], 2) ?></p>
          </div>
          <div>
            <?php if ($can_cancel): ?>
              <form method="POST" action="cancel_booking.php" onsubmit="return confirm('Cancel this reservation?');">
                <input type="hidden" name="booking_id" value="<?= $b['booking_id'] ?>">
                <button class="bg-red-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-red-700">Cancel Reservation</button>
              </form>
            <?php elseif (in_array($b['status'], ['pending_verification', 'confirmed'])): ?>
              <span class="text-xs text-stone-400">Non-refundable (&lt;3 days to check-in)</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if (empty($bookings)): ?>
        <p class="text-stone-600">You have no reservations yet.</p>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>