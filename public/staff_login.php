<?php
require_once __DIR__ . '/../config/session.php';
startRoleSession('login');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/activity_log.php';

$secret = 'BV_SECRET_CAPTCHA_KEY_2026';

function generateCaptchaToken(string $secret): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code  = '';
    for ($i = 0; $i < 6; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $payloadB64 = base64_encode(json_encode(['c' => $code, 'exp' => time() + 600]));
    $sig        = hash_hmac('sha256', $payloadB64, $secret);
    return $payloadB64 . '.' . $sig;
}

function verifyCaptchaToken(string $token, string $input, string $secret): bool {
    if ($token === '' || $input === '' || strpos($token, '.') === false) {
        return false;
    }
    [$payloadB64, $sig] = explode('.', $token, 2);
    if (!hash_equals(hash_hmac('sha256', $payloadB64, $secret), $sig)) {
        return false;
    }
    $data = json_decode(base64_decode($payloadB64), true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time()) {
        return false;
    }
    return strcasecmp(trim($input), (string)($data['c'] ?? '')) === 0;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $captcha_input = $_POST['captcha'] ?? '';
    $captcha_token = $_POST['captcha_token'] ?? '';

    if (!verifyCaptchaToken($captcha_token, $captcha_input, $secret)) {
        $error = "Invalid CAPTCHA!";
    } else {
        unset($_SESSION['captcha']);
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role IN ('staff', 'front_desk', 'manager', 'owner') LIMIT 1");
        $stmt->execute([$email]);
        $staff = $stmt->fetch();

        if ($staff && password_verify($password, $staff['password'])) {
            $role = $staff['role'];
            startRoleSession($role);
            session_regenerate_id(true);

            $_SESSION['role']       = $role;
            $_SESSION['staff_name'] = $staff['full_name'];

            if ($role === 'owner') {
                $_SESSION['owner_id'] = $staff['user_id'];
                logActivity($pdo, $staff['user_id'], 'owner', 'Owner logged in');
                header("Location: /bella_vista/owner/dashboard.php");
            } elseif ($role === 'manager') {
                $_SESSION['staff_id'] = $staff['user_id'];
                logActivity($pdo, $staff['user_id'], 'manager', 'Manager logged in');
                header("Location: /bella_vista/manager/dashboard.php");
            } elseif ($role === 'front_desk') {
                $_SESSION['staff_id'] = $staff['user_id'];
                logActivity($pdo, $staff['user_id'], 'front_desk', 'Front Desk logged in');
                header("Location: /bella_vista/frontdesk/dashboard.php");
            } else {
                $_SESSION['staff_id'] = $staff['user_id'];
                logActivity($pdo, $staff['user_id'], 'staff', 'Staff logged in');
                header("Location: /bella_vista/staff/dashboard.php");
            }
            exit;
        } else {
            logActivity($pdo, null, 'staff_portal', "Failed staff/admin login: $email");
            $error = "Invalid Staff/Admin credentials.";
        }
    }
}

$captchaToken = generateCaptchaToken($secret);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Staff & Admin Login | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-stone-900 min-h-screen flex items-center justify-center p-6">
  <div class="bg-white max-w-md w-full rounded-2xl p-8 shadow-2xl">
    <span class="text-xs font-bold uppercase tracking-widest text-[#C5A059]">Authorized Personnel Only</span>
    <h2 class="text-2xl font-bold text-[#1B3B2B] mt-1 mb-6">Staff & Management Portal</h2>

    <?php if ($error): ?>
      <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-2 rounded-lg text-sm mb-4"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" class="space-y-4">
      <input type="hidden" name="captcha_token" value="<?= htmlspecialchars($captchaToken) ?>">
      <input type="email" name="email" placeholder="Staff / Manager / Owner Email" required class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
      <input type="password" name="password" placeholder="Password" required class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
      <div>
        <img src="captcha.php?token=<?= urlencode($captchaToken) ?>" id="captchaImg" class="rounded-lg border border-stone-300 mb-2">
        <input type="text" name="captcha" placeholder="Enter CAPTCHA" required autocomplete="off" class="w-full border border-stone-300 rounded-lg px-3 py-2.5">
        <button type="button" onclick="window.location.reload()" class="text-xs text-[#1B3B2B] underline mt-1">Refresh CAPTCHA</button>
      </div>
      <button type="submit" class="w-full bg-[#1B3B2B] text-white font-bold py-3 rounded-lg hover:bg-[#27523c]">Access Portal</button>
    </form>
    <p class="mt-4 text-center"><a href="index.php" class="text-stone-500 text-xs underline">← Back to Public Home</a></p>
  </div>
</body>
</html>