<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 */
require 'config.php';

// ==============================================
// 0. HANDLE NON-POST REQUEST (BROWSER VIEW)
// ==============================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Method not allowed!']);
        exit;
    }
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembelian - ArkPrem</title>
    
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#FFF4E0">

    <!-- Fonts & Tailwind -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['"Plus Jakarta Sans"', 'sans-serif'] },
                    colors: {
                        butter: '#FFF4E0',
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: { canvas: '#0B1919', card: '#112525', border: '#1A3636' },
                        charcoal: '#161616',
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-butter dark:bg-darkSlate-canvas text-charcoal dark:text-white font-sans min-h-screen flex flex-col items-center justify-center p-4">
    <div class="max-w-md w-full bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl p-8 text-center shadow-lg">
        <div class="flex justify-center mb-6">
            <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-8 object-contain dark:hidden">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 object-contain hidden dark:block">
        </div>
        <h1 class="text-xl font-bold mb-2 text-charcoal dark:text-white">Alur Pembelian Langsung</h1>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-6 leading-relaxed">
            Silakan pilih paket langganan dari katalog utama untuk memulai proses transaksi instan otomatis.
        </p>
        <a href="index.php" class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-all shadow-sm">
            <i class="fa-solid fa-arrow-left"></i> Kembali ke Beranda
        </a>
        <div class="mt-8 pt-4 border-t border-gray-100 dark:border-darkSlate-border text-[11px] text-gray-400">
            Original Script by MARSHEP OLLO &copy; 2026
        </div>
    </div>
</body>
</html>
<?php
    exit;
}

header('Content-Type: application/json');
error_reporting(0);

// ==============================================
// 1. AMBIL SETTING DARI DATABASE
// ==============================================
$q_set = mysqli_query($conn, "SELECT setting_key, setting_value FROM settings");
$settings = [];
while($s = mysqli_fetch_assoc($q_set)) { $settings[$s['setting_key']] = $s['setting_value']; }

$web_name    = $settings['web_name'] ?? 'ArkPrem';
$markup_val  = (float)($settings['profit_markup'] ?? 10);
$markup_type = $settings['markup_type'] ?? 'percent';

// ==============================================
// 2. HELPERS
// ==============================================
function normalizeWa($no) {
    $no = preg_replace('/\D+/', '', (string)$no);
    if ($no === '') return '';
    if (substr($no, 0, 1) === '0') $no = '62' . substr($no, 1);
    elseif (substr($no, 0, 1) === '8') $no = '62' . $no;
    return $no;
}

function isValidWa($no) {
    if ($no === '') return false;
    if (!preg_match('/^62\d+$/', $no)) return false;
    return (strlen($no) >= 10 && strlen($no) <= 16);
}

function rupiah($n) { return number_format((int)$n, 0, ',', '.'); }

// ==============================================
// 3. MAIN LOGIC
// ==============================================
$sid = isset($_POST['sid']) ? (int)$_POST['sid'] : 0;
$wa  = isset($_POST['wa'])  ? (string)$_POST['wa'] : '';
$qty = isset($_POST['qty']) ? (int)$_POST['qty'] : 1;
$coupon_code = isset($_POST['coupon_code']) ? strtoupper(mysqli_real_escape_string($conn, trim($_POST['coupon_code']))) : '';

if ($qty < 1) $qty = 1;
$wa = normalizeWa($wa);
if (!isValidWa($wa)) { echo json_encode(['success' => false, 'message' => 'Nomor WhatsApp tidak valid. Gunakan format yang benar!']); exit; }

$q_prod = mysqli_query($conn, "SELECT * FROM services WHERE id='$sid'");
$prod = mysqli_fetch_assoc($q_prod);

$res_api = requestAPI('products', []);
$api_price = 0; 
$prod_name = "Produk #".$sid; 
$stok_pusat = 0;

if (isset($res_api['success']) && $res_api['success']) {
    foreach ($res_api['products'] as $p) {
        if ($p['id'] == $sid) {
            $api_price = (double)$p['price']; 
            $prod_name = $p['name']; 
            $stok_pusat = (int)$p['stock']; 
            break;
        }
    }
}

if ($api_price == 0) { echo json_encode(['success' => false, 'message' => 'Produk tidak ditemukan!']); exit; }
if ($stok_pusat < $qty) { echo json_encode(['success' => false, 'message' => 'Mohon maaf, stok tersisa '.$stok_pusat.' akun!']); exit; }

$price_jual = isset($prod['price_jual']) && $prod['price_jual'] > 0 ? (double)$prod['price_jual'] : (($markup_type == 'nominal') ? ($api_price + $markup_val) : ($api_price + ($api_price * ($markup_val / 100))));
$subtotal = $price_jual * $qty;
$discount = 0; 
$final_coupon = null;

if (!empty($coupon_code)) {
    $q_coupon = mysqli_query($conn, "SELECT * FROM coupons WHERE code='$coupon_code' AND status='active' AND expired_at >= CURDATE() AND quota > 0");
    $coupon = mysqli_fetch_assoc($q_coupon);
    if ($coupon && $subtotal >= $coupon['min_order']) {
        $discount = $subtotal * ((float)$coupon['discount_percent'] / 100);
        if ($discount > (float)$coupon['max_discount']) $discount = (float)$coupon['max_discount'];
        $final_coupon = $coupon_code;
    }
}

$total_pay = $subtotal - $discount;
$res_pay = requestAPI('pay', ['amount' => $total_pay]);

if (!isset($res_pay['success']) || $res_pay['success'] != true) {
    echo json_encode(['success' => false, 'message' => 'Gagal menghubungkan ke gateway pembayaran pusat!']); exit;
}

$inv_depo = $res_pay['data']['invoice'] ?? '';
$total_final = (int)($res_pay['data']['total_bayar'] ?? $total_pay);

$trx_local = "TRX-" . time() . rand(100,999);
$wa_esc = mysqli_real_escape_string($conn, $wa);
$coupon_esc = $final_coupon ? "'$final_coupon'" : "NULL";

$sql = "INSERT INTO transactions (trx_local, inv_deposit, service_id, qty, target_wa, amount_pay, coupon_used, status)
        VALUES ('$trx_local', '$inv_depo', '$sid', '$qty', '$wa_esc', '$total_final', $coupon_esc, 'WAITING')";

if (mysqli_query($conn, $sql)) {
    if ($final_coupon) mysqli_query($conn, "UPDATE coupons SET quota = quota - 1 WHERE code='$final_coupon'");
    echo json_encode(['success' => true, 'trx' => $trx_local]);
} else {
    echo json_encode(['success' => false, 'message' => 'Database error pada pembuatan transaksi!']);
}
