<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$type = isset($_GET['type']) ? $_GET['type'] : '';

if ($type === 'admin') {
    unset($_SESSION['admin_logged']);
    header("Location: admin.php");
    exit;
} else {
    // Default logout reseller
    unset($_SESSION['reseller_id']);
    unset($_SESSION['reseller_username']);
    unset($_SESSION['reseller_name']);
    
    // Hapus seluruh session jika tidak ada session admin
    if (!isset($_SESSION['admin_logged'])) {
        session_unset();
        session_destroy();
    }
    header("Location: login.php");
    exit;
}
?>