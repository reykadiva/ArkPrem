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
require_once __DIR__ . '/includes/shopee.php';
require_once __DIR__ . '/includes/order_wallet.php';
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

$orderCsrfOk = ark_order_csrf_valid($_POST['csrf'] ?? '');
$checkoutToken = (string)($_POST['checkout_token'] ?? '');
$paymentMethod = strtolower(trim((string)($_POST['payment_method'] ?? 'qris')));
if (!in_array($paymentMethod, ['qris', 'wallet'], true)) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Metode pembayaran tidak dikenali.'));
    exit;
}
if (!$orderCsrfOk || !ark_checkout_token_valid($checkoutToken)) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Sesi checkout tidak valid. Muat ulang halaman lalu coba lagi.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$actorResellerId = $is_reseller ? (int)($reseller['id'] ?? 0) : 0;
if ($paymentMethod === 'wallet' && (!$is_reseller || !$reseller || !ark_order_wallet_ready($conn))) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Saldo Deposit belum tersedia untuk checkout ini.'));
    exit;
}
$existingOrder = ark_order_find_by_token($conn, $checkoutToken);
if ($existingOrder) {
    if (!ark_order_token_owned($existingOrder, $actorResellerId)) {
        header('Location: ' . $back . $restore . '&err=' . urlencode('Sesi checkout tidak valid. Muat ulang halaman lalu coba lagi.'));
        exit;
    }
    header('Location: pay.php?trx=' . urlencode((string)$existingOrder['trx_local']));
    exit;
}

if ($wa === '') {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Nomor WhatsApp wajib diisi dengan benar, contoh 81234567890.'));
    exit;
}

if ($sku === '' || mb_strlen($target) < 3 || mb_strlen($target) > 40) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('ID tujuan wajib diisi minimal 3 karakter.'));
    exit;
}
if (!preg_match('/^[A-Za-z0-9 ().|#@-]+$/', $target)) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Format ID tidak dikenali. Gunakan huruf, angka, spasi, pagar (#), @, atau kurung.'));
    exit;
}

$s = mysqli_real_escape_string($conn, $sku);
$q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND ext_id='$s' AND status=1 LIMIT 1");
$product = $q ? mysqli_fetch_assoc($q) : null;
if (!$product) {
    header('Location: topup.php?err=' . urlencode('Produk tidak ditemukan atau sedang tidak dijual.'));
    exit;
}

$web_name = ark_setting('web_name', 'ArkPrem');

// Cek ID game. Kalau cakupan idgame belum ada, pesanan tetap lanjut.
$gate = arb_idgame_gate($sku, $target);
if (empty($gate['pass'])) {
    $why = (string)($gate['error'] ?? '');
    if (function_exists('ark_log_system')) {
        ark_log_system('Top Up Game - Cek ID', $why !== '' ? $why : 'ID tidak ditemukan.', [
            'provider' => 'Arbakti', 'event' => 'idgame.check', 'product' => (string)($product['name'] ?? $sku),
            'wa' => $wa, 'extra' => ['sku' => $sku, 'target' => $target],
        ]);
    }
    header('Location: ' . $back . $restore . '&err=' . urlencode('ID akun game tidak dapat diverifikasi. Periksa User ID dan Zone, atau hubungi admin.'));
    exit;
}
$nick = (string)($gate['name'] ?? '');

$price = $is_reseller ? (float)$product['price_reseller'] : (float)$product['price_buyer'];
if ($price <= 0) $price = (float)$product['price_buyer'];
if ($price <= 0) {
    header('Location: ' . $back . $restore . '&err=' . urlencode('Harga produk belum diatur admin.'));
    exit;
}

$product_name = (string)$product['name'];
$target_wa = $wa;

// Pembayaran Saldo Deposit: harga reseller langsung dari DB, tanpa biaya QRIS.
if ($paymentMethod === 'wallet') {
    $walletAmount = (int)$price;
    if ($walletAmount <= 0) {
        header('Location: ' . $back . $restore . '&err=' . urlencode('Harga produk belum diatur admin.'));
        exit;
    }
    $walletTrx = 'TRX-W' . strtoupper(substr(hash('sha256', $checkoutToken), 0, 12));
    $walletResult = ark_order_wallet_checkout($conn, [
        'trx_local' => $walletTrx,
        'product_name' => $product_name,
        'qty' => 1,
        'target_wa' => $target_wa !== '' ? $target_wa : $target,
        'reseller_id' => $actorResellerId,
        'arb_source' => 'topup',
        'arb_ext_id' => (string)$product['ext_id'],
        'arb_variant' => '',
        'arb_target' => $target,
        'arb_note' => null,
    ], $checkoutToken);
    if (empty($walletResult['ok'])) {
        if (!empty($walletResult['no_order'])) {
            header('Location: ' . $back . $restore . '&err=' . urlencode((string)($walletResult['error'] ?? 'Saldo Deposit belum dapat digunakan.')));
        } else {
            header('Location: ' . (string)($walletResult['redirect'] ?? ('pay.php?trx=' . urlencode($walletTrx))));
        }
        exit;
    }
    header('Location: ' . (string)($walletResult['redirect'] ?? ('pay.php?trx=' . urlencode($walletTrx))));
    exit;
}

// Biaya layanan QRIS 1.5% + Rp 100 ditanggung pembeli
$basePrice = (int)$price;
$totalPayment = (int)ceil(($basePrice + 100) / 0.985);
$serviceFee = $totalPayment - $basePrice;

$trx = 'TRX-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_target'];
$vals = [
    $trx,
    '0',
    (string)$qty,
    mysqli_real_escape_string($conn, mb_substr($target_wa !== '' ? $target_wa : $target, 0, 25)),
    (string)$totalPayment,
    'WAITING',
    mysqli_real_escape_string($conn, $product_name),
    $is_reseller ? 'reseller' : 'buyer',
    'automatic',
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    'topup',
    mysqli_real_escape_string($conn, (string)$product['ext_id']),
    mysqli_real_escape_string($conn, $target),
];
ark_order_append_meta_columns($conn, $cols, $vals, 'qris', $checkoutToken);
$escaped = [];
foreach ($vals as $v) {
    $escaped[] = $v === 'NULL' ? 'NULL' : "'" . $v . "'";
}
$ok = false;
try {
    $ok = (bool)mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $escaped) . ")");
} catch (Throwable $e) {
    $ok = false;
    if (function_exists('ark_log_system')) {
        ark_log_system('Checkout - database', $e->getMessage(), [
            'provider' => 'Lokal', 'event' => 'db.insert',
            'product' => (string)$product_name, 'wa' => (string)$target_wa,
            'extra' => ['trx' => $trx],
        ]);
    }
}
if (!$ok) {
    $dupe = ark_order_find_by_token($conn, $checkoutToken);
    if ($dupe && ark_order_token_owned($dupe, $actorResellerId)) {
        header('Location: pay.php?trx=' . urlencode((string)$dupe['trx_local']));
        exit;
    }
    header('Location: ' . $back . $restore . '&err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

if ($nick !== '') arb_trx_append_account($trx, 'Nama akun: ' . $nick);

$bill = shopee_create_invoice($trx, $totalPayment, $product_name . ' - ' . $target);

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    if (function_exists('ark_log_system')) {
        ark_log_system('Top Up Game - QRIS', $msg, [
            'provider' => 'Arbakti', 'event' => 'invoice.create', 'product' => $product_name, 'wa' => $target_wa,
            'extra' => ['trx' => $trx, 'amount' => $price, 'target' => $target],
        ]);
    }
    $public = function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal dibuat karena kendala sistem sementara. Silakan coba beberapa saat lagi atau segera hubungi admin.';
    $safe = mysqli_real_escape_string($conn, $public);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='$trx' LIMIT 1");
    header('Location: ' . $back . $restore . '&err=' . urlencode($public));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
