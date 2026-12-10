<?php
/**
 * ====================================================================
 * ArkPrem - BUAT PESANAN NOMOR KOSONG (Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: nomor-kosong.php');
    exit;
}

$back = 'nomor-kosong.php';

if (!arb_ready()) {
    header('Location: ' . $back . '?err=' . urlencode('Nomor kosong sedang tidak tersedia.'));
    exit;
}

$serviceId = (int)($_POST['service_id'] ?? 0);
$numberId = (int)($_POST['number_id'] ?? 0);
$providerId = trim((string)($_POST['provider_id'] ?? ''));
$operatorId = (int)($_POST['operator_id'] ?? 1);
$wa = preg_replace('/[^0-9]/', '', (string)($_POST['wa'] ?? ''));
$serviceName = trim((string)($_POST['service_name'] ?? ''));
$operatorName = trim((string)($_POST['operator_name'] ?? ''));

$backDetail = $back . '?service=' . $serviceId . '&number=' . $numberId;

if ($serviceId <= 0 || $numberId <= 0 || $providerId === '') {
    header('Location: ' . $back . '?err=' . urlencode('Pilihan nomor tidak lengkap.'));
    exit;
}
if (strlen($wa) < 8 || strlen($wa) > 16) {
    header('Location: ' . $backDetail . '&err=' . urlencode('Nomor WhatsApp wajib diisi 8 sampai 16 digit.'));
    exit;
}

// Harga diambil dari daftar operator resmi supaya tidak bisa diubah dari form.
$operators = arb_otp_providers($serviceId, $numberId);
if (empty($operators['items'])) {
    $operators = arb_otp_operators($serviceId, $numberId, false, '', $providerId);
}
$picked = null;
foreach ($operators['items'] as $op) {
    if ((string)$op['provider_id'] === $providerId) { $picked = $op; break; }
}
if (!$picked) {
    header('Location: ' . $backDetail . '&err=' . urlencode('Operator tidak tersedia lagi. Muat ulang halaman.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$web_name = ark_setting('web_name', 'ArkPrem');
$price = arb_price_for((float)$picked['price']);
if ($price <= 0) {
    header('Location: ' . $backDetail . '&err=' . urlencode('Harga layanan belum diatur admin.'));
    exit;
}

$trx = 'OTP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
$productName = trim(($serviceName !== '' ? $serviceName : 'Nomor Kosong') . ' · ' . ($operatorName !== '' ? $operatorName : $providerId));
$meta = json_encode([
    'service_id' => $serviceId,
    'number_id' => $numberId,
    'provider_id' => $providerId,
    'operator_id' => $operatorId,
]);

$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_variant', 'arb_target'];
$vals = [
    $trx,
    '0',
    '1',
    mysqli_real_escape_string($conn, mb_substr($wa, 0, 25)),
    (string)$price,
    'WAITING',
    mysqli_real_escape_string($conn, mb_substr($productName, 0, 190)),
    $is_reseller ? 'reseller' : 'buyer',
    'automatic',
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    'otp',
    (string)$serviceId,
    mysqli_real_escape_string($conn, $meta),
    mysqli_real_escape_string($conn, $wa),
];
$escaped = [];
foreach ($vals as $v) {
    $escaped[] = $v === 'NULL' ? 'NULL' : "'" . $v . "'";
}
if (!mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $escaped) . ")")) {
    header('Location: ' . $backDetail . '&err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

setcookie('ark_wa', $wa, time() + 2592000, '/', '', false, true);

$bill = arb_create_bill($trx, $price, [
    'name' => $is_reseller ? (string)($reseller['name'] ?? 'Reseller') : 'Customer ' . $web_name,
    'phone' => $wa,
], $productName);

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    $safe = mysqli_real_escape_string($conn, $msg);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='$trx' LIMIT 1");
    header('Location: ' . $backDetail . '&err=' . urlencode('Pembayaran gagal disiapkan: ' . $msg));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
