<?php
session_start();
require '../config/db.php';
require '../config/activity_log.php';

if (isset($_SESSION['staff_id']) || isset($_SESSION['owner_id'])) {
    $uid  = $_SESSION['staff_id'] ?? $_SESSION['owner_id'];
    $role = $_SESSION['role'] ?? 'staff';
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

header("Location: staff_login.php");
exit;