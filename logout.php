<?php
require 'config.php';
require 'core.php';

$type = isset($_GET['type']) ? $_GET['type'] : '';

if ($type === 'admin') {
    unset($_SESSION['admin_logged']);
    header("Location: admin.php");
    exit;
}

// Logout reseller: cabut token sesi persisten + cookie ingat-sesi
ark_remember_clear();
unset($_SESSION['reseller_id'], $_SESSION['reseller_username'], $_SESSION['reseller_name'], $_SESSION['ark_login_at']);

if (!isset($_SESSION['admin_logged'])) {
    session_unset();
    session_destroy();
}

header("Location: index.php");
exit;
