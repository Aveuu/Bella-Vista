<?php
session_start();

function requireRole(array $allowedRoles) {
    if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], $allowedRoles)) {
        header("Location: ../public/login.php?error=unauthorized");
        exit();
    }
}
?>