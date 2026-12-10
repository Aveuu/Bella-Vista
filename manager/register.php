<?php
require '../config/session.php';
startRoleSession('manager');
require '../config/db.php';

if (isset($_SESSION['user_id'])) {
    header("Location: ../guest/dashboard.php");
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $password  = $_POST['password'] ?? '';
    $confirm   = $_POST['confirm_password'] ?? '';

    if (!$full_name || !$email || !$phone || !$password) {
        $error = "All fields are required.";
    } elseif ($password !== $confirm) {
        $error = "Passwords do not match.";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters long.";
    } else {
        try {
            $pdo->beginTransaction();

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $new_user_id = createRoleUser($pdo, 'guest', [
                'full_name' => $full_name,
                'email' => $email,
                'phone' => $phone,
                'password' => $hash,
                'password_hash' => $hash,
                'status' => 'active'
            ]);

            // Link any existing public bookings made with this email to the new guest account
            $link = $pdo->prepare("UPDATE reservations SET user_id = ? WHERE guest_email = ? AND user_id IS NULL");
            $link->execute([$new_user_id, $email]);

            $pdo->commit();

            $_SESSION['user_id']   = $new_user_id;
            $_SESSION['full_name'] = $full_name;
            $_SESSION['role']      = 'guest';

            header("Location: ../guest/dashboard.php");
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = "An account with this email already exists. Please log in instead.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Guest Registration | Bella Vista Hotel & Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #F9F6F0; color: #222624; }
    h1 { font-family: 'Playfair Display', serif; }
  </style>
</head>
<body class="min-h-screen flex items-center justify-center p-6">

<div class="w-full max-w-md bg-white rounded-3xl shadow-xl border border-stone-200 overflow-hidden">
  <div class="bg-[#1B3B2B] text-[#F9F6F0] px-8 py-6 text-center">
    <span class="text-xs uppercase tracking-[0.2em] text-[#C5A059] font-semibold">Bella Vista Hotel & Events Place</span>
    <h1 class="text-2xl font-bold mt-1">Create Guest Account</h1>
  </div>

  <form method="POST" class="p-8 space-y-4 text-sm">
    <?php if ($error): ?>
      <div class="bg-red-100 border border-red-300 text-red-800 px-4 py-2.5 rounded-lg text-xs font-medium">
        <?= htmlspecialchars($error) ?>
      </div>
    <?php endif; ?>

    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Full Name</label>
      <input type="text" name="full_name" required placeholder="Maria Clara" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>
    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Email Address</label>
      <input type="email" name="email" required placeholder="maria@email.com" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>
    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Mobile Number</label>
      <input type="text" name="phone" required placeholder="0917-123-4567" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>
    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Password</label>
      <input type="password" name="password" required minlength="6" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>
    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Confirm Password</label>
      <input type="password" name="confirm_password" required minlength="6" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>

    <button type="submit" class="w-full bg-[#C5A059] text-[#1B3B2B] font-bold py-3 rounded-xl hover:bg-[#d4b06a] transition">
      Register & Open Guest Portal
    </button>

    <div class="text-center text-xs text-stone-600 pt-2 space-y-1">
      <p>Already have an account? <a href="login.php" class="font-bold text-[#1B3B2B] underline">Sign In</a></p>
      <p><a href="index.php" class="text-stone-500 hover:underline">← Back to Hotel Homepage</a></p>
    </div>
  </form>
</div>

</body>
</html>