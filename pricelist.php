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

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ============================================================
// RESELLER ONLY (harga modal tidak untuk mode Buyer)
// ============================================================
$current_reseller = ark_require_reseller();
$reseller_id = (int)$current_reseller['id'];
$role = 'reseller';

// ============================================================
// 1. SETTINGS & PRICING
// ============================================================
$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');
$nomor_admin = ark_setting('nomor_admin', '');
$admin_wa_link = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa_link);

// ============================================================
// 2. DATA HARGA LOKAL & REAL-TIME API
// ============================================================
$service_rows = ark_load_service_overrides();

$res_api = requestAPI('products', []);
$product_list = [];

if(isset($res_api['success']) && $res_api['success']) {
    foreach($res_api['products'] as $p) {
        $id = (int)$p['id'];
        $stock = (int)$p['stock'];
        $status = strtolower($p['status'] ?? 'available');
        $override = $service_rows[$id] ?? [];

        $price_jual = (float)ark_variant_price([
            'price' => (double)$p['price'],
            'price_reseller' => $override['price_reseller'] ?? null,
            'price_buyer' => $override['price_buyer'] ?? null,
            'price_jual' => $override['price_jual'] ?? 0,
            'order_type' => 'automatic',
        ], $role);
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
            'manual' => false,
            'package_count' => 0,
        ];
    }
}

// Produk Manual Order ikut tampil di pricelist reseller, harga diambil dari paket terendah
foreach (ark_manual_catalog() as $mp) {
    $pkg_prices = [];
    foreach ((array)($mp['packages'] ?? []) as $pkg) {
        $pkg_prices[] = (float)ark_variant_price([
            'price' => 0,
            'price_reseller' => $pkg['price_reseller'] ?? 0,
            'price_buyer' => $pkg['price_buyer'] ?? 0,
            'price_jual' => $pkg['price_reseller'] ?? 0,
            'order_type' => 'manual',
        ], $role);
    }
    $manual_price = $pkg_prices ? min($pkg_prices) : (float)($mp['price_reseller'] ?? 0);
    $manual_stock = (int)($mp['stock'] ?? 0);
    $manual_images = (array)($mp['images'] ?? []);
    $product_list[] = [
        'id' => (int)$mp['id'],
        'name' => (string)$mp['name'],
        'stock' => $manual_stock,
        'status' => (string)($mp['status'] ?? 'available'),
        'is_ready' => $manual_stock > 0,
        'price_jual' => $manual_price,
        'price_formatted' => 'Rp ' . number_format($manual_price, 0, ',', '.'),
        'image' => !empty($manual_images[0]['file_path']) ? $manual_images[0]['file_path'] : 'logo_kit/masters/arkprem-symbol.svg',
        'manual' => true,
        'package_count' => count((array)($mp['packages'] ?? [])),
    ];
}

// Urutkan produk agar stok ready (> 0) berada di atas, diikuti stok kosong
usort($product_list, function($a, $b) {
    if ($a['is_ready'] !== $b['is_ready']) {
        return $b['is_ready'] <=> $a['is_ready'];
    }
    return strcasecmp($a['name'], $b['name']);
});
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
    <style>
        /* Tombol berisi teks putih: teal dan coral digelapkan sedikit supaya kontras teks lolos 4.5:1 */
        .bg-deepTeal { background-color: #0B7B7A !important; }
        .hover\:bg-deepTeal-hover:hover { background-color: #096A69 !important; }
        .bg-poppyCoral { background-color: #C9411F !important; }
        .hover\:bg-poppyCoral-hover:hover { background-color: #AE3719 !important; }

        /* Skala teks layar sempit: label terkecil dinaikkan supaya tidak perlu diperbesar manual */
        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }

            /* Baris pricelist jadi kartu dua tingkat: nama di atas, status dan harga sebaris */
            .plist thead { display: none; }
            .plist tbody tr { display: grid; grid-template-columns: 1fr auto; gap: 8px 12px; padding: 12px 14px; align-items: center; }
            .plist tbody td { padding: 0 !important; border: 0 !important; }
            .plist tbody td:nth-child(1) { grid-area: 1 / 1 / 2 / 3; }
            .plist tbody td:nth-child(2) { grid-area: 2 / 1 / 3 / 2; text-align: left !important; }
            .plist tbody td:nth-child(3) { grid-area: 2 / 2 / 3 / 3; text-align: right !important; }
            .plist tbody td[colspan] { grid-area: 1 / 1 / 2 / 3; text-align: center !important; }
        }
    </style>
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
                <a href="katalog.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold shadow-sm transition-all focus:outline-none">
                    <i class="fa-solid fa-store text-xs"></i>
                    <span>Katalog</span>
                </a>

                <!-- Logout Button -->
                <a href="logout.php" title="Keluar akun reseller"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-500 border border-red-500/20 text-xs font-bold transition-all focus:outline-none">
                    <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                    <span>Logout</span>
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
                <table class="plist w-full text-left text-xs sm:text-sm">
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
                            <?php
                            $initial = mb_strtoupper(mb_substr(trim((string)$item['name']), 0, 1));
                            $fallback_img = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" rx="20" fill="#27272A"/><text x="48" y="62" font-family="Plus Jakarta Sans,Arial,sans-serif" font-size="36" font-weight="800" fill="#5EEAD4" text-anchor="middle">' . $initial . '</text></svg>');
                            ?>
                            <tr class="item-row hover:bg-[#27272A]/70 transition-colors <?= !$item['is_ready'] ? 'opacity-60' : '' ?>" 
                                data-name="<?= htmlspecialchars(strtolower($item['name'])) ?>"
                                data-ready="<?= $item['is_ready'] ? '1' : '0' ?>"
                                data-price-fmt="<?= $item['price_formatted'] ?>">
                                
                                <!-- Kolom Layanan -->
                                <td class="py-3 px-4 sm:px-6">
                                    <div class="flex items-center gap-3">
                                        <div class="w-8 h-8 sm:w-9 sm:h-9 rounded-xl overflow-hidden shadow-sm shrink-0 bg-[#27272A] p-0.5">
                                            <img src="<?= htmlspecialchars($item['image'] ?: $fallback_img) ?>" alt="<?= htmlspecialchars($item['name']) ?>" class="w-full h-full object-cover rounded-lg <?= !$item['is_ready'] ? 'grayscale-[20%]' : '' ?>"
                                                 onerror="this.onerror=null;this.src='<?= htmlspecialchars($fallback_img, ENT_QUOTES) ?>';">
                                        </div>
                                        <div class="min-w-0">
                                            <div class="font-bold text-white text-xs sm:text-sm truncate max-w-xs sm:max-w-md">
                                                <?= htmlspecialchars($item['name']) ?>
                                            </div>
                                            <div class="text-[10px] text-[#A1A1AA] font-mono mt-0.5">
                                                <?php if (!empty($item['manual'])): ?>
                                                Manual Order &middot; <?= (int)$item['package_count'] ?> paket
                                                <?php else: ?>
                                                ID: <?= $item['id'] ?>
                                                <?php endif; ?>
                                            </div>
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
                                            <span class="w-1.5 h-1.5 rounded-full bg-red-400"></span>
                                            Stok Habis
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
