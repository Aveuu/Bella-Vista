<?php
require '../config/session.php';
startRoleSession('owner');
header('Content-Type: application/json');

require '../config/db.php';
require_once '../config/vault_helper.php';

if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized session. Owner access only.']);
    exit;
}

$targetUserId = (int)($_POST['target_user_id'] ?? 0);
$authPassword = $_POST['auth_password'] ?? '';

if ($targetUserId <= 0 || $authPassword === '') {
    echo json_encode(['success' => false, 'message' => 'Please enter your Owner authentication password.']);
    exit;
}

// Verify Owner password
$authStmt = $pdo->prepare("SELECT user_id, COALESCE(NULLIF(password, ''), password_hash) AS password FROM users WHERE user_id = ? AND role = 'owner' LIMIT 1");
$authStmt->execute([$_SESSION['owner_id']]);
$ownerUser = $authStmt->fetch(PDO::FETCH_ASSOC);

if (!$ownerUser || (!password_verify($authPassword, $ownerUser['password']) && $authPassword !== $ownerUser['password'])) {
    echo json_encode(['success' => false, 'message' => 'Incorrect Owner authentication password. Access denied.']);
    exit;
}

// Kunin ang guest record
$targetStmt = $pdo->prepare("SELECT full_name, password, password_vault FROM users WHERE user_id = ? AND LOWER(role) = 'guest' LIMIT 1");
$targetStmt->execute([$targetUserId]);
$targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    echo json_encode(['success' => false, 'message' => 'Guest account not found.']);
    exit;
}

$plainPassword = bvDecryptVaultPassword($targetUser['password_vault']);

// Auto-migrate kung plain-text pa ang laman ng password column
if ($plainPassword === null && !empty($targetUser['password']) && strpos($targetUser['password'], '$2y$') !== 0 && strpos($targetUser['password'], '$2a$') !== 0) {
    $plainPassword = $targetUser['password'];
    updateRoleUser($pdo, $targetUserId, [
        'password_vault' => bvEncryptVaultPassword($plainPassword)
    ]);
}

if ($plainPassword === null) {
    echo json_encode([
        'success' => false,
        'message' => 'No encrypted vault record yet (old account). Have the guest sign in once, or click "Manage" -> Set New Password to sync it to the Vault.'
    ]);
    exit;
}

echo json_encode([
    'success'  => true,
    'password' => $plainPassword
]);