<?php
require_once __DIR__ . '/session_boot.php';
session_unset();
session_destroy();
header("Location: admin_login.php");
exit();