<?php
/**
 * ====================================================================
 * ArkPrem - BUAT PESANAN SOSMED BOOSTER (Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
require_once __DIR__ . '/includes/shopee.php';
require_once __DIR__ . '/includes/order_wallet.php';
arb_migrate();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: sosmed.php');
    exit;
}

if (!arb_ready()) {
    header('Location: sosmed.php?err=' . urlencode('Sosmed booster sedang tidak tersedia.'));
    exit;
}

$productId = (int)($_POST['product_id'] ?? $_POST['service_id'] ?? 0);
$target = trim((string)($_POST['target'] ?? ''));
$comments = str_replace("\r\n", "\n", trim((string)($_POST['comments'] ?? '')));
$wa = ark_wa_normalize((string)($_POST['wa'] ?? ''));
$qty = (int)($_POST['qty'] ?? 0);

if ($productId <= 0) {
    header('Location: sosmed.php?err=' . urlencode('Layanan tidak dikenal.'));
    exit;
}

$back = 'sosmed.php?service=' . $productId;

$orderCsrfOk = ark_order_csrf_valid($_POST['csrf'] ?? '');
$checkoutToken = (string)($_POST['checkout_token'] ?? '');
$paymentMethod = strtolower(trim((string)($_POST['payment_method'] ?? 'qris')));
if (!in_array($paymentMethod, ['qris', 'wallet'], true)) {
    header('Location: ' . $back . '&err=' . urlencode('Metode pembayaran tidak dikenali.'));
    exit;
}
if (!$orderCsrfOk || !ark_checkout_token_valid($checkoutToken)) {
    header('Location: ' . $back . '&err=' . urlencode('Sesi checkout tidak valid. Muat ulang halaman lalu coba lagi.'));
    exit;
}

$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();
$actorResellerId = $is_reseller ? (int)($reseller['id'] ?? 0) : 0;
if ($paymentMethod === 'wallet' && (!$is_reseller || !$reseller || !ark_order_wallet_ready($conn))) {
    header('Location: ' . $back . '&err=' . urlencode('Saldo Deposit belum tersedia untuk checkout ini.'));
    exit;
}
$existingOrder = ark_order_find_by_token($conn, $checkoutToken);
if ($existingOrder) {
    if (!ark_order_token_owned($existingOrder, $actorResellerId)) {
        header('Location: ' . $back . '&err=' . urlencode('Sesi checkout tidak valid. Muat ulang halaman lalu coba lagi.'));
        exit;
    }
    header('Location: pay.php?trx=' . urlencode((string)$existingOrder['trx_local']));
    exit;
}

$product = arb_sosmed_pick($productId);
if (!$product) {
    header('Location: sosmed.php?err=' . urlencode('Layanan tidak tersedia lagi. Muat ulang halaman.'));
    exit;
}

if ($wa === '') {
    header('Location: ' . $back . '&err=' . urlencode('Nomor WhatsApp wajib diisi dengan benar, contoh 81234567890.'));
    exit;
}

if (mb_strlen($target) < 3 || mb_strlen($target) > 900) {
    header('Location: ' . $back . '&err=' . urlencode('Target wajib diisi minimal 3 karakter.'));
    exit;
}

// Layanan followers, likes, views, dan sejenisnya meminta username tanpa @.
// Tanda @ di awal cukup sering ikut tertempel, jadi dilepas di sini.
$kind = arb_sosmed_target_kind((string)$product['name']);
$isProfile = $kind === 'username';
if ($isProfile) {
    $parts = preg_split('/[\r\n]+/', $target) ?: [$target];
    $parts = array_map(static function ($line) {
        $line = trim($line);
        if ($line !== '' && $line[0] === '@') $line = ltrim($line, '@');
        return $line;
    }, $parts);
    $target = implode("\n", $parts);
}

$min = max(1, (int)($product['min_qty'] ?? 1));
$max = arb_sosmed_max($product['max_qty'] ?? 0);
if ($qty < $min) {
    header('Location: ' . $back . '&target=' . urlencode($target) . '&err=' . urlencode('Jumlah minimal ' . $min . ' unit.'));
    exit;
}
if ($max > 0 && $qty > $max) {
    header('Location: ' . $back . '&target=' . urlencode($target) . '&err=' . urlencode('Jumlah maksimal ' . $max . ' unit.'));
    exit;
}
$isCommentSvc = $kind === 'comments';
if ($isCommentSvc) {
    $lines = array_values(array_filter(array_map('trim', explode("\n", $comments)), static fn ($l) => $l !== ''));
    if (empty($lines)) {
        header('Location: ' . $back . '&err=' . urlencode('Komentar wajib diisi untuk layanan ini.'));
        exit;
    }
    if (count($lines) > 100) $lines = array_slice($lines, 0, 100);
    $comments = implode("\n", $lines);
}
if (mb_strlen($target) > 220 && $isProfile) {
    header('Location: ' . $back . '&target=' . urlencode($target) . '&err=' . urlencode('Satu layanan hanya menerima satu username.'));
    exit;
}

$web_name = ark_setting('web_name', 'ArkPrem');

$per1000 = $is_reseller ? (float)$product['price_reseller'] : (float)$product['price_buyer'];
if ($per1000 <= 0) $per1000 = (float)$product['price_buyer'];
$price = (int)ceil($per1000 * $qty / 1000);
if ($price < 1) {
    header('Location: ' . $back . '&err=' . urlencode('Harga layanan belum diatur admin.'));
    exit;
}

$productName = mb_substr($product['name'] . ' · ' . $qty . ' unit', 0, 190);
$meta = json_encode(['service' => (int)$product['ext_id']]);

// Pembayaran Saldo Deposit: harga reseller terbaru dari DB, tanpa biaya QRIS.
if ($paymentMethod === 'wallet') {
    $walletAmount = (int)$price;
    if ($walletAmount <= 0) {
        header('Location: ' . $back . '&err=' . urlencode('Harga layanan belum diatur admin.'));
        exit;
    }
    $walletTrx = 'SMD-W' . strtoupper(substr(hash('sha256', $checkoutToken), 0, 12));
    $walletResult = ark_order_wallet_checkout($conn, [
        'trx_local' => $walletTrx,
        'product_name' => $productName,
        'qty' => $qty,
        'target_wa' => $wa,
        'reseller_id' => $actorResellerId,
        'arb_source' => 'sosmed',
        'arb_ext_id' => (string)$product['ext_id'],
        'arb_variant' => (string)$meta,
        'arb_target' => $target,
        'arb_note' => $isCommentSvc && $comments !== '' ? $comments : null,
    ], $checkoutToken);
    if (empty($walletResult['ok'])) {
        if (!empty($walletResult['no_order'])) {
            header('Location: ' . $back . '&target=' . urlencode($target) . '&err=' . urlencode((string)($walletResult['error'] ?? 'Saldo Deposit belum dapat digunakan.')));
        } else {
            header('Location: ' . (string)($walletResult['redirect'] ?? ('pay.php?trx=' . urlencode($walletTrx))));
        }
        exit;
    }
    header('Location: ' . (string)($walletResult['redirect'] ?? ('pay.php?trx=' . urlencode($walletTrx))));
    exit;
}

// Biaya layanan QRIS 1.5% + Rp 100 ditanggung pembeli
$basePrice = $price;
$totalPayment = (int)ceil(($basePrice + 100) / 0.985);
$serviceFee = $totalPayment - $basePrice;

$trx = 'SMD-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

$cols = ['trx_local', 'service_id', 'qty', 'target_wa', 'amount_pay', 'status', 'product_name', 'role_type', 'order_kind', 'reseller_id', 'arb_source', 'arb_ext_id', 'arb_variant', 'arb_target', 'arb_note'];
$vals = [
    $trx,
    '0',
    (string)$qty,
    mysqli_real_escape_string($conn, $wa),
    (string)$totalPayment,
    'WAITING',
    mysqli_real_escape_string($conn, $productName),
    $is_reseller ? 'reseller' : 'buyer',
    'automatic',
    $is_reseller ? (string)(int)$reseller['id'] : 'NULL',
    'sosmed',
    mysqli_real_escape_string($conn, (string)$product['ext_id']),
    mysqli_real_escape_string($conn, $meta),
    mysqli_real_escape_string($conn, $target),
    $isCommentSvc && $comments !== '' ? mysqli_real_escape_string($conn, $comments) : 'NULL',
];
ark_order_append_meta_columns($conn, $cols, $vals, 'qris', $checkoutToken);
$escaped = [];
foreach ($vals as $v) {
    $escaped[] = $v === 'NULL' ? 'NULL' : "'" . $v . "'";
}
$inserted = false;
$insertErr = '';
try {
    $inserted = (bool)mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $escaped) . ")");
} catch (Throwable $e) {
    $insertErr = $e->getMessage();
}
if (!$inserted) {
    $dupe = ark_order_find_by_token($conn, $checkoutToken);
    if ($dupe && ark_order_token_owned($dupe, $actorResellerId)) {
        header('Location: pay.php?trx=' . urlencode((string)$dupe['trx_local']));
        exit;
    }
    if (function_exists('ark_log_system')) {
        ark_log_system('Checkout - database', $insertErr !== '' ? $insertErr : 'Insert transaksi gagal.', [
            'provider' => 'Lokal', 'event' => 'db.insert', 'product' => $productName, 'wa' => $wa,
            'extra' => ['trx' => $trx],
        ]);
    }
    header('Location: ' . $back . '&err=' . urlencode('Pesanan gagal dibuat. Coba lagi.'));
    exit;
}

$bill = shopee_create_invoice($trx, $totalPayment, $productName);

if (empty($bill['ok'])) {
    $msg = (string)($bill['error'] ?? 'Tagihan gagal dibuat.');
    if (function_exists('ark_log_system')) {
        ark_log_system('Sosmed Booster - QRIS', $msg, [
            'provider' => 'Arbakti', 'event' => 'invoice.create', 'product' => $productName, 'wa' => $wa,
            'extra' => ['trx' => $trx, 'amount' => $price, 'qty' => $qty],
        ]);
    }
    $public = function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal dibuat karena kendala sistem sementara. Silakan coba beberapa saat lagi atau segera hubungi admin.';
    $safe = mysqli_real_escape_string($conn, $public);
    mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$safe', supplier_status='BILL_FAILED' WHERE trx_local='$trx' LIMIT 1");
    header('Location: ' . $back . '&err=' . urlencode($public));
    exit;
}

header('Location: pay.php?trx=' . urlencode($trx));
exit;
