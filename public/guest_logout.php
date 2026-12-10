<?php
session_start();
$_SESSION = [];
session_destroy();
header("Location: /bella_vista/public/index.php");
exit;