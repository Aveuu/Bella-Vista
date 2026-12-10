<?php
function startRoleSession(string $role): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $map = [
        'owner'      => 'BV_OWNER_SESS',
        'manager'    => 'BV_MANAGER_SESS',
        'front_desk' => 'BV_FRONTDESK_SESS',
        'staff'      => 'BV_STAFF_SESS',
        'login'      => 'BV_LOGIN_SESS',
    ];

    $name = $map[$role] ?? 'BV_LOGIN_SESS';
    session_name($name);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}