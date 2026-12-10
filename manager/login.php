<?php
require '../config/session.php';
startRoleSession('manager');
require '../config/db.php';

function redirectByRole(string $role): void {
    switch ($role) {
        case 'owner':      header("Location: ../owner/dashboard.php"); break;
        case 'manager':    header("Location: ../manager/dashboard.php"); break;
        case 'front_desk': header("Location: ../frontdesk/dashboard.php"); break;
        default:           header("Location: ../guest/dashboard.php"); break;
    }
    exit;
}

if (isset($_SESSION['user_id'], $_SESSION['role'])) {
    redirectByRole($_SESSION['role']);
}

$error = isset($_GET['error']) && $_GET['error'] === 'unauthorized'
    ? "Please log in with an authorized account to access that portal."
    : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    $storedHash = $user['password_hash'] ?? ($user['password'] ?? '');
    $isValidPwd = is_string($storedHash) && $storedHash !== ''
        && (password_verify($password, $storedHash) || hash_equals($storedHash, $password));

    if ($user && $isValidPwd) {
        session_regenerate_id(true);
        $_SESSION['user_id']   = $user['user_id'];
        $_SESSION['staff_id']  = $user['user_id'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role']      = $user['role'];

        redirectByRole($user['role']);
    } else {
        $error = "Invalid email/password or your account has been deactivated.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Portal Login | Bella Vista Hotel & Events Place</title>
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
    <h1 class="text-2xl font-bold mt-1">Portal Sign In</h1>
    <p class="text-xs text-stone-300 mt-1">Guest • Front Desk • Manager • Owner</p>
  </div>

  <form method="POST" class="p-8 space-y-4 text-sm">
    <?php if ($error): ?>
      <div class="bg-red-100 border border-red-300 text-red-800 px-4 py-2.5 rounded-lg text-xs font-medium">
        <?= htmlspecialchars($error) ?>
      </div>
    <?php endif; ?>

    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Email Address</label>
      <input type="email" name="email" required placeholder="you@bellavista.ph" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>
    <div>
      <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Password</label>
      <input type="password" name="password" required class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
    </div>

    <button type="submit" class="w-full bg-[#1B3B2B] text-white font-bold py-3 rounded-xl hover:bg-[#28543e] transition">
      Sign In to Dashboard
    </button>

    <div class="text-center text-xs text-stone-600 pt-2 space-y-1">
      <p>New guest? <a href="register.php" class="font-bold text-[#1B3B2B] underline">Create a Guest Account</a></p>
      <p><a href="index.php" class="text-stone-500 hover:underline">← Back to Hotel Homepage</a></p>
    </div>
  </form>
</div>

</body>
</html>