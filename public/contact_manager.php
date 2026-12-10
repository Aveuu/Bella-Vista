<?php
require '../config/db.php';

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $booking_ref = trim($_POST['booking_ref'] ?? '');
    $guest_name  = trim($_POST['guest_name'] ?? '');
    $guest_email = trim($_POST['guest_email'] ?? '');
    $subject     = trim($_POST['subject'] ?? '');
    $message     = trim($_POST['message'] ?? '');

    if (!$guest_name || !$guest_email || !$subject || !$message) {
        $error = "Please fill in all required fields.";
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO guest_messages (booking_ref, guest_name, guest_email, subject, message)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$booking_ref ?: null, $guest_name, $guest_email, $subject, $message]);
        $success = "Your message has been sent to the Bella Vista Manager.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Message Manager | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#F9F6F0] min-h-screen flex items-center justify-center p-6">
  <div class="max-w-lg w-full bg-white rounded-2xl shadow-lg p-8 border border-stone-200">
    <h1 class="text-2xl font-bold text-[#1B3B2B]">Message the Manager</h1>
    <p class="text-xs text-stone-500 mb-6">Need early check-in, extra pillows, or booking assistance? Send us a note.</p>

    <?php if ($success): ?>
      <div class="bg-emerald-100 border border-emerald-400 text-emerald-800 px-4 py-3 rounded-xl text-sm mb-4">
        <?= htmlspecialchars($success) ?>
      </div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-xl text-sm mb-4">
        <?= htmlspecialchars($error) ?>
      </div>
    <?php endif; ?>

    <form method="POST" class="space-y-4 text-sm">
      <div>
        <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Booking Ref (Optional)</label>
        <input type="text" name="booking_ref" placeholder="e.g. BV-20261120-B4128" class="w-full border border-stone-300 rounded-lg px-3 py-2">
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Your Name *</label>
          <input type="text" name="guest_name" required class="w-full border border-stone-300 rounded-lg px-3 py-2">
        </div>
        <div>
          <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Your Email *</label>
          <input type="email" name="guest_email" required class="w-full border border-stone-300 rounded-lg px-3 py-2">
        </div>
      </div>
      <div>
        <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Subject *</label>
        <input type="text" name="subject" required placeholder="e.g. Late Check-In Request" class="w-full border border-stone-300 rounded-lg px-3 py-2">
      </div>
      <div>
        <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Message *</label>
        <textarea name="message" rows="4" required placeholder="Write your message here..." class="w-full border border-stone-300 rounded-lg px-3 py-2"></textarea>
      </div>
      <button type="submit" class="w-full bg-[#1B3B2B] hover:bg-[#27523c] text-[#C5A059] font-bold py-2.5 rounded-lg transition">
        Send Message
      </button>
    </form>

    <div class="mt-4 text-center">
      <a href="/bella_vista/public/index.php" class="text-xs text-stone-500 hover:underline">← Back to Home</a>
    </div>
  </div>
</body>
</html>