<?php
session_start();
session_unset();
session_destroy();
header("Location: ../public/guest_login.php");
exit;