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
require 'core.php';
require 'ratelimit.php';
require 'includes/ui_helpers.php';
require __DIR__ . '/includes/shopee.php';

// ============================================================
// DUAL MODE: BUYER (tanpa login) / RESELLER (login)
// ============================================================
$is_admin = !empty($_SESSION['admin_logged']);
$current_reseller = $is_admin ? null : ark_reseller();
$role = $current_reseller ? 'reseller' : 'buyer';
$reseller_id = $current_reseller ? (int)$current_reseller['id'] : 0;
$is_ajax = isset($_POST['action']);

// Scope query invoice: reseller hanya boleh melihat order miliknya,
// buyer hanya order yang dibuat tanpa akun reseller.
$scope_sql = $current_reseller
    ? "reseller_id='$reseller_id'"
    : "(reseller_id IS NULL OR role_type='buyer')";

// endpoint ini nyari transaksi dari ID yang bisa ditebak, jadi dibatasi per IP
$rl_budget = isset($_POST['action']) ? ['pay-ajax', 60] : ['pay-page', 120];
if (!ark_rl_hit($rl_budget[0], $rl_budget[1], 60)) {
    http_response_code(429);
    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'status' => 'ERROR', 'msg' => 'Terlalu banyak permintaan. Coba lagi sebentar lagi.']);
        exit;
    }
    exit('Terlalu banyak permintaan. Coba lagi sebentar lagi.');
}

if (!function_exists('ark_find_trx')) {
    function ark_find_trx($trx) {
        global $conn, $scope_sql, $is_admin;
        $trx_esc = mysqli_real_escape_string($conn, $trx);
        $scope = $is_admin ? '1=1' : $scope_sql;
        $q = mysqli_query($conn, "SELECT t.*, s.name AS service_name FROM transactions t LEFT JOIN services s ON t.service_id = s.id WHERE t.trx_local='$trx_esc' AND $scope LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('ark_trx_product_name')) {
    function ark_trx_product_name(array $row) {
        return ark_resolve_product_name(
            (int)($row['service_id'] ?? 0),
            (string)($row['product_name'] ?? ''),
            (string)($row['package_name'] ?? '')
        );
    }
}

// ============================================================
// Status QRIS ShopeePay untuk transaksi Arbakti (Top Up & Sosmed)
// ============================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'shopee_status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $trxAjax = (string)($_GET['trx'] ?? '');
    $dAjax = ark_find_trx($trxAjax);
    if (!$dAjax) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'not_found']);
        exit;
    }
    if (empty($dAjax['arb_source'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Metode pembayaran tidak sesuai.']);
        exit;
    }
    if ((string)($dAjax['payment_method'] ?? '') === 'wallet') {
        echo json_encode([
            'ok' => true,
            'status' => ((string)($dAjax['status'] ?? '') === 'WAITING') ? 'pending' : 'paid',
            'trx_status' => (string)($dAjax['status'] ?? ''),
            'account_data' => (string)($dAjax['account_data'] ?? ''),
            'amount' => (int)($dAjax['amount_pay'] ?? 0),
            'paid_now' => false,
            'error' => '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $sync = shopee_sync_status($trxAjax);
    $paidNow = false;
    if ($sync['ok'] && $sync['status'] === 'paid') {
        $fulfil = shopee_pay_invoice($trxAjax);
        $paidNow = !empty($fulfil['ok']);
        $dAjax = ark_find_trx($trxAjax) ?: $dAjax;
    } elseif ($sync['ok'] && in_array($sync['status'], ['expired', 'cancelled'], true) && ($dAjax['status'] ?? '') === 'WAITING') {
        shopee_set_trx_status($trxAjax, 'FAILED', 'Tagihan QRIS ' . ($sync['status'] === 'expired' ? 'kedaluwarsa.' : 'dibatalkan.'), strtoupper($sync['status']));
        $dAjax = ark_find_trx($trxAjax) ?: $dAjax;
    }

    $inv = shopee_invoice_find($trxAjax);
    echo json_encode([
        'ok' => true,
        'status' => (string)($inv['status'] ?? ''),
        'trx_status' => (string)($dAjax['status'] ?? ''),
        'account_data' => (string)($dAjax['account_data'] ?? ''),
        'amount' => (int)($inv['amount'] ?? ($dAjax['amount_pay'] ?? 0)),
        'paid_now' => $paidNow,
        'error' => 'Pemeriksaan status sedang tidak tersedia. Coba lagi beberapa saat lagi.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Batalkan QRIS Arbakti selama status masih pending
if (isset($_POST['action']) && $_POST['action'] === 'shopee_cancel') {
    header('Content-Type: application/json; charset=utf-8');
    $trxCancel = (string)($_POST['trx'] ?? '');
    $dCancel = ark_find_trx($trxCancel);
    if (!$dCancel || empty($dCancel['arb_source'])) {
        echo json_encode(['ok' => false, 'error' => 'Transaksi tidak ditemukan.']);
        exit;
    }
    if ((string)($dCancel['payment_method'] ?? '') === 'wallet') {
        echo json_encode(['ok' => false, 'error' => 'Pesanan dengan Saldo Deposit tidak dapat dibatalkan dari halaman ini.']);
        exit;
    }
    $resCancel = shopee_cancel($trxCancel);
    if (!empty($resCancel['ok'])) {
        shopee_set_trx_status($trxCancel, 'FAILED', 'Dibatalkan oleh pembeli.', 'CANCELLED');
        echo json_encode(['ok' => true]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Pembatalan gagal diproses. Coba lagi beberapa saat lagi.']);
    }
    exit;
}

// ============================================================
// Handler AJAX Cek Manual (Taruh Paling Atas Biar Mulus)
// ============================================================
if(isset($_POST['action']) && $_POST['action'] == 'manual_check') {
    error_reporting(0);
    ob_start();
    
    $trx_ajax = mysqli_real_escape_string($conn, $_GET['trx'] ?? '');
    $d_now = ark_find_trx($trx_ajax);
    
    if(!$d_now) {
        ob_end_clean();
        echo json_encode(['success' => false, 'msg' => 'Transaksi tidak ditemukan atau bukan milik akun Anda!']);
        exit;
    }
    
    if($d_now['status'] !== 'WAITING') {
        ob_end_clean();
        echo json_encode(['success' => true, 'status' => $d_now['status']]);
        exit;
    }

    // Tanya Pusat
    $res_api = requestAPI('pay_status', ['invoice' => $d_now['inv_deposit']]);
    $new_api_stat = $res_api['data']['status'] ?? 'waiting';

    ob_end_clean();
    
    if($new_api_stat == 'success' || $new_api_stat == 'PAID') {
        mysqli_query($conn, "UPDATE transactions SET status='PAID' WHERE trx_local='$trx_ajax'");
        echo json_encode(['success' => true, 'status' => 'PAID', 'msg' => 'Pembayaran terdeteksi!']);
    } else {
        echo json_encode(['success' => false, 'msg' => 'Pembayaran belum terdeteksi. Silakan tunggu beberapa saat atau pastikan nominal transfer tepat.']);
    }
    exit;
}

// ============================================================
// Handler AJAX Proses Order (pengganti worker.php, aman untuk buyer)
// ============================================================
if(isset($_POST['action']) && $_POST['action'] == 'order_check') {
    header('Content-Type: application/json');
    error_reporting(0);

    $trx_ajax = mysqli_real_escape_string($conn, $_POST['trx'] ?? ($_GET['trx'] ?? ''));
    $d = ark_find_trx($trx_ajax);
    if(!$d) { echo json_encode(['status' => 'ERROR', 'msg' => 'ID tidak ditemukan atau bukan milik akun Anda']); exit; }

    if($d['status'] == 'COMPLETED') { echo json_encode(['status' => 'COMPLETED', 'akun' => $d['account_data']]); exit; }
    if($d['status'] == 'FAILED') {
        echo json_encode(['status' => 'FAILED', 'msg' => function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal diproses. Silakan hubungi admin.']);
        exit;
    }

    $qty = max(1, (int)($d['qty'] ?? 1));

    if($d['status'] == 'WAITING') {
        $res = requestAPI('pay_status', ['invoice' => $d['inv_deposit']]);
        if(isset($res['data']['status']) && $res['data']['status'] == 'success') {
            mysqli_query($conn, "UPDATE transactions SET status='PAID' WHERE id='{$d['id']}'");
            $d['status'] = 'PAID';
        }
    }

    if($d['status'] == 'PAID') {
        mysqli_query($conn, "UPDATE transactions SET status='PROCESSING' WHERE id='{$d['id']}' AND status='PAID' AND (inv_order IS NULL OR inv_order='')");
        if (mysqli_affected_rows($conn) === 1) {
            $res_ord = requestAPI('order', [
                'product_id' => (int)$d['service_id'],
                'qty'        => $qty,
                'ref_id'     => $trx_ajax
            ]);

            if(isset($res_ord['success']) && $res_ord['success'] == true) {
                $inv_ord = mysqli_real_escape_string($conn, (string)($res_ord['invoice'] ?? ''));
                mysqli_query($conn, "UPDATE transactions SET inv_order='$inv_ord' WHERE id='{$d['id']}' AND (inv_order IS NULL OR inv_order='')");
                $d['inv_order'] = $inv_ord;
                $d['status'] = 'PROCESSING';
            } else {
                $error_msg = (string)($res_ord['message'] ?? 'Balasan Premku tidak valid.');
                if (function_exists('ark_log_system')) {
                    ark_log_system('Akun Premium - Premku', $error_msg, [
                        'provider' => 'Premku', 'event' => 'order.create', 'product' => (string)($d['product_name'] ?? ''),
                        'wa' => (string)($d['target_wa'] ?? ''), 'extra' => ['trx' => $trx_ajax, 'service' => (int)$d['service_id']],
                    ]);
                }
                $public_msg = function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal diproses. Silakan hubungi admin.';
                $clean_err = mysqli_real_escape_string($conn, 'GAGAL: ' . $public_msg);
                mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$clean_err', supplier_status='FAILED' WHERE id='{$d['id']}'");
                echo json_encode(['status' => 'FAILED', 'msg' => $public_msg]);
                exit;
            }
        } else {
            $fresh = ark_find_trx($trx_ajax);
            if ($fresh) {
                $d = $fresh;
                if ($d['status'] == 'COMPLETED') {
                    echo json_encode(['status' => 'COMPLETED', 'akun' => $d['account_data']]);
                    exit;
                }
                if ($d['status'] == 'FAILED') {
                    echo json_encode(['status' => 'FAILED', 'msg' => function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal diproses. Silakan hubungi admin.']);
                    exit;
                }
            }
        }
    }

    if($d['status'] == 'PROCESSING' && !empty($d['inv_order'])) {
        $res_stat = requestAPI('status', ['invoice' => $d['inv_order']]);

        if(isset($res_stat['success']) && $res_stat['success'] == true) {
            $pusat = strtolower((string)($res_stat['status'] ?? ''));

            if($pusat == 'success') {
                $akun_txt = '';
                if (!empty($res_stat['accounts']) && is_array($res_stat['accounts'])) {
                    foreach($res_stat['accounts'] as $index => $acc) {
                        $akun_txt .= "Data Akun " . ($index + 1) . "\n";
                        $akun_txt .= "User : " . ($acc['username'] ?? '-') . "\n";
                        $akun_txt .= "Pass : " . ($acc['password'] ?? '-') . "\n\n";
                    }
                } else {
                    $akun_txt = (string)($d['account_data'] ?? 'Akun telah siap. Silakan cek invoice ini kembali.');
                }

                $akun_clean = mysqli_real_escape_string($conn, $akun_txt);
                mysqli_query($conn, "UPDATE transactions SET status='COMPLETED', account_data='$akun_clean' WHERE id='{$d['id']}'");
                echo json_encode(['status' => 'COMPLETED', 'akun' => $akun_txt]);
                exit;
            }

            if(in_array($pusat, ['failed', 'canceled', 'error'], true)) {
                $error_msg = (string)($res_stat['message'] ?? 'Status Premku tidak valid.');
                if (function_exists('ark_log_system')) {
                    ark_log_system('Akun Premium - Premku', $error_msg, [
                        'provider' => 'Premku', 'event' => 'order.status', 'product' => (string)($d['product_name'] ?? ''),
                        'wa' => (string)($d['target_wa'] ?? ''), 'extra' => ['trx' => $trx_ajax, 'invoice' => (string)($d['inv_order'] ?? '')],
                    ]);
                }
                $public_msg = function_exists('ark_user_error_message') ? ark_user_error_message() : 'Pesanan gagal diproses. Silakan hubungi admin.';
                $clean_err = mysqli_real_escape_string($conn, 'GAGAL: ' . $public_msg);
                mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='$clean_err', supplier_status='FAILED' WHERE id='{$d['id']}'");
                echo json_encode(['status' => 'FAILED', 'msg' => $public_msg]);
                exit;
            }
        }
    }

    echo json_encode(['status' => $d['status']]);
    exit;
}

// ============================================================
// Handler AJAX Polling Status (pengganti check_trx.php)
// ============================================================
if(isset($_GET['action']) && $_GET['action'] == 'status_check') {
    header('Content-Type: application/json');
    error_reporting(0);
    $trx_ajax = mysqli_real_escape_string($conn, $_GET['trx'] ?? '');
    $d = ark_find_trx($trx_ajax);
    if(!$d) { echo json_encode(['status' => 'NOT_FOUND']); exit; }
    echo json_encode(['status' => $d['status']]);
    exit;
}

// ============================================================
// 1. AMBIL SETTING & DATA TRANSAKSI
// ============================================================
$res_settings = mysqli_query($conn, "SELECT * FROM settings WHERE setting_key IN ('web_name', 'web_logo', 'nomor_admin')");
$settings = [];
while($s = mysqli_fetch_assoc($res_settings)) { $settings[$s['setting_key']] = $s['setting_value']; }

$web_name = $settings['web_name'] ?? 'ArkPrem';
$nomor_admin = $settings['nomor_admin'] ?? '';
$admin_wa_link = preg_replace('/\D+/', '', (string)$nomor_admin);
if(substr($admin_wa_link, 0, 1) === '0') $admin_wa_link = '62' . substr($admin_wa_link, 1);
elseif(substr($admin_wa_link, 0, 2) !== '62' && $admin_wa_link !== '') $admin_wa_link = '62' . $admin_wa_link;

// Format nomor admin yang rapi (cth: +62 852-6790-0655)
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

$trx = mysqli_real_escape_string($conn, $_GET['trx'] ?? '');
if ($trx === '') {
    header('Location: index.php');
    exit;
}

$d = ark_find_trx($trx);

if(!$d) {
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Invoice tidak ditemukan</title></head>'
       . '<body style="background:#121212;color:#F4F4F0;font-family:system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;text-align:center">'
       . '<div><h1 style="font-size:20px;margin:0 0 8px">Invoice tidak ditemukan</h1>'
       . '<p style="font-size:13px;color:#A1A1AA;margin:0 0 16px">Link invoice tidak valid untuk sesi ini. Jika kamu reseller, login dulu lalu buka link dari riwayat order.</p>'
       . '<a href="appspremium.php" style="color:#0E9594;font-weight:700;text-decoration:none">Kembali ke katalog</a></div></body></html>';
    exit;
}

$d['prod_name'] = ark_trx_product_name($d);
$status = $d['status'];
$is_buyer_order = ($d['role_type'] ?? 'reseller') === 'buyer' || empty($d['reseller_id']);

// Pisahkan jalur pembayaran: Arbakti memakai QRIS ShopeePay, premium tetap QR Premku.
if (!empty($d['arb_source'])) {
    $arbaktiPayFile = __DIR__ . '/pay-arbakti.php';
    if (is_file($arbaktiPayFile)) {
        try {
            require $arbaktiPayFile;
            exit;
        } catch (Throwable $e) {
            error_log("pay-arbakti.php error: " . $e->getMessage());
        }
    }
    // Fallback ke invoice lama jika file hilang atau error
}

// --- LOGIC AUTO CANCEL JIKA EXPIRED & AMBIL QR SEKALI ---
$qr_image = '';
if($status == 'WAITING') {
    $res_cek = requestAPI('pay_status', ['invoice' => $d['inv_deposit']]);
    $api_stat = $res_cek['data']['status'] ?? 'waiting';

    if($api_stat == 'expired' || $api_stat == 'canceled') {
        mysqli_query($conn, "UPDATE transactions SET status='FAILED', account_data='Transaksi Expired / Dibatalkan' WHERE trx_local='$trx'");
        $status = 'FAILED';
    } else {
        $qr_image = $res_cek['data']['qr_image'] ?? '';
    }
}

$is_completed = ($status == 'COMPLETED');
$is_failed    = ($status == 'FAILED');
$is_pending   = ($status == 'WAITING' || $status == 'PAID' || $status == 'PROCESSING');
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice #<?= htmlspecialchars($trx) ?> - <?= htmlspecialchars($web_name) ?></title>
    
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#FFF4E0">

    <!-- Fonts & Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script>
        document.documentElement.classList.add('dark');
        try { localStorage.removeItem('theme'); } catch(e) {}
        
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                        mono: ['"JetBrains Mono"', 'monospace'],
                    },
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
    <style>
        /* Tombol berisi teks putih: teal dan coral digelapkan sedikit supaya kontras teks lolos 4.5:1 */
        .bg-deepTeal { background-color: #0B7B7A !important; }
        .hover\:bg-deepTeal-hover:hover { background-color: #096A69 !important; }
        .bg-poppyCoral { background-color: #C9411F !important; }
        .hover\:bg-poppyCoral-hover:hover { background-color: #AE3719 !important; }

        /* Skala teks layar sempit: label terkecil dinaikkan supaya tidak perlu diperbesar manual */
        @media (max-width: 1023px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col items-center justify-between p-4 sm:p-6 lg:p-10">

    <div class="max-w-xl w-full">
        <!-- Brand Header in Invoice -->
        <div class="flex flex-col items-center mb-6">
            <a href="index.php" class="flex items-center gap-2 mb-3 focus:outline-none">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 object-contain">
            </a>
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-[11px] font-bold bg-[#1E1E20] border border-[#323236] text-[#38b2ac] shadow-sm">
                <i class="fa-solid fa-receipt text-poppyCoral"></i> Tagihan Transaksi Digital
            </div>
        </div>

        <!-- Main Invoice Container -->
        <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl shadow-xl overflow-hidden">
            
            <!-- Invoice Meta Header -->
            <div class="p-5 border-b border-deepTeal/15 dark:border-darkSlate-border bg-butter/40 dark:bg-darkSlate-canvas/80 flex flex-col sm:flex-row justify-between items-center gap-3">
                <div class="text-center sm:text-left">
                    <span class="text-[10px] uppercase font-bold text-gray-500 dark:text-gray-400">Order ID Transaksi</span>
                    <h2 class="text-lg font-extrabold text-charcoal dark:text-white font-mono">#<?= htmlspecialchars($trx) ?></h2>
                </div>
                <div class="text-center sm:text-right">
                    <span class="text-[10px] uppercase font-bold text-gray-500 dark:text-gray-400">Item Produk</span>
                    <h2 class="text-sm font-bold text-deepTeal dark:text-[#38b2ac]"><?= htmlspecialchars($d['prod_name']) ?></h2>
                    <div class="mt-1.5 flex items-center gap-1.5 justify-center sm:justify-end">
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase <?= $is_buyer_order ? 'bg-poppyCoral/15 text-poppyCoral border border-poppyCoral/30' : 'bg-deepTeal/15 text-deepTeal border border-deepTeal/30' ?>">
                            <?= $is_buyer_order ? 'Buyer' : 'Reseller' ?>
                        </span>
                        <span class="text-[10px] font-semibold text-gray-400"><?= (int)$d['qty'] ?> unit</span>
                    </div>
                </div>
            </div>

            <!-- Invoice Card Body -->
            <div class="p-6 sm:p-8">
                <?php if($is_pending): ?>
                    <div id="payment-view" class="flex flex-col items-center text-center">
                        
                        <?php if($status == 'WAITING' && !empty($qr_image)): ?>
                            <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm mb-6 inline-block">
                                <img src="<?= htmlspecialchars($qr_image) ?>" class="w-52 h-52 sm:w-60 sm:h-60 mx-auto object-contain" alt="QRIS ArkPrem">
                                <div class="mt-2 text-center text-[11px] font-bold text-gray-600 uppercase tracking-wider">
                                    <i class="fa-solid fa-qrcode mr-1 text-deepTeal"></i> Scan QRIS Semua Bank & E-Wallet
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="mb-6">
                            <span class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 block mb-1">Total Pembayaran Pas</span>
                            <div class="text-4xl sm:text-5xl font-extrabold text-poppyCoral tracking-tight font-mono">
                                Rp <?= number_format($d['amount_pay'], 0, ',', '.') ?>
                            </div>
                            <span class="text-[11px] text-gray-400 mt-1 block">Pastikan nominal transfer sesuai digit di atas agar terverifikasi otomatis.</span>
                        </div>

                        <?php if($status == 'WAITING'): ?>
                            <button id="btnCheckManual" onclick="checkPaymentManual()" 
                                    class="w-full mb-4 py-3.5 px-4 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white font-bold text-xs sm:text-sm uppercase tracking-wide transition-all shadow-md flex items-center justify-center gap-2">
                                <i class="fa-solid fa-arrows-rotate"></i>
                                <span>Cek Pembayaran Manual</span>
                            </button>
                        <?php elseif($status == 'PAID' || $status == 'PROCESSING'): ?>
                            <button id="btnCheckOrder" onclick="checkOrderStatus()" 
                                    class="w-full mb-4 py-3.5 px-4 rounded-xl bg-poppyCoral hover:bg-poppyCoral-hover text-white font-bold text-xs sm:text-sm uppercase tracking-wide transition-all shadow-md flex items-center justify-center gap-2">
                                <i class="fa-solid fa-gear fa-spin"></i>
                                <span>Cek Status Pesanan Akun</span>
                            </button>
                        <?php endif; ?>

                        <!-- Real-time Status Banner -->
                        <div class="w-full bg-butter/60 dark:bg-darkSlate-canvas border border-deepTeal/15 dark:border-darkSlate-border rounded-xl p-3.5 flex items-center justify-center gap-3">
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-poppyCoral opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-poppyCoral"></span>
                            </span>
                            <span class="font-bold text-xs uppercase tracking-wide text-charcoal dark:text-white" id="status-text">
                                <?= ($status == 'PAID' || $status == 'PROCESSING') ? 'Pembayaran Diterima! Mesin Sedang Menyiapkan Akun...' : 'Menunggu Transfer Masuk (Auto Refresh)...' ?>
                            </span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Result View (Success or Failed) -->
                <div id="result-view" class="<?= (!$is_pending) ? '' : 'hidden' ?> text-center">
                    <div class="w-16 h-16 rounded-full mx-auto flex items-center justify-center text-3xl mb-4 shadow-sm <?= $is_completed ? 'bg-deepTeal text-white' : 'bg-red-500 text-white' ?>">
                        <i class="fa-solid <?= $is_completed ? 'fa-check' : 'fa-xmark' ?>"></i>
                    </div>
                    <h2 class="text-2xl font-extrabold text-charcoal dark:text-white mb-1">
                        <?= $is_completed ? 'Pesanan Berhasil Dikirim!' : 'Transaksi Tidak Berhasil' ?>
                    </h2>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-6">
                        <?= $is_completed ? 'Data akun pesanan Anda telah siap di bawah ini dan siap digunakan.' : 'Invoice telah kedaluwarsa atau pesanan gagal diproses pusat.' ?>
                    </p>

                    <div class="bg-gray-50 dark:bg-darkSlate-canvas border border-deepTeal/20 dark:border-darkSlate-border rounded-xl p-4 text-left relative mb-6 shadow-inner">
                        <div class="text-[10px] font-bold uppercase tracking-wider text-gray-400 mb-2 flex items-center justify-between gap-2 pr-12">
                            <span>Data Akun Digital</span>
                            <span class="text-deepTeal dark:text-[#38b2ac] whitespace-nowrap"><i class="fa-solid fa-lock mr-1"></i> Terenkripsi</span>
                        </div>
                        <pre id="account-data" class="font-mono text-xs sm:text-sm font-semibold whitespace-pre-wrap break-all <?= $is_completed ? 'text-charcoal dark:text-white' : 'text-red-500' ?>"><?= $is_completed ? htmlspecialchars($d['account_data']) : htmlspecialchars($d['account_data'] ?? "Order gagal diproses.") ?></pre>
                        <button type="button" onclick="copyToClipboard(document.getElementById('account-data').innerText)" 
                                class="absolute top-3 right-3 p-2 rounded-lg bg-white dark:bg-darkSlate-card border border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 hover:text-deepTeal hover:border-deepTeal transition-all shadow-sm" title="Salin Data">
                            <i class="fa-solid fa-copy text-xs"></i>
                        </button>
                    </div>

                    <div class="flex flex-col gap-2.5">
                        <?php if($is_completed): ?>
                            <a href="appspremium.php" class="w-full py-3 rounded-lg bg-deepTeal hover:bg-deepTeal-hover dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] text-xs font-bold transition-all shadow-sm">
                                Belanja Produk Lainnya
                            </a>
                            <?php if(!$is_buyer_order): ?>
                            <a href="riwayat.php" class="w-full py-3 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-deepTeal text-white text-xs font-bold transition-all text-center">
                                <i class="fa-solid fa-clock-rotate-left mr-1.5"></i> Buka Riwayat Pesanan
                            </a>
                            <?php endif; ?>
                        <?php else: ?>
                            <a href="index.php" class="w-full py-3 rounded-lg bg-gray-800 hover:bg-gray-900 dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] text-xs font-bold transition-all shadow-sm">
                                Kembali ke Beranda
                            </a>
                            <?php if($nomor_admin): ?>
                            <a href="https://wa.me/<?= htmlspecialchars($nomor_admin) ?>" target="_blank" class="text-xs font-bold text-deepTeal dark:text-white hover:underline mt-1">
                                Hubungi Admin WhatsApp
                            </a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Panduan Reseller -->
        <div id="modalPanduanReseller" class="fixed inset-0 z-50 hidden bg-black/60 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white dark:bg-[#1E1E20] border border-deepTeal/20 dark:border-[#323236] rounded-2xl max-w-2xl w-full shadow-2xl overflow-hidden my-6 max-h-[90vh] flex flex-col transition-colors">
                <!-- Modal Header -->
                <div class="px-5 py-4 border-b border-gray-100 dark:border-[#323236] flex items-center justify-between bg-warmCream/30 dark:bg-[#1E1E20]">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-deepTeal/10 dark:bg-deepTeal/20 text-deepTeal flex items-center justify-center font-bold">
                            <i class="fa-solid fa-store"></i>
                        </div>
                        <div>
                            <h3 class="font-extrabold text-charcoal dark:text-white text-base">Panduan Transaksi Reseller ArkPrem</h3>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Panduan lengkap tata cara bertransaksi sebagai reseller</p>
                        </div>
                    </div>
                    <button type="button" onclick="closeInfoModal('reseller')" class="w-8 h-8 rounded-lg text-gray-400 hover:text-charcoal dark:hover:text-white hover:bg-gray-100 dark:hover:bg-[#323236] flex items-center justify-center transition-colors">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>

                <!-- Modal Body -->
                <div class="p-5 sm:p-6 overflow-y-auto space-y-5 text-xs text-charcoal dark:text-gray-300">

                    <!-- Bagian 1: Persiapan Awal -->
                    <div>
                        <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-3 flex items-center gap-2">
                            <i class="fa-solid fa-clipboard-check text-deepTeal"></i>
                            Persiapan Awal
                        </h4>
                        <div class="space-y-2.5">
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal/15 dark:bg-deepTeal/20 text-deepTeal font-bold text-xs flex items-center justify-center shrink-0">
                                    <i class="fa-solid fa-lightbulb text-[11px]"></i>
                                </div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Pemahaman Produk</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Setiap reseller wajib memahami ketentuan, tipe akun (Sharing atau Private), batas perangkat, serta aturan garansi dari masing-masing layanan premium sebelum menawarkannya kepada pembeli.</p>
                                </div>
                            </div>
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal/15 dark:bg-deepTeal/20 text-deepTeal font-bold text-xs flex items-center justify-center shrink-0">
                                    <i class="fa-solid fa-wallet text-[11px]"></i>
                                </div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Metode Pembayaran</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Disarankan bagi setiap reseller untuk memiliki akun QRIS pribadi (atau rekening maupun e-wallet aktif) guna mempermudah proses penerimaan pembayaran dari pembeli maupun saat bertransaksi di sistem ArkPrem.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bagian 2: Alur Pemesanan -->
                    <div class="pt-1 border-t border-gray-100 dark:border-[#323236]">
                        <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-3 flex items-center gap-2">
                            <i class="fa-solid fa-route text-deepTeal"></i>
                            Alur Pemesanan dan Transaksi
                        </h4>
                        <div class="space-y-2.5">
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">1</div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Terima Pesanan dan Pembayaran Pembeli</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Saat pembeli ingin memesan layanan, arahkan pembayaran terlebih dahulu ke rekening, e-wallet, atau QRIS pribadi milik reseller sesuai harga jual yang telah ditentukan sendiri.</p>
                                </div>
                            </div>
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">2</div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Proses Order di Web ArkPrem</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Setelah dana dari pembeli terkonfirmasi masuk, segera buka situs resmi ArkPrem, pilih layanan yang sesuai dengan pesanan pembeli, lalu selesaikan pembayaran hingga detail akun diterima.</p>
                                </div>
                            </div>
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">3</div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Kirim Detail Akun ke Pembeli</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Teruskan rincian akun premium yang telah berhasil diproses kepada pembeli.</p>
                                </div>
                            </div>
                            <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                                <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">4</div>
                                <div>
                                    <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Kirim Panduan dan Ketentuan</div>
                                    <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Wajib sertakan pesan template berisi aturan penggunaan atau login serta syarat klaim garansi kepada pembeli agar terhindar dari kendala di kemudian hari, lalu transaksi selesai.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Kotak Peringatan Penting -->
                    <div class="p-4 rounded-xl bg-red-50 dark:bg-red-900/10 border border-red-200 dark:border-red-500/30">
                        <div class="flex items-start gap-3">
                            <div class="w-7 h-7 rounded-lg bg-red-100 dark:bg-red-500/20 text-red-500 font-bold text-xs flex items-center justify-center shrink-0 mt-0.5">
                                <i class="fa-solid fa-triangle-exclamation text-xs"></i>
                            </div>
                            <div>
                                <div class="font-bold text-red-600 dark:text-red-400 text-xs mb-1.5">Wajib Diperhatikan</div>
                                <p class="text-[11px] text-red-500 dark:text-red-300 leading-relaxed">Dilarang keras memberikan kode QRIS pembayaran dari web ArkPrem secara langsung kepada pembeli. Jika pembeli memindai QRIS ArkPrem secara langsung, nominal yang tertera adalah harga modal khusus reseller, bukan harga jual yang telah ditentukan. Hal ini akan membocorkan harga pusat dan merugikan margin keuntungan reseller sendiri.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Modal Footer -->
                <div class="px-5 py-3.5 border-t border-gray-100 dark:border-[#323236] flex items-center justify-end bg-warmCream/20 dark:bg-[#1E1E20]">
                    <button type="button" onclick="closeInfoModal('reseller')" class="px-4 py-2 rounded-xl bg-gray-100 dark:bg-[#27272A] hover:bg-gray-200 dark:hover:bg-[#323236] text-charcoal dark:text-white border border-transparent dark:border-[#323236] text-xs font-bold transition-all">
                        Tutup
                    </button>
                </div>
            </div>
        </div>

        <!-- Footer -->
        <footer class="mt-10 sm:mt-12 pt-6 sm:pt-8 border-t border-deepTeal/15 dark:border-darkSlate-border text-xs text-left">
            <div class="grid grid-cols-1 min-[360px]:grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 items-start mb-6 sm:mb-8">
                <!-- Kolom 1 Kiri (md:col-span-6): Logo, Deskripsi, Tombol WA -->
                <div class="col-span-full md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-6 object-contain dark:hidden">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 object-contain hidden dark:block">
                    </div>
                    <p class="text-xs text-gray-500 dark:text-[#A1A1AA] max-w-md leading-relaxed mb-4">
                        ArkPrem adalah platform penyedia layanan digital dan akun premium terpercaya dengan sistem transaksi otomatis 24 jam yang cepat, aman, dan hemat.
                    </p>
                    <?php if($admin_wa_link): ?>
                    <div>
                        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                           class="w-9 h-9 rounded-full border border-deepTeal/30 dark:border-white/20 text-deepTeal hover:text-white dark:text-gray-300 dark:hover:text-white hover:bg-deepTeal dark:hover:bg-white dark:hover:text-darkSlate-canvas hover:border-deepTeal dark:hover:border-white flex items-center justify-center transition-all shadow-sm"
                           title="Hubungi WhatsApp Admin">
                            <i class="fa-brands fa-whatsapp text-base"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Kolom 2 Tengah (md:col-span-3): LAYANAN -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3">
                        LAYANAN
                    </h4>
                    <ul class="space-y-2 text-xs font-semibold text-gray-600 dark:text-gray-300">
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
                        <li>
                            <button type="button" onclick="openInfoModal('reseller')" class="hover:text-deepTeal dark:hover:text-white transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Panduan Reseller</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Kolom 3 Kanan (md:col-span-3): HUBUNGI KAMI -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3">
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
                               class="font-medium hover:text-deepTeal dark:hover:text-white transition-colors whitespace-nowrap leading-tight">
                                <?= htmlspecialchars($admin_wa_formatted ?: ('+' . $admin_wa_link)) ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Copyright -->
            <div class="border-t border-gray-100 dark:border-darkSlate-border pt-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1.5 sm:gap-2 text-[11px] text-gray-500 dark:text-[#A1A1AA] font-medium text-left sm:text-center">
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
            </div>
        </footer>
    </div>

    <!-- Copy Toast Notification -->
    <div id="copy-toast" class="fixed bottom-6 bg-charcoal text-white px-4 py-2.5 rounded-lg text-xs font-bold shadow-lg transform translate-y-20 transition-transform duration-200 z-50 flex items-center gap-2">
        <i class="fa-solid fa-check-circle text-deepTeal"></i>
        <span>Data akun berhasil disalin ke clipboard!</span>
    </div>

    <!-- Operational Scripts -->
    <script>
        function copyToClipboard(text) {
            navigator.clipboard.writeText(text);
            const toast = document.getElementById('copy-toast');
            toast.classList.remove('translate-y-20');
            setTimeout(() => toast.classList.add('translate-y-20'), 2200);
        }

        // 1. Manual Payment Verification AJAX
        function checkPaymentManual() {
            const btn = $('#btnCheckManual');
            const originalHtml = btn.html();
            btn.prop('disabled', true).html('<i class="fa-solid fa-spinner animate-spin"></i><span>Sedang Memeriksa...</span>');

            $.ajax({
                url: window.location.href,
                type: 'POST',
                data: { action: 'manual_check' },
                dataType: 'json',
                success: function(data) {
                    if(data.success && data.status === 'PAID') {
                        $('#status-text').text('PEMBAYARAN DITERIMA! MENYIAPKAN AKUN...');
                        
                        $.post('pay.php?trx=<?= urlencode($trx) ?>', {action: 'order_check', trx: '<?= $trx ?>'}, function(workerData) {
                            if(workerData.status === 'COMPLETED') {
                                Swal.fire({ 
                                    icon: 'success', 
                                    title: 'Pembayaran Sukses!', 
                                    text: 'Akun Anda sudah selesai diproses.', 
                                    confirmButtonColor: '#0E9594' 
                                }).then(() => location.reload());
                            } else if(workerData.status === 'FAILED') {
                                Swal.fire({ 
                                    icon: 'error', 
                                    title: 'Transaksi Gagal', 
                                    text: workerData.msg || 'Transaksi gagal diproses pusat.', 
                                    confirmButtonColor: '#0E9594' 
                                }).then(() => location.reload());
                            } else {
                                location.reload(); 
                            }
                        }, 'json').fail(function() {
                            location.reload();
                        });
                    } else {
                        Swal.fire({ 
                            icon: 'info', 
                            title: 'Belum Terdeteksi', 
                            text: data.msg || 'Pembayaran belum masuk.', 
                            confirmButtonColor: '#0E9594' 
                        });
                        btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(xhr) {
                    Swal.fire({ 
                        icon: 'error', 
                        title: 'Gangguan Server', 
                        text: 'Gagal menghubungi server. Silakan coba kembali sesaat lagi.', 
                        confirmButtonColor: '#0E9594' 
                    });
                    btn.prop('disabled', false).html(originalHtml);
                }
            });
        }

        // 2. Order Processing Status Check AJAX
        function checkOrderStatus() {
            const btn = $('#btnCheckOrder');
            const originalHtml = btn.html();
            btn.prop('disabled', true).html('<i class="fa-solid fa-spinner animate-spin"></i><span>Mengecek Pusat...</span>');

            $.ajax({
                url: 'pay.php?trx=<?= urlencode($trx) ?>',
                type: 'POST',
                data: { action: 'order_check', trx: '<?= $trx ?>' },
                dataType: 'json',
                success: function(workerData) {
                    if(workerData.status === 'COMPLETED') {
                        Swal.fire({ 
                            icon: 'success', 
                            title: 'Pesanan Selesai!', 
                            text: 'Akun sudah siap digunakan.', 
                            confirmButtonColor: '#0E9594' 
                        }).then(() => location.reload());
                    } else if(workerData.status === 'FAILED') {
                        Swal.fire({ 
                            icon: 'error', 
                            title: 'Gagal Diproses', 
                            text: workerData.msg || 'Kendala dari server pusat.', 
                            confirmButtonColor: '#0E9594' 
                        }).then(() => location.reload());
                    } else {
                        Swal.fire({ 
                            icon: 'info', 
                            title: 'Sedang Diproses', 
                            text: 'Sistem pusat sedang menyiapkan akun Anda, mohon tunggu sebentar.', 
                            confirmButtonColor: '#0E9594' 
                        });
                        btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(xhr) {
                    Swal.fire({ 
                        icon: 'error', 
                        title: 'Koneksi Terputus', 
                        text: 'Gagal memeriksa status pesanan.', 
                        confirmButtonColor: '#0E9594' 
                    });
                    btn.prop('disabled', false).html(originalHtml);
                }
            });
        }

        <?php if($is_pending): ?>
        // Interval auto check tiap 5 detik jalan di background
        setInterval(function() {
            $.get('pay.php?action=status_check&trx=<?= urlencode($trx) ?>', function(res) {
                if(res.status === 'COMPLETED' || res.status === 'FAILED' || (res.status === 'PAID' && '<?= $status ?>' === 'WAITING')) {
                    location.reload();
                }
            });
        }, 5000);
        <?php endif; ?>

        function openInfoModal(type) {
            if (type === 'reseller') {
                const modal = document.getElementById('modalPanduanReseller');
                if (modal) {
                    modal.classList.remove('hidden');
                    document.body.style.overflow = 'hidden';
                }
            }
        }

        function closeInfoModal(type) {
            if (type === 'reseller') {
                const modal = document.getElementById('modalPanduanReseller');
                if (modal) {
                    modal.classList.add('hidden');
                    document.body.style.overflow = '';
                }
            }
        }

        const resellerModal = document.getElementById('modalPanduanReseller');
        if (resellerModal) {
            resellerModal.addEventListener('click', function(e) {
                if (e.target === this) {
                    this.classList.add('hidden');
                    document.body.style.overflow = '';
                }
            });
        }
    </script>
<script>
(function () {
    try {
        var trx = <?= json_encode((string)$trx) ?>;
        var wa = <?= json_encode((string)($d['target_wa'] ?? '')) ?>;
        var key = 'arkprem.orders';
        var list = JSON.parse(window.localStorage.getItem(key) || '[]');
        if (!Array.isArray(list)) list = [];
        list = list.filter(function (x) { return x && x.trx !== trx; });
        list.unshift({ trx: trx, wa: wa, at: Date.now() });
        window.localStorage.setItem(key, JSON.stringify(list.slice(0, 20)));
    } catch (e) {}
})();
</script>
</body>
</html>
