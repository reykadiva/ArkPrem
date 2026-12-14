<?php
require 'config.php';
require 'core.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit;
}

$csrf = (string)($_POST['csrf'] ?? '');
if ($csrf === '' || empty($_SESSION['ark_logout_csrf']) || !hash_equals((string)$_SESSION['ark_logout_csrf'], $csrf)) {
    http_response_code(403);
    exit('Forbidden');
}

$type = isset($_POST['type']) ? $_POST['type'] : '';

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
