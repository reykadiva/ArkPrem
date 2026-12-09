<?php
/**
 * ====================================================================
 * ArkPrem - BUAT PESANAN AKUN PREMIUM (stok Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/arbakti.php';
arb_migrate();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: premium-arb.php');
    exit;
}

if (!arb_ready()) {
    header('Location: premium-arb.php?err=' . urlencode('Katalog premium sedang tidak tersedia.'));
    exit;
}

$pid = (int)($_POST['pid'] ?? 0);
$row = null;
if ($pid > 0) {
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$pid AND source='premium' AND status=1 LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
}
if (!$row) {
    header('Location: premium-arb.php?err=' . urlencode('Paket tidak ditemukan atau stok habis.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$price = $is_reseller ? (float)$row['price_reseller'] : (float)$row['price_buyer'];
if ($price <= 0) $price = (float)$row['price_buyer'];
if ($price <= 0) {
    header('Location: premium-arb.php?err=' . urlencode('Harga paket belum diatur admin.'));
    exit;
}

$trx = 'TRX-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
$product_name = (string)$row['name'];
$qty = 1;

$esc = function ($v) use ($conn) { return mysqli_real_escape_string($conn, (string)$v); };

$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_variant', 'arb_target'];
$values = [
    "'" . $esc($trx) . "'",
    '0',
    (string)$qty,
    "'" . $esc($is_reseller ? (string)($reseller['whatsapp'] ?? '') : '') . "'",
    "'" . $esc($price) . "'",
    "'WAITING'",
    "'" . $esc($product_name) . "'",
    "'" . ($is_reseller ? 'reseller' : 'buyer') . "'",
    "'automatic'",
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    "'premium'",
    "'" . $esc($row['ext_id']) . "'",
    "'" . $esc($row['variant']) . "'",
    "''",
];

$ok = mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $values) . ")");
if (!$ok) {
    header('Location: premium-arb.php?err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

$bill = arb_create_bill($trx, $price, [
    'name' => $is_reseller ? (string)($reseller['name'] ?? 'Reseller') : 'Customer ' . ark_setting('web_name', 'ArkPrem'),
    'phone' => $is_reseller ? (string)($reseller['whatsapp'] ?? '') : '',
], $product_name);

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    $safe = $esc($msg);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='" . $esc($trx) . "' LIMIT 1");
    header('Location: premium-arb.php?err=' . urlencode('Pembayaran gagal disiapkan: ' . $msg));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
