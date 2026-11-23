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

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Fallback jika config.php di server belum terupdate fungsi check_reseller_auth
if (!function_exists('check_reseller_auth')) {
    function check_reseller_auth($is_ajax = false) {
        global $conn;
        
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (!isset($_SESSION['reseller_id'])) {
            if ($is_ajax) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Sesi berakhir atau Anda belum login. Silakan login kembali.', 'status' => 'UNAUTHORIZED']);
                exit;
            } else {
                header("Location: login.php");
                exit;
            }
        }

        $reseller_id = (int)$_SESSION['reseller_id'];
        $reseller = null;
        try {
            $q_reseller = mysqli_query($conn, "SELECT id, name, username, whatsapp, status FROM resellers WHERE id='$reseller_id' LIMIT 1");
            if ($q_reseller) {
                $reseller = mysqli_fetch_assoc($q_reseller);
            }
        } catch (Throwable $e) {
            error_log("Reseller auth query error: " . $e->getMessage());
        }

        if (!$reseller || $reseller['status'] !== 'active') {
            unset($_SESSION['reseller_id'], $_SESSION['reseller_username'], $_SESSION['reseller_name']);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }

            if ($is_ajax) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Akun reseller Anda dinonaktifkan atau tidak ditemukan.', 'status' => 'UNAUTHORIZED']);
                exit;
            } else {
                header("Location: login.php?error=inactive");
                exit;
            }
        }

        return $reseller;
    }
}

// ============================================================
// STRICT RESELLER AUTHENTICATION CHECK
// ============================================================
$is_ajax = ($_SERVER['REQUEST_METHOD'] === 'POST');
$current_reseller = check_reseller_auth($is_ajax);
$reseller_id = (int)$current_reseller['id'];

// ==============================================
// 0. HANDLE NON-POST REQUEST (BROWSER VIEW)
// ==============================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Method not allowed!']);
        exit;
    }

    $res_settings = mysqli_query($conn, "SELECT * FROM settings WHERE setting_key IN ('web_name', 'nomor_admin')");
    $settings = [];
    while($s = mysqli_fetch_assoc($res_settings)) { $settings[$s['setting_key']] = $s['setting_value']; }
    $web_name = $settings['web_name'] ?? 'ArkPrem';
    $nomor_admin = $settings['nomor_admin'] ?? '';
    $admin_wa_link = preg_replace('/\D+/', '', (string)$nomor_admin);
    if(substr($admin_wa_link, 0, 1) === '0') $admin_wa_link = '62' . substr($admin_wa_link, 1);
    elseif(substr($admin_wa_link, 0, 2) !== '62' && $admin_wa_link !== '') $admin_wa_link = '62' . $admin_wa_link;

    $admin_wa_formatted = '';
    if($admin_wa_link !== '') {
        $clean_digits = $admin_wa_link;
        if(substr($clean_digits, 0, 2) === '62') {
            $rest = substr($clean_digits, 2);
            if(strlen($rest) >= 9) {
                $p1 = substr($rest, 0, 3);
                $p2 = substr($rest, 3, 4);
                $p3 = substr($rest, 7);
                $admin_wa_formatted = '+62 ' . $p1 . '-' . $p2 . ($p3 ? '-' . $p3 : '');
            } else {
                $admin_wa_formatted = '+62 ' . $rest;
            }
        } else {
            $admin_wa_formatted = '+' . $clean_digits;
        }
    }
?>
<!DOCTYPE html>
<html lang="id" class="dark">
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
        if (localStorage.theme === 'light') {
            document.documentElement.classList.remove('dark');
        } else {
            document.documentElement.classList.add('dark');
        }
    </script>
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
                        darkSlate: { canvas: '#121212', card: '#1E1E20', cardHover: '#27272A', border: '#323236' },
                        charcoal: '#161616',
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-butter dark:bg-darkSlate-canvas text-charcoal dark:text-white font-sans min-h-screen flex flex-col transition-colors">
    <div class="flex-1 flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl p-8 text-center shadow-lg my-12">
            <div class="flex justify-center mb-6">
                <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-8 object-contain dark:hidden">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 object-contain hidden dark:block">
            </div>
            <h1 class="text-xl font-bold mb-2 text-charcoal dark:text-white">Alur Pembelian Langsung</h1>
            <p class="text-xs text-gray-500 dark:text-[#A1A1AA] mb-6 leading-relaxed">
                Silakan pilih paket langganan dari katalog utama untuk memulai proses transaksi instan otomatis.
            </p>
            <a href="index.php" class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-deepTeal hover:bg-deepTeal-hover dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] text-xs font-bold transition-all shadow-sm">
                <i class="fa-solid fa-arrow-left"></i> Kembali ke Beranda
            </a>
        </div>
    </div>

    <!-- Footer -->
    <footer class="bg-white dark:bg-darkSlate-card border-t border-deepTeal/15 dark:border-darkSlate-border mt-auto transition-colors">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12 md:py-16">
            <div class="grid grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 lg:gap-12 items-start text-left">
                
                <!-- Kolom 1 Kiri: Logo, Deskripsi Singkat, & Tombol WA -->
                <div class="col-span-2 md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain dark:hidden">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain hidden dark:block">
                    </div>
                    <p class="text-xs sm:text-[13px] text-gray-500 dark:text-[#A1A1AA] max-w-md leading-relaxed mb-4">
                        ArkPrem adalah platform penyedia layanan digital dan akun premium terpercaya dengan sistem transaksi otomatis 24 jam yang cepat, aman, dan hemat.
                    </p>
                    <?php if($admin_wa_link): ?>
                    <div>
                        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                           class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border border-deepTeal/30 dark:border-white/20 text-deepTeal hover:text-white dark:text-gray-300 dark:hover:text-white hover:bg-deepTeal dark:hover:bg-white dark:hover:text-darkSlate-canvas hover:border-deepTeal dark:hover:border-white flex items-center justify-center transition-all shadow-sm focus:outline-none"
                           title="Hubungi WhatsApp Admin">
                            <i class="fa-brands fa-whatsapp text-base sm:text-lg"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Kolom 2 Tengah: LAYANAN -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3 sm:mb-4">
                        LAYANAN
                    </h4>
                    <ul class="space-y-2.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                        <li>
                            <a href="pricelist.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Pricelist Real-Time</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Klaim Garansi</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Syarat & Ketentuan</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-deepTeal dark:hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Cara Order</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Kolom 3 Kanan: HUBUNGI KAMI -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3 sm:mb-4">
                        HUBUNGI KAMI
                    </h4>
                    <div class="space-y-2.5 text-xs text-gray-600 dark:text-gray-300">
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-location-dot text-[#0E9594] dark:text-white text-sm shrink-0 mt-0.5"></i>
                            <span class="font-medium leading-tight">Jawa Barat, Indonesia</span>
                        </div>
                        <?php if($admin_wa_link): ?>
                        <div class="flex items-start gap-2">
                            <i class="fa-brands fa-whatsapp text-[#0E9594] dark:text-white text-sm shrink-0 mt-0.5"></i>
                            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                               class="font-medium hover:text-deepTeal dark:hover:text-white transition-colors break-all leading-tight">
                                <?= htmlspecialchars($admin_wa_formatted ?: ('+' . $admin_wa_link)) ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- Copyright & Mandatory Original Author Attribution -->
        <div class="border-t border-gray-100 dark:border-darkSlate-border py-4 text-[11px] text-gray-500 dark:text-[#A1A1AA] font-medium">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1.5 sm:gap-2 text-left sm:text-center">
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
                <span>Original Script Engine by <strong class="text-charcoal dark:text-white">MARSHEP OLLO</strong> &copy; 2026</span>
            </div>
        </div>
    </footer>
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

$sql = "INSERT INTO transactions (trx_local, inv_deposit, service_id, qty, target_wa, amount_pay, coupon_used, reseller_id, status)
        VALUES ('$trx_local', '$inv_depo', '$sid', '$qty', '$wa_esc', '$total_final', $coupon_esc, '$reseller_id', 'WAITING')";

if (mysqli_query($conn, $sql)) {
    if ($final_coupon) mysqli_query($conn, "UPDATE coupons SET quota = quota - 1 WHERE code='$final_coupon'");
    echo json_encode(['success' => true, 'trx' => $trx_local]);
} else {
    echo json_encode(['success' => false, 'message' => 'Database error pada pembuatan transaksi!']);
}
