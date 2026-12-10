<?php
require '../config/session.php';
startRoleSession('owner');
session_unset();
session_destroy();
header("Location: ../public/staff_login.php");
exit;