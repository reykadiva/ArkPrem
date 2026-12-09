<?php
/**
 * ====================================================================
 * ArkPrem - BUAT PESANAN SOSMED BOOSTER (Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: sosmed.php');
    exit;
}

if (!arb_ready()) {
    header('Location: sosmed.php?err=' . urlencode('Sosmed booster sedang tidak tersedia.'));
    exit;
}

$serviceId = (int)($_POST['service_id'] ?? 0);
$target = trim((string)($_POST['target'] ?? ''));
$qty = (int)($_POST['qty'] ?? 0);
$serviceName = trim((string)($_POST['service_name'] ?? ''));

$back = 'sosmed.php?service=' . $serviceId;
if ($serviceId <= 0) {
    header('Location: sosmed.php?err=' . urlencode('Layanan tidak dikenal.'));
    exit;
}
if (mb_strlen($target) < 3 || mb_strlen($target) > 180) {
    header('Location: ' . $back . '&err=' . urlencode('Target wajib diisi 3 sampai 180 karakter.'));
    exit;
}

$list = arb_sosmed_services();
$service = null;
foreach ($list['items'] as $item) {
    if ((int)$item['id'] === $serviceId) { $service = $item; break; }
}
if (!$service) {
    header('Location: sosmed.php?err=' . urlencode('Layanan tidak tersedia lagi. Muat ulang halaman.'));
    exit;
}

$min = max(1, (int)$service['min']);
$max = (int)$service['max'];
if ($qty < $min) {
    header('Location: ' . $back . '&err=' . urlencode('Jumlah minimal ' . $min . ' unit.'));
    exit;
}
if ($max > 0 && $qty > $max) {
    header('Location: ' . $back . '&err=' . urlencode('Jumlah maksimal ' . $max . ' unit.'));
    exit;
}

$sellPer1000 = arb_price_for((float)$service['price']);
$price = (int)ceil($sellPer1000 * $qty / 1000);
if ($price < 1) {
    header('Location: ' . $back . '&err=' . urlencode('Harga layanan belum diatur admin.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$web_name = ark_setting('web_name', 'ArkPrem');

$trx = 'SMD-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
$productName = mb_substr(($serviceName !== '' ? $serviceName : $service['name']) . ' · ' . $qty . ' unit', 0, 190);
$meta = json_encode(['service' => $serviceId]);

$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_variant', 'arb_target'];
$vals = [
    $trx,
    '0',
    (string)$qty,
    '',
    (string)$price,
    'WAITING',
    mysqli_real_escape_string($conn, $productName),
    $is_reseller ? 'reseller' : 'buyer',
    'automatic',
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    'sosmed',
    (string)$serviceId,
    mysqli_real_escape_string($conn, $meta),
    mysqli_real_escape_string($conn, mb_substr($target, 0, 96)),
];
$escaped = [];
foreach ($vals as $v) {
    $escaped[] = $v === 'NULL' ? 'NULL' : "'" . $v . "'";
}
if (!mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $escaped) . ")")) {
    header('Location: ' . $back . '&err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

$bill = arb_create_bill($trx, $price, [
    'name' => $is_reseller ? (string)($reseller['name'] ?? 'Reseller') : 'Customer ' . $web_name,
], $productName);

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    $safe = mysqli_real_escape_string($conn, $msg);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='$trx' LIMIT 1");
    header('Location: ' . $back . '&err=' . urlencode('Pembayaran gagal disiapkan: ' . $msg));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
