<?php
require '../config/session.php';
startRoleSession('login');
require '../config/db.php';
if (file_exists('../config/vault_helper.php')) {
    require_once '../config/vault_helper.php';
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS password_resets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL,
        token_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_email (email),
        INDEX idx_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$message = '';
$error   = '';
$resetLinkPreview = '';
$token   = trim($_GET['token'] ?? $_POST['token'] ?? '');
$emailQ  = trim($_GET['email'] ?? $_POST['email'] ?? '');

$hasVault  = function_exists('bvEncryptVaultPassword');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fpAction = $_POST['fp_action'] ?? 'request_link';

    if ($fpAction === 'request_link') {
        date_default_timezone_set('Asia/Manila');
        $email = strtolower(trim($_POST['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $uStmt = $pdo->prepare("SELECT user_id, email FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
            $uStmt->execute([$email]);
            $u = $uStmt->fetch(PDO::FETCH_ASSOC);

            if ($u) {
                $rawToken  = bin2hex(random_bytes(24));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = date('Y-m-d H:i:s', strtotime('+30 minutes'));

                $pdo->prepare("INSERT INTO password_resets (email, token_hash, expires_at) VALUES (?, ?, ?)")
                    ->execute([$u['email'], $tokenHash, $expiresAt]);

                $resetLinkPreview = "/bella_vista/public/forgot_password.php?email=" . urlencode($u['email']) . "&token=" . urlencode($rawToken);
            }

            $message = 'If that email exists in our system, a password reset link has been generated (valid for 30 minutes).';
        }
    } elseif ($fpAction === 'reset_password') {
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $rawToken = trim($_POST['token'] ?? '');
        $newPass  = $_POST['new_password'] ?? '';
        $confPass = $_POST['confirm_password'] ?? '';

        if ($email === '' || $rawToken === '') {
            $error = 'Invalid or incomplete reset link.';
        } elseif (strlen($newPass) < 8) {
            $error = 'New password must be at least 8 characters.';
        } elseif ($newPass !== $confPass) {
            $error = 'Passwords do not match.';
        } else {
            date_default_timezone_set('Asia/Manila');
            $hashToCheck = hash('sha256', $rawToken);
            $rStmt = $pdo->prepare("
                SELECT id, expires_at, used_at FROM password_resets
                WHERE LOWER(email) = LOWER(?)
                  AND token_hash = ?
                ORDER BY id DESC LIMIT 1
            ");
            $rStmt->execute([$email, $hashToCheck]);
            $row = $rStmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !empty($row['used_at']) || strtotime((string)$row['expires_at']) < time()) {
                $error = 'This reset link is invalid or has already expired.';
            } else {
                $uStmt = $pdo->prepare("SELECT user_id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
                $uStmt->execute([$email]);
                $userId = (int)$uStmt->fetchColumn();

                if ($userId <= 0) {
                    $error = 'No account is associated with this reset link.';
                } else {
                    $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                    $passwordFields = [
                        'password' => $newHash,
                        'password_hash' => $newHash
                    ];
                    if ($hasVault) {
                        $passwordFields['password_vault'] = bvEncryptVaultPassword($newPass);
                    }
                    updateRoleUser($pdo, $userId, $passwordFields);

                    $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")
                        ->execute([$row['id']]);

                    $message = 'Password updated successfully. You can now sign in with your new password.';
                    $token   = '';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Forgot Password | Bella Vista Hotel &amp; Events Place</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-[#FAF7F9] text-[#261C24] flex items-center justify-center p-6">
  <div class="w-full max-w-md bg-white rounded-3xl shadow-xl border border-stone-200 overflow-hidden">
    <div class="bg-[#1E0733] text-white px-8 py-6 text-center">
      <span class="text-xs uppercase tracking-[0.2em] text-[#CA9BF7] font-bold">Bella Vista Hotel &amp; Events Place</span>
      <h1 class="text-2xl font-bold mt-1"><?= $token !== '' ? 'Set New Password' : 'Forgot Password' ?></h1>
    </div>

    <div class="p-8 space-y-4 text-sm">
      <?php if ($error): ?>
        <div class="bg-red-100 border border-red-300 text-red-800 px-4 py-2.5 rounded-xl text-xs font-semibold">
          <?= htmlspecialchars($error) ?>
        </div>
      <?php endif; ?>

      <?php if ($message): ?>
        <div class="bg-emerald-100 border border-emerald-300 text-emerald-900 px-4 py-3 rounded-xl text-xs font-semibold space-y-2">
          <div><?= htmlspecialchars($message) ?></div>
          <?php if ($resetLinkPreview !== ''): ?>
            <div class="pt-1">
              <span class="block text-[11px] text-emerald-800 mb-1">Local Reset Link:</span>
              <a href="<?= htmlspecialchars($resetLinkPreview) ?>" class="underline font-bold break-all text-emerald-950">
                <?= htmlspecialchars($resetLinkPreview) ?>
              </a>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($token !== ''): ?>
        <form method="POST" class="space-y-4">
          <input type="hidden" name="fp_action" value="reset_password">
          <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
          <div>
            <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Email Address</label>
            <input type="email" name="email" value="<?= htmlspecialchars($emailQ) ?>" required class="w-full border border-stone-300 rounded-xl px-3.5 py-2.5">
          </div>
          <div>
            <label class="block text-xs font-bold uppercase text-stone-600 mb-1">New Password</label>
            <input type="password" name="new_password" minlength="8" required class="w-full border border-stone-300 rounded-xl px-3.5 py-2.5">
          </div>
          <div>
            <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Confirm New Password</label>
            <input type="password" name="confirm_password" minlength="8" required class="w-full border border-stone-300 rounded-xl px-3.5 py-2.5">
          </div>
          <button type="submit" class="w-full bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold py-3 rounded-xl transition">
            Save New Password
          </button>
        </form>
      <?php else: ?>
        <form method="POST" class="space-y-4">
          <input type="hidden" name="fp_action" value="request_link">
          <div>
            <label class="block text-xs font-bold uppercase text-stone-600 mb-1">Account Email Address</label>
            <input type="email" name="email" value="<?= htmlspecialchars($emailQ) ?>" required placeholder="you@bellavista.ph" class="w-full border border-stone-300 rounded-xl px-3.5 py-2.5">
          </div>
          <button type="submit" class="w-full bg-[#66315D] hover:bg-[#4D1C35] text-white font-bold py-3 rounded-xl transition">
            Generate Reset Link
          </button>
        </form>
      <?php endif; ?>

      <div class="text-center text-xs text-stone-600 pt-2 space-y-1">
        <p><a href="/bella_vista/manager/login.php" class="font-bold underline">Back to Portal Login</a></p>
        <p><a href="/bella_vista/public/index.php" class="text-stone-500 hover:underline">&larr; Back to Homepage</a></p>
      </div>
    </div>
  </div>
</body>
</html>