<?php
require '../config/session.php';
startRoleSession('front_desk');
if (!isset($_SESSION['staff_id']) && !isset($_SESSION['owner_id'])) {
    header("Location: ../public/staff_login.php");
    exit;
}
require '../config/db.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT b.*, r.room_code, r.room_type FROM bookings b JOIN rooms r ON b.room_id = r.room_id WHERE b.booking_id = ?");
$stmt->execute([$id]);
$b = $stmt->fetch();
if (!$b) die("Receipt not found.");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Official Receipt | <?= htmlspecialchars($b['booking_ref']) ?></title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-stone-100 p-8">
  <div class="max-w-md mx-auto bg-white p-8 rounded-xl shadow border">
    <div class="text-center border-b pb-4 mb-4">
      <h2 class="font-bold text-xl text-[#1B3B2B]">BELLA VISTA HOTEL & EVENTS PLACE</h2>
      <p class="text-xs text-stone-500">Official Stay & Venue Receipt</p>
    </div>
    <div class="text-sm space-y-1.5 mb-4">
      <p><strong>Booking Ref:</strong> <?= htmlspecialchars($b['booking_ref']) ?></p>
      <p><strong>Guest:</strong> <?= htmlspecialchars($b['guest_name']) ?></p>
      <p><strong>Room / Venue:</strong> <?= htmlspecialchars($b['room_code']) ?> (<?= htmlspecialchars($b['room_type']) ?>)</p>
      <p><strong>Check-In:</strong> <?= $b['check_in'] ?> (2:00 PM)</p>
      <p><strong>Check-Out:</strong> <?= $b['check_out'] ?> (12:00 NN)</p>
      <p><strong>Guests:</strong> <?= $b['num_guests'] ?> pax</p>
      <p><strong>QR Ref No.:</strong> <?= htmlspecialchars($b['payment_ref_no']) ?></p>
    </div>
    <div class="border-t pt-3 text-sm space-y-1">
      <div class="flex justify-between"><span>Grand Total:</span><span>₱<?= number_format($b['grand_total'], 2) ?></span></div>
      <div class="flex justify-between text-emerald-700"><span>Downpayment Paid:</span><span>- ₱<?= number_format($b['downpayment'], 2) ?></span></div>
      <div class="flex justify-between font-bold text-base border-t pt-2"><span>Balance Settled:</span><span>₱<?= number_format($b['grand_total'] - $b['downpayment'], 2) ?></span></div>
    </div>
    <button onclick="window.print()" class="mt-6 w-full bg-[#1B3B2B] text-white py-2.5 rounded-lg font-semibold">Print Receipt</button>
  </div>
</body>
</html>