<?php
require '../config/session.php';
startRoleSession('manager');
require '../config/db.php';
require '../config/activity_log.php';

if (isset($_SESSION['staff_id']) || isset($_SESSION['owner_id'])) {
    $uid  = $_SESSION['staff_id'] ?? $_SESSION['owner_id'];
    $role = $_SESSION['role'] ?? 'manager';
    logActivity($pdo, $uid, $role, ucfirst($role) . ' logged out');
}

$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();

header("Location: ../public/staff_login.php");
exit;