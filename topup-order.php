<?php
/**
 * ====================================================================
 * ArkPrem - BUAT PESANAN TOP UP (Arbakti)
 * ====================================================================
 * Membuat transaksi lokal, menagih lewat Payment Gateway Otomatis,
 * lalu mengarahkan pembeli ke halaman invoice.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: topup.php');
    exit;
}

if (!arb_ready()) {
    header('Location: topup.php?err=' . urlencode('Top up sedang tidak tersedia.'));
    exit;
}

$sku = trim((string)($_POST['sku'] ?? ''));
$id_in = trim((string)($_POST['target'] ?? ''));
$zone_in = trim((string)($_POST['zone'] ?? ''));
// Form punya kolom Zone sendiri; bentuk lama "1234|5678" di satu kolom tetap diterima.
$target = $zone_in !== '' ? trim($id_in . ' ' . $zone_in) : $id_in;
$wa = ark_wa_normalize((string)($_POST['wa'] ?? ''));
$region = strtoupper(trim((string)($_POST['region'] ?? '')));
$qty = 1;

$back = 'topup.php';
if ($sku !== '') $back .= '?brand=' . urlencode((string)($_POST['brand'] ?? '')) . '&sku=' . urlencode($sku);
if ($region !== '') $back .= '&region=' . urlencode($region);
$restore = ($id_in !== '' ? '&target=' . urlencode($id_in) : '') . ($zone_in !== '' ? '&zone=' . urlencode($zone_in) : '');

if ($wa === '') {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Nomor WhatsApp wajib diisi dengan benar, contoh 81234567890.'));
    exit;
}

if ($sku === '' || mb_strlen($target) < 3 || mb_strlen($target) > 40) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('ID tujuan wajib diisi minimal 3 karakter.'));
    exit;
}
if (!preg_match('/^[A-Za-z0-9 ().|_-]+$/', $target)) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Format ID tidak dikenali. Gunakan huruf, angka, spasi, atau kurung.'));
    exit;
}

$s = mysqli_real_escape_string($conn, $sku);
$q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND ext_id='$s' AND status=1 LIMIT 1");
$product = $q ? mysqli_fetch_assoc($q) : null;
if (!$product) {
    header('Location: topup.php?err=' . urlencode('Produk tidak ditemukan atau sedang tidak dijual.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$web_name = ark_setting('web_name', 'ArkPrem');

// Cek ID game. Kalau cakupan idgame belum ada, pesanan tetap lanjut.
$gate = arb_idgame_gate($sku, $target);
if (empty($gate['pass'])) {
    $why = $gate['error'] !== '' ? $gate['error'] : 'ID tidak ditemukan di server game.';
    header('Location: ' . $back . $restore . '&err=' . urlencode($why));
    exit;
}
$nick = (string)($gate['name'] ?? '');

$price = $is_reseller ? (float)$product['price_reseller'] : (float)$product['price_buyer'];
if ($price <= 0) $price = (float)$product['price_buyer'];
if ($price <= 0) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Harga produk belum diatur admin.'));
    exit;
}

$trx = 'TRX-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
$product_name = (string)$product['name'];
$target_wa = $wa;

$cost_modal = (float)($product['price_modal'] ?? 0) * max(1, (int)$qty);
$profit = ark_trx_profit($price, $cost_modal);
$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_target', 'cost_modal', 'profit_net'];
$vals = [
    $trx,
    '0',
    (string)$qty,
    mysqli_real_escape_string($conn, mb_substr($target_wa !== '' ? $target_wa : $target, 0, 25)),
    (string)$price,
    'WAITING',
    mysqli_real_escape_string($conn, $product_name),
    $is_reseller ? 'reseller' : 'buyer',
    'automatic',
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    'topup',
    mysqli_real_escape_string($conn, (string)$product['ext_id']),
    mysqli_real_escape_string($conn, $target),
    (string)$profit['cost'],
    (string)$profit['profit'],
];
$escaped = [];
foreach ($vals as $v) {
    $escaped[] = $v === 'NULL' ? 'NULL' : "'" . $v . "'";
}
$ok = mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $escaped) . ")");
if (!$ok) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

if ($nick !== '') arb_trx_append_account($trx, 'Nama akun: ' . $nick);

$bill = arb_create_bill($trx, $price, [
    'name' => $is_reseller ? (string)($reseller['name'] ?? 'Reseller') : 'Customer ' . $web_name,
    'phone' => $target_wa,
], $product_name . ' → ' . $target, 'QRIS', '');

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    $safe = mysqli_real_escape_string($conn, $msg);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='$trx' LIMIT 1");
    header('Location: ' . $back . $restore . '&err=' . urlencode('Pembayaran gagal disiapkan: ' . $msg));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
