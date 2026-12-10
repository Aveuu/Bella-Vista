<?php
require '../config/auth_guard.php';
requireRole(['owner']);
require '../config/db.php';

$actor_id = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_user') {
        $full_name = trim($_POST['full_name'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $password  = $_POST['password'] ?? '';
        $role      = $_POST['role'] ?? 'front_desk';

        if (!$full_name || !$email || !$password || !in_array($role, ['guest', 'front_desk', 'manager', 'owner'])) {
            header("Location: dashboard.php?error=" . urlencode("All user fields and a valid role are required."));
            exit;
        }

        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            createRoleUser($pdo, $role, [
                'full_name' => $full_name,
                'email' => $email,
                'phone' => $phone,
                'password' => $hash,
                'password_hash' => $hash,
                'status' => 'active'
            ]);

            $log = $pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'USER_CREATED', ?)");
            $log->execute([$actor_id, "Created {$role} account for {$full_name} ({$email})"]);

            header("Location: dashboard.php?msg=" . urlencode("Account created for {$full_name} ({$role})."));
            exit;
        } catch (PDOException $e) {
            header("Location: dashboard.php?error=" . urlencode("Email already exists in the system."));
            exit;
        }
    }

    if ($action === 'update_user') {
        $target_id = (int)($_POST['user_id'] ?? 0);
        $new_role  = $_POST['role'] ?? '';
        $status    = $_POST['status'] ?? '';

        if ($target_id === $actor_id && $status === 'inactive') {
            header("Location: dashboard.php?error=" . urlencode("You cannot deactivate your own Owner account."));
            exit;
        }

        if ($target_id && in_array($new_role, ['guest', 'front_desk', 'manager', 'owner']) && in_array($status, ['active', 'inactive'])) {
            $uStmt = $pdo->prepare("SELECT email FROM users WHERE user_id = ?");
            $uStmt->execute([$target_id]);
            $targetEmail = $uStmt->fetchColumn();

            changeRoleUser($pdo, $target_id, $new_role, ['status' => $status]);

            $log = $pdo->prepare("INSERT INTO audit_logs (actor_user_id, action_type, details) VALUES (?, 'USER_ROLE_UPDATED', ?)");
            $log->execute([$actor_id, "Updated {$targetEmail} to role={$new_role}, status={$status}"]);

            header("Location: dashboard.php?msg=" . urlencode("Updated {$targetEmail} ({$new_role} / {$status})."));
            exit;
        }
    }
}

header("Location: dashboard.php");
exit;