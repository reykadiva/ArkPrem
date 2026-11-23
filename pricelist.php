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
$current_reseller = check_reseller_auth();
$reseller_id = (int)$current_reseller['id'];

// ============================================================
// 1. SETTINGS & PRICING
// ============================================================
$res_settings = mysqli_query($conn, "SELECT * FROM settings WHERE setting_key IN ('web_name', 'nomor_admin', 'profit_markup', 'markup_type', 'web_logo')");
$settings = [];
while($s = mysqli_fetch_assoc($res_settings)) {
    $settings[$s['setting_key']] = $s['setting_value'];
}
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
$markup_val = (float)($settings['profit_markup'] ?? 10);
$markup_type = $settings['markup_type'] ?? 'percent'; 

// ============================================================
// 2. DATA HARGA LOKAL & REAL-TIME API
// ============================================================
$local_prices = [];
$q_prices = mysqli_query($conn, "SELECT id, price_jual FROM services");
while($row = mysqli_fetch_assoc($q_prices)) {
    $local_prices[$row['id']] = (double)$row['price_jual'];
}

$res_api = requestAPI('products', []);
$product_list = [];

if(isset($res_api['success']) && $res_api['success']) {
    foreach($res_api['products'] as $p) {
        $id = $p['id'];
        $api_price = (double)$p['price'];
        $stock = (int)$p['stock'];
        $status = strtolower($p['status'] ?? 'available');
        
        $auto_price = ($markup_type == 'nominal') ? ($api_price + $markup_val) : ($api_price + ($api_price * ($markup_val / 100)));
        $price_jual = isset($local_prices[$id]) && $local_prices[$id] > 0 ? $local_prices[$id] : $auto_price;
        $image = !empty($p['image']) ? $p['image'] : 'logo_kit/masters/arkprem-symbol.svg';

        $is_ready = ($status === 'available' && $stock > 0);

        $product_list[] = [
            'id' => $id,
            'name' => $p['name'],
            'stock' => $stock,
            'status' => $status,
            'is_ready' => $is_ready,
            'price_jual' => $price_jual,
            'price_formatted' => 'Rp ' . number_format($price_jual, 0, ',', '.'),
            'image' => $image,
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pricelist Reseller - <?= htmlspecialchars($web_name) ?></title>
    
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#121212">

    <!-- Fonts & Tailwind -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                        mono: ['"JetBrains Mono"', 'monospace'],
                    },
                    colors: {
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: {
                            canvas: '#121212',
                            card: '#1E1E20',
                            cardHover: '#27272A',
                            border: '#323236',
                        },
                        charcoal: '#161616',
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col transition-colors">

    <!-- Navigation Header -->
    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
            <!-- Brand Logo -->
            <a href="index.php" class="flex items-center gap-2 shrink-0 group focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 md:h-9 object-contain">
            </a>

            <!-- Navigation Links -->
            <div class="flex items-center gap-2 sm:gap-3">
                <a href="index.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] border border-[#323236] text-gray-300 hover:text-white hover:border-white/40 text-xs font-semibold shadow-sm transition-all focus:outline-none">
                    <i class="fa-solid fa-store text-xs"></i>
                    <span>Katalog</span>
                </a>

                <a href="pricelist.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-white text-[#121212] text-xs font-bold shadow-sm transition-all focus:outline-none">
                    <i class="fa-solid fa-tags text-xs"></i>
                    <span>Pricelist</span>
                </a>

                <!-- Reseller Profile Badge -->
                <div class="hidden md:flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-[#1E1E20] border border-[#323236] text-[11px] font-semibold text-gray-300">
                    <i class="fa-solid fa-circle-user text-white"></i>
                    <span class="max-w-[100px] truncate" title="<?= htmlspecialchars($current_reseller['name']) ?>"><?= htmlspecialchars($current_reseller['username']) ?></span>
                </div>

                <!-- Logout Button -->
                <a href="logout.php" title="Keluar akun reseller"
                   class="inline-flex items-center gap-1 px-2.5 sm:px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-500 border border-red-500/20 text-xs font-bold transition-all focus:outline-none">
                    <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                    <span class="hidden sm:inline">Logout</span>
                </a>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12">
        <!-- Title & Subtitle Section -->
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-6 sm:mb-8 pb-6 border-b border-[#323236]">
            <div>
                <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#1E1E20] border border-[#323236] text-[11px] font-bold text-gray-300 uppercase tracking-wider mb-2">
                    <i class="fa-solid fa-bolt text-poppyCoral"></i> Real-Time Synchronized
                </div>
                <h1 class="text-2xl sm:text-3xl lg:text-4xl font-extrabold text-white tracking-tight">Daftar Harga Reseller</h1>
                <p class="text-xs sm:text-sm text-[#A1A1AA] mt-1 max-w-2xl leading-relaxed">
                    Harga final transaksi reseller terupdate otomatis dengan stok live pusat 24 jam nonstop.
                </p>
            </div>

            <!-- Action: Salin Pricelist -->
            <div class="flex items-center gap-2 self-start md:self-auto">
                <button type="button" onclick="copyPricelistText()" 
                        class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white hover:bg-gray-100 text-[#121212] font-bold text-xs shadow-md transition-all active:scale-[0.98]">
                    <i class="fa-solid fa-copy text-sm"></i>
                    <span>Salin Pricelist</span>
                </button>
            </div>
        </div>

        <!-- Controls: Search Input & Ready Filter Toggle -->
        <div class="grid grid-cols-1 sm:grid-cols-12 gap-3 mb-6">
            <!-- Search Box -->
            <div class="sm:col-span-8 relative">
                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 text-sm pointer-events-none">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </span>
                <input type="text" id="filterKeyword" oninput="applyPricelistFilter()" 
                       placeholder="Cari layanan (cth: CapCut, Spotify, Netflix)..."
                       class="w-full h-12 bg-[#1E1E20] border border-[#323236] rounded-xl pl-11 pr-10 text-xs sm:text-sm font-medium text-white placeholder-gray-500 focus:outline-none focus:border-white focus:ring-1 focus:ring-white transition-all shadow-sm">
                <button type="button" id="clearFilterBtn" onclick="clearPricelistFilter()" 
                        class="hidden absolute right-3 top-1/2 -translate-y-1/2 w-7 h-7 rounded-lg bg-[#27272A] hover:bg-[#323236] text-gray-400 hover:text-white transition-colors flex items-center justify-center text-xs">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Filter Status: Semua vs Ready Saja -->
            <div class="sm:col-span-4 flex items-center gap-2 bg-[#1E1E20] border border-[#323236] rounded-xl p-1">
                <button type="button" onclick="setStatusFilter('all')" id="btnFilterAll"
                        class="flex-1 h-10 rounded-lg text-xs font-bold transition-all bg-white text-[#121212]">
                    Semua (<span id="countAll"><?= count($product_list) ?></span>)
                </button>
                <button type="button" onclick="setStatusFilter('ready')" id="btnFilterReady"
                        class="flex-1 h-10 rounded-lg text-xs font-bold transition-all text-[#A1A1AA] hover:text-white">
                    Ready Saja (<span id="countReady"><?= count(array_filter($product_list, fn($x) => $x['is_ready'])) ?></span>)
                </button>
            </div>
        </div>

        <!-- Pricelist Table Container -->
        <div class="bg-[#1E1E20] border border-[#323236] rounded-2xl overflow-hidden shadow-2xl">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs sm:text-sm">
                    <thead class="bg-[#27272A] border-b border-[#323236] text-[11px] sm:text-xs font-bold uppercase tracking-wider text-[#A1A1AA]">
                        <tr>
                            <th class="py-3.5 px-4 sm:px-6">Nama Layanan</th>
                            <th class="py-3.5 px-4 sm:px-6 text-center">Status & Stok</th>
                            <th class="py-3.5 px-4 sm:px-6 text-right">Harga Reseller</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#323236]" id="pricelistTableBody">
                        <?php if(!empty($product_list)): ?>
                            <?php foreach($product_list as $item): ?>
                            <tr class="item-row hover:bg-[#27272A]/70 transition-colors" 
                                data-name="<?= htmlspecialchars(strtolower($item['name'])) ?>"
                                data-ready="<?= $item['is_ready'] ? '1' : '0' ?>"
                                data-price-fmt="<?= $item['price_formatted'] ?>">
                                
                                <!-- Kolom Layanan -->
                                <td class="py-3 px-4 sm:px-6">
                                    <div class="flex items-center gap-3">
                                        <div class="w-8 h-8 sm:w-9 sm:h-9 rounded-xl overflow-hidden shadow-sm shrink-0 bg-[#27272A] p-0.5">
                                            <img src="<?= htmlspecialchars($item['image']) ?>" alt="<?= htmlspecialchars($item['name']) ?>" class="w-full h-full object-cover rounded-lg">
                                        </div>
                                        <div class="min-w-0">
                                            <div class="font-bold text-white text-xs sm:text-sm truncate max-w-xs sm:max-w-md">
                                                <?= htmlspecialchars($item['name']) ?>
                                            </div>
                                            <div class="text-[10px] text-[#A1A1AA] font-mono mt-0.5">ID: <?= $item['id'] ?></div>
                                        </div>
                                    </div>
                                </td>

                                <!-- Kolom Status & Stok -->
                                <td class="py-3 px-4 sm:px-6 text-center">
                                    <?php if($item['is_ready']): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-500/10 border border-emerald-500/30 text-emerald-400">
                                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                                            Ready (<?= $item['stock'] ?>)
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold bg-red-500/10 border border-red-500/30 text-red-400">
                                            Kosong
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <!-- Kolom Harga Reseller -->
                                <td class="py-3 px-4 sm:px-6 text-right">
                                    <span class="font-extrabold text-white text-xs sm:text-sm font-mono tracking-tight">
                                        <?= $item['price_formatted'] ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3" class="py-12 text-center text-gray-500 text-xs">
                                    Belum ada produk yang tersedia saat ini.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Empty Filter State -->
            <div id="filterEmptyState" class="hidden py-14 text-center px-4">
                <div class="w-12 h-12 rounded-2xl bg-white/5 border border-white/10 text-white flex items-center justify-center mx-auto mb-3 text-lg">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </div>
                <h3 class="text-sm font-bold text-white mb-1">Layanan Tidak Ditemukan</h3>
                <p class="text-xs text-[#A1A1AA] mb-4">Tidak ada item yang sesuai dengan kata kunci atau filter status.</p>
                <button type="button" onclick="clearPricelistFilter()" class="px-4 py-2 rounded-xl bg-white text-[#121212] font-bold text-xs transition-all">
                    Reset Filter
                </button>
            </div>
        </div>
    </main>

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
    <footer class="bg-[#1E1E20] border-t border-[#323236] mt-auto transition-colors">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12 md:py-16">
            <div class="grid grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 lg:gap-12 items-start text-left">
                
                <!-- Kolom 1 Kiri: Logo, Deskripsi Singkat, & Tombol WA -->
                <div class="col-span-2 md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain">
                    </div>
                    <p class="text-xs sm:text-[13px] text-[#A1A1AA] max-w-md leading-relaxed mb-4">
                        ArkPrem adalah platform penyedia layanan digital dan akun premium terpercaya dengan sistem transaksi otomatis 24 jam yang cepat, aman, dan hemat.
                    </p>
                    <?php if($admin_wa_link): ?>
                    <div>
                        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                           class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border border-white/20 text-gray-300 hover:text-white hover:bg-white hover:text-[#121212] hover:border-white flex items-center justify-center transition-all shadow-sm focus:outline-none"
                           title="Hubungi WhatsApp Admin">
                            <i class="fa-brands fa-whatsapp text-base sm:text-lg"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Kolom 2 Tengah: LAYANAN -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-white mb-3 sm:mb-4">
                        LAYANAN
                    </h4>
                    <ul class="space-y-2.5 text-xs font-semibold text-gray-300">
                        <li>
                            <a href="pricelist.php" class="text-white hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Pricelist Real-Time</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Klaim Garansi</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Syarat & Ketentuan</span>
                            </a>
                        </li>
                        <li>
                            <a href="index.php" class="hover:text-white transition-colors flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Cara Order</span>
                            </a>
                        </li>
                        <li>
                            <button type="button" onclick="openInfoModal('reseller')" class="hover:text-white transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Panduan Reseller</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Kolom 3 Kanan: HUBUNGI KAMI -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-white mb-3 sm:mb-4">
                        HUBUNGI KAMI
                    </h4>
                    <div class="space-y-2.5 text-xs text-gray-300">
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-location-dot text-white text-sm shrink-0 mt-0.5"></i>
                            <span class="font-medium leading-tight">Jawa Barat, Indonesia</span>
                        </div>
                        <?php if($admin_wa_link): ?>
                        <div class="flex items-start gap-2">
                            <i class="fa-brands fa-whatsapp text-white text-sm shrink-0 mt-0.5"></i>
                            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                               class="font-medium hover:text-white transition-colors break-all leading-tight">
                                <?= htmlspecialchars($admin_wa_formatted ?: ('+' . $admin_wa_link)) ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- Copyright & Mandatory Original Author Attribution -->
        <div class="border-t border-[#323236] py-4 text-[11px] text-[#A1A1AA] font-medium">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1.5 sm:gap-2 text-left sm:text-center">
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
                <span>Original Script Engine by <strong class="text-white">MARSHEP OLLO</strong> &copy; 2026</span>
            </div>
        </div>
    </footer>

    <!-- Interactive Filter & Copy Script -->
    <script>
        let currentStatusFilter = 'all';

        function setStatusFilter(filter) {
            currentStatusFilter = filter;
            const btnAll = document.getElementById('btnFilterAll');
            const btnReady = document.getElementById('btnFilterReady');

            if (filter === 'all') {
                btnAll.className = 'flex-1 h-10 rounded-lg text-xs font-bold transition-all bg-white text-[#121212]';
                btnReady.className = 'flex-1 h-10 rounded-lg text-xs font-bold transition-all text-[#A1A1AA] hover:text-white';
            } else {
                btnReady.className = 'flex-1 h-10 rounded-lg text-xs font-bold transition-all bg-white text-[#121212]';
                btnAll.className = 'flex-1 h-10 rounded-lg text-xs font-bold transition-all text-[#A1A1AA] hover:text-white';
            }
            applyPricelistFilter();
        }

        function applyPricelistFilter() {
            const query = document.getElementById('filterKeyword').value.trim().toLowerCase();
            const clearBtn = document.getElementById('clearFilterBtn');
            clearBtn.classList.toggle('hidden', query === '');

            const rows = document.querySelectorAll('.item-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const name = row.getAttribute('data-name');
                const isReady = row.getAttribute('data-ready') === '1';

                const matchText = (query === '' || name.includes(query));
                const matchStatus = (currentStatusFilter === 'all' || (currentStatusFilter === 'ready' && isReady));

                if (matchText && matchStatus) {
                    row.classList.remove('hidden');
                    visibleCount++;
                } else {
                    row.classList.add('hidden');
                }
            });

            const emptyState = document.getElementById('filterEmptyState');
            if (emptyState) {
                emptyState.classList.toggle('hidden', visibleCount > 0);
            }
        }

        function clearPricelistFilter() {
            document.getElementById('filterKeyword').value = '';
            applyPricelistFilter();
        }

        function copyPricelistText() {
            const rows = document.querySelectorAll('.item-row');
            let textLines = [];
            textLines.push("🔥 *PRICELIST RESELLER <?= strtoupper(htmlspecialchars($web_name)) ?>* 🔥");
            textLines.push("📅 Update: <?= date('d M Y, H:i') ?> WIB\n");

            let count = 0;
            rows.forEach(row => {
                if (!row.classList.contains('hidden')) {
                    const name = row.querySelector('td:first-child .font-bold').innerText.trim();
                    const price = row.getAttribute('data-price-fmt');
                    const isReady = row.getAttribute('data-ready') === '1';
                    const statusText = isReady ? '✅ Ready' : '❌ Kosong';
                    textLines.push(`• ${name} [${statusText}] -> *${price}*`);
                    count++;
                }
            });

            if (count === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'Tidak Ada Item',
                    text: 'Tidak ada item yang dapat disalin dengan filter saat ini.',
                    confirmButtonColor: '#000'
                });
                return;
            }

            textLines.push("\n⚡ *Order Otomatis 24 Jam:* <?= (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] ?>");
            const fullText = textLines.join("\n");

            navigator.clipboard.writeText(fullText).then(() => {
                Swal.fire({
                    icon: 'success',
                    title: 'Pricelist Disalin!',
                    text: `${count} daftar harga berhasil disalin ke clipboard Anda.`,
                    timer: 2000,
                    showConfirmButton: false,
                    toast: true,
                    position: 'top-end'
                });
            }).catch(err => {
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal Menyalin',
                    text: 'Silakan salin teks secara manual.',
                    confirmButtonColor: '#000'
                });
            });
        }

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
</body>
</html>
