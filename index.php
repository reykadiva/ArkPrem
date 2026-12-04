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

// ============================================================
// DUAL MODE: BUYER (tanpa login) / RESELLER (login ketat)
// ============================================================
$current_reseller = ark_reseller();
$is_reseller     = (bool)$current_reseller;
$role            = $is_reseller ? 'reseller' : 'buyer';
$reseller_id     = $is_reseller ? (int)$current_reseller['id'] : 0;
$is_ajax         = isset($_POST['action']);

// Pilihan "Masuk sebagai Buyer" bisa dipanggil lewat ?mode=buyer
if (!$is_reseller && isset($_GET['mode']) && $_GET['mode'] === 'buyer') {
    ark_cookie_set(ARK_MODE_COOKIE, 'buyer', 365, false);
    header('Location: index.php');
    exit;
}

// ============================================================
// 0. EMBEDDED AJAX UNTUK CEK KUPON (TANPA PERLU FILE BARU)
// ============================================================
if(isset($_POST['action']) && $_POST['action'] == 'check_coupon') {
    header('Content-Type: application/json');
    $code = mysqli_real_escape_string($conn, strtoupper(trim($_POST['code'])));
    $total_belanja = (double)$_POST['total'];
    
    $q = mysqli_query($conn, "SELECT * FROM coupons WHERE code='$code' AND status='active' AND expired_at >= CURDATE() AND quota > 0");
    $coupon = mysqli_fetch_assoc($q);
    
    if($coupon) {
        if($total_belanja >= $coupon['min_order']) {
            echo json_encode(['success' => true, 'data' => $coupon]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Gagal bro! Minimal order buat kupon ini Rp ' . number_format($coupon['min_order'])]);
        }
    } else {
        echo json_encode(['success' => false, 'msg' => 'Kupon nggak valid, kuota habis, atau udah expired!']);
    }
    exit;
}

// ============================================================
// 1. PENGATURAN & LACAK PESANAN
// ============================================================
$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');
$nomor_admin = ark_setting('nomor_admin', '');
$admin_wa_link = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa_link);
$web_logo = ark_setting('web_logo', '');
$og_image = "logo_kit/masters/arkprem-horizontal.svg";
$join_wa_link = ark_wa_link(ark_wa_fill(
    ark_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE),
    ['web_name' => $web_name]
));

$error_msg = null;
if(isset($_GET['search_invoice'])) {
    $inv = mysqli_real_escape_string($conn, trim((string)$_GET['search_invoice']));
    $scope = $is_reseller
        ? "AND reseller_id='$reseller_id'"
        : "AND (reseller_id IS NULL OR role_type='buyer')";
    $q_inv = mysqli_query($conn, "SELECT trx_local FROM transactions WHERE (trx_local = '$inv' OR target_wa = '$inv') $scope ORDER BY id DESC LIMIT 1");
    $data = $q_inv ? mysqli_fetch_assoc($q_inv) : null;

    if($data) {
        header("Location: pay.php?trx=" . urlencode($data['trx_local']));
        exit;
    } else {
        $error_msg = "Pesanan tidak ditemukan. Mohon periksa kembali Order ID atau nomor WhatsApp yang dipakai saat order.";
    }
}

// ============================================================
// 2. DATA HARGA LOKAL & HIT API PUSAT
// ============================================================
$service_rows = ark_load_service_overrides();

$res_api = requestAPI('products', []);
$library = [];

$brand_keywords = [
    'capcut' => 'CapCut', 'alight' => 'Alight Motion', 'am ' => 'Alight Motion',
    'chatgpt' => 'ChatGPT', 'gpt' => 'ChatGPT', 'canva' => 'Canva',
    'netflix' => 'Netflix', 'viu' => 'Viu', 'prime' => 'Prime Video',
    'youtube' => 'YouTube', 'yt ' => 'YouTube', 'spotify' => 'Spotify',
    'vidio' => 'Vidio', 'iqiyi' => 'iQIYI', 'wetv' => 'WeTV',
    'hbo' => 'HBO', 'apple' => 'Apple Music', 'loklok' => 'Loklok',
    'discord' => 'Discord', 'nitro' => 'Discord', 'picsart' => 'PicsArt',
    'remini' => 'Remini', 'leonardo' => 'Leonardo', 'zoom' => 'Zoom', 'scribd' => 'Scribd'
];

if(isset($res_api['success']) && $res_api['success'] && !empty($res_api['products'])) {
    foreach($res_api['products'] as $row) {
        $id = (int)$row['id'];
        $current_stock = (int)($row['stock'] ?? 0);
        $status = strtolower($row['status'] ?? 'available');
        $is_ready_item = ($current_stock > 0 && $status === 'available');

        $override = $service_rows[$id] ?? [];
        $price_jual = (float)ark_variant_price([
            'price' => (double)$row['price'],
            'price_reseller' => $override['price_reseller'] ?? null,
            'price_buyer' => $override['price_buyer'] ?? null,
            'price_jual' => $override['price_jual'] ?? 0,
            'order_type' => 'automatic',
        ], $role);

        $api_image = !empty($row['image']) ? $row['image'] : 'logo_kit/masters/arkprem-symbol.svg';

        $name_lower = strtolower($row['name']);
        $brand_name = 'Lainnya';
        
        foreach($brand_keywords as $key => $val) {
            if(strpos($name_lower, $key) !== false) {
                $brand_name = $val;
                break;
            }
        }

        if($brand_name == 'Lainnya') {
            $first_word = explode(' ', $row['name'])[0];
            $brand_name = is_numeric($first_word) ? 'Digital' : ucfirst($first_word);
        }

        if(!isset($library[$brand_name])) {
            $library[$brand_name] = [
                'brand_name' => $brand_name,
                'order_type' => 'automatic',
                'image' => $api_image,
                'min_price' => $price_jual,
                'total_stock' => 0,
                'has_ready_stock' => false,
                'products' => [] 
            ];
        }
        
        if($price_jual > 0 && ($library[$brand_name]['min_price'] == 0 || $price_jual < $library[$brand_name]['min_price'])) { 
            $library[$brand_name]['min_price'] = $price_jual; 
        }

        $library[$brand_name]['total_stock'] += $current_stock;
        if($is_ready_item) {
            $library[$brand_name]['has_ready_stock'] = true;
        }

        $library[$brand_name]['products'][] = [
            'id' => $id,
            'name' => $row['name'],
            'description' => $row['description'] ?? 'Garansi penuh. Proses otomatis 24 Jam.',
            'price_jual' => $price_jual,
            'stock' => $current_stock,
            'status' => $status,
            'is_ready' => $is_ready_item,
            'order_type' => 'automatic'
        ];
    }

    // Urutkan varian per brand (yang ready tampil lebih dulu) dan hitung min_price
    foreach($library as &$brand) {
        usort($brand['products'], function($a, $b) {
            if ($a['is_ready'] !== $b['is_ready']) {
                return $b['is_ready'] <=> $a['is_ready'];
            }
            return $a['price_jual'] <=> $b['price_jual'];
        });

        $ready_prices = array_column(array_filter($brand['products'], fn($p) => $p['is_ready']), 'price_jual');
        if (!empty($ready_prices)) {
            $brand['min_price'] = min($ready_prices);
        } else {
            $all_prices = array_column($brand['products'], 'price_jual');
            $brand['min_price'] = !empty($all_prices) ? min($all_prices) : 0;
        }
    }
    unset($brand);
}

// ============================================================
// 3. KATALOG MANUAL ORDER (dikelola admin, tidak disentuh sinkronisasi Premku)
// ============================================================
foreach (ark_manual_catalog() as $mp) {
    $manual_id = (int)$mp['id'];
    $manual_name = trim((string)$mp['name']);
    if ($manual_name === '') continue;
    $manual_stock = max(0, (int)($mp['stock'] ?? 0));
    $manual_description = trim((string)($mp['description'] ?? ''));
    $manual_images = array_values(array_map(function ($img) { return $img['file_path']; }, $mp['images'] ?? []));
    $manual_cover = $manual_images[0] ?? 'logo_kit/masters/arkprem-symbol.svg';

    $variants = [];
    $min_price = null;
    foreach (($mp['packages'] ?? []) as $pkg) {
        $pkg_name = trim((string)$pkg['name']);
        if ($pkg_name === '') $pkg_name = $manual_name;
        $pkg_price = (float)ark_variant_price([
            'price' => 0,
            'price_reseller' => $pkg['price_reseller'] ?? 0,
            'price_buyer' => $pkg['price_buyer'] ?? 0,
            'price_jual' => 0,
            'order_type' => 'manual',
        ], $role);
        if ($pkg_price <= 0) continue;

        $variants[] = [
            'id' => (int)$pkg['id'],
            'name' => $pkg_name,
            'description' => 'Proses manual via WhatsApp admin.',
            'price_jual' => $pkg_price,
            'stock' => $manual_stock,
            'status' => $manual_stock > 0 ? 'available' : 'unavailable',
            'is_ready' => $manual_stock > 0,
            'order_type' => 'manual',
            'product_name' => $manual_name,
            'package_name' => $pkg_name,
            'product_description' => $manual_description,
            'images' => $manual_images,
        ];
        if ($min_price === null || $pkg_price < $min_price) $min_price = $pkg_price;
    }

    if (empty($variants)) {
        $fallback_price = (float)ark_variant_price([
            'price' => (float)($mp['price_modal'] ?? 0),
            'price_reseller' => $mp['price_reseller'] ?? 0,
            'price_buyer' => $mp['price_buyer'] ?? 0,
            'price_jual' => $mp['price_jual'] ?? 0,
            'order_type' => 'manual',
        ], $role);
        $variants[] = [
            'id' => $manual_id,
            'name' => $manual_name,
            'description' => 'Proses manual via WhatsApp admin.',
            'price_jual' => $fallback_price,
            'stock' => $manual_stock,
            'status' => $manual_stock > 0 ? 'available' : 'unavailable',
            'is_ready' => $manual_stock > 0,
            'order_type' => 'manual',
            'product_name' => $manual_name,
            'package_name' => '',
            'product_description' => $manual_description,
            'images' => $manual_images,
        ];
        $min_price = $fallback_price;
    }

    $library['manual-' . $manual_id] = [
        'brand_name' => $manual_name,
        'order_type' => 'manual',
        'image' => $manual_cover,
        'images' => $manual_images,
        'description' => $manual_description,
        'min_price' => (float)$min_price,
        'total_stock' => $manual_stock,
        'has_ready_stock' => $manual_stock > 0,
        'products' => $variants,
    ];
}

// Urutkan katalog: stok ready dulu, lalu nama layanan
uasort($library, function($a, $b) {
    $readyA = !empty($a['has_ready_stock']) ? 1 : 0;
    $readyB = !empty($b['has_ready_stock']) ? 1 : 0;
    if ($readyA !== $readyB) {
        return $readyB <=> $readyA;
    }
    return strcasecmp($a['brand_name'], $b['brand_name']);
});
?>
<!DOCTYPE html>
<html lang="id" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($web_name) ?> - Instant Digital Goods & Premium Subscriptions</title>
    
    <meta name="description" content="Platform resmi <?= htmlspecialchars($web_name) ?> untuk langganan aplikasi digital premium instan, legal, bergaransi, dan termurah. Proses otomatis 24 jam nonstop!">
    <meta name="keywords" content="beli akun premium, netflix murah, spotify premium, canva pro, youtube premium, akun digital murah, arkprem">
    <meta name="author" content="ArkPrem">
    <meta name="robots" content="index, follow">

    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#121212">

    <!-- Open Graph & Social Cards -->
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= htmlspecialchars($web_name) ?> - Instant Digital Goods Delivery">
    <meta property="og:description" content="Layanan penyedia akun digital legal dan bergaransi penuh. Proses kilat otomatis 24 Jam!">
    <meta property="og:image" content="<?= $og_image ?>">

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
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
                    },
                    colors: {
                        butter: '#FFF4E0',
                        deepTeal: {
                            DEFAULT: '#0E9594',
                            hover: '#0B7B7A',
                            subtle: '#E6F5F5',
                        },
                        poppyCoral: {
                            DEFAULT: '#ED5535',
                            hover: '#D44425',
                            subtle: '#FDF0ED',
                        },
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
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
        
        /* Lightning micro-accent */
        .lightning-divider {
            height: 2px;
            background: linear-gradient(90deg, #0E9594 0%, #ED5535 50%, #0E9594 100%);
        }

        /* Penanda pilihan paket: bulatan terisi saat radio dipilih */
        input[name="sid"]:checked + div .variant-dot {
            background-color: #0E9594;
            border-color: #0E9594;
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <script>
        document.documentElement.classList.add('dark');
        try { localStorage.removeItem('theme'); } catch(e) {}
    </script>

    <!-- Navigation Header -->
    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-2 sm:gap-3">
            
            <!-- Brand Logo -->
            <a href="index.php" class="flex items-center gap-2 shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 md:h-9 w-auto object-contain">
            </a>

            <div class="flex items-center gap-2 sm:gap-3">
                <?php if($is_reseller): ?>
                <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-deepTeal/10 border border-deepTeal/30 text-deepTeal text-[11px] font-bold">
                    <i class="fa-solid fa-store text-[10px]"></i>
                    <?= htmlspecialchars($current_reseller['username']) ?>
                </span>
                <a href="riwayat.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-clock-rotate-left text-xs"></i>
                    <span class="hidden sm:inline">Riwayat</span>
                </a>
                <a href="pricelist.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-tags text-xs"></i>
                    <span class="hidden sm:inline">Pricelist</span>
                </a>
                <a href="logout.php" title="Keluar akun reseller"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-300 border border-red-500/20 text-xs font-bold transition-colors focus:outline-none">
                    <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                    <span class="hidden sm:inline">Logout</span>
                </a>
                <?php else: ?>
                <a href="join.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-poppyCoral hover:bg-poppyCoral-hover text-white text-xs font-bold transition-colors focus:outline-none">
                    <i class="fa-solid fa-store text-xs"></i>
                    <span>Join Reseller</span>
                </a>
                <a href="login.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-right-to-bracket text-xs"></i>
                    <span class="hidden sm:inline">Login Reseller</span>
                    <span class="sm:hidden">Login</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="flex-1 pb-16">
        <!-- Hero Section -->
        <section class="pt-12 md:pt-16 pb-8 text-center px-4 sm:px-6 lg:px-8">
            <div class="max-w-4xl mx-auto">
                <!-- Main Headline -->
                <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight text-white leading-tight mb-4">
                    Aplikasi Premium, <br class="hidden sm:inline">
                    Harga Bersahabat & <span class="text-poppyCoral">Instan</span>.
                </h1>

                <!-- Subtitle -->
                <p class="text-xs sm:text-sm md:text-base text-[#A1A1AA] max-w-3xl mx-auto font-medium leading-relaxed mb-4">
                    Platform penyedia layanan digital terpercaya yang siap menunjang kebutuhan produktivitas kerja maupun hiburan harian Anda dengan biaya yang tetap ramah di kantong. Nikmati kemudahan bertransaksi untuk berbagai pilihan akun premium dengan jaminan keamanan 100%, didukung oleh sistem otomatisasi 24 jam yang memproses serta mengirimkan pesanan Anda secara instan sesaat setelah pembayaran berhasil dengan penawaran harga spesial setiap harinya.
                </p>

                <!-- Status harga aktif -->
                <p class="inline-flex items-center gap-2 px-3 py-1.5 rounded-lg bg-[#1B1B1E] border border-[#34343A] text-[11px] font-bold text-[#C7C7CE]">
                    <i class="fa-solid fa-tag text-deepTeal" aria-hidden="true"></i>
                    Harga aktif:
                    <span class="text-white"><?= $is_reseller ? 'Harga Reseller' : 'Harga Buyer' ?></span>
                    <?php if($is_reseller): ?>
                    <span class="text-[#8B8B93] font-medium">(<?= htmlspecialchars($current_reseller['username']) ?>)</span>
                    <?php endif; ?>
                </p>

                <!-- Dual-Bar: Cari Layanan & Lacak ID Invoice -->
                <div class="mt-6 sm:mt-8 max-w-3xl mx-auto px-2">
                    <div class="bg-[#1E1E20] border border-[#323236] rounded-2xl shadow-xl p-2 sm:p-2.5 flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                        <!-- Sisi Kiri (Lebih Lebar): Input Pencarian Layanan / Produk -->
                        <div class="flex-1 relative flex items-center min-w-0">
                            <span class="absolute left-3.5 text-gray-400 text-xs sm:text-sm pointer-events-none">
                                <i class="fa-solid fa-magnifying-glass"></i>
                            </span>
                            <input type="text" id="liveSearchInput" oninput="handleLiveSearch(this.value)" 
                                   placeholder="Cari layanan (cth: Spotify)..." 
                                   autocomplete="off"
                                   class="w-full h-11 bg-transparent border-0 pl-10 pr-9 text-xs sm:text-sm font-medium placeholder-gray-500 text-white focus:outline-none">
                            <button type="button" id="clearSearchBtn" onclick="clearLiveSearch()" 
                                    class="hidden absolute right-2.5 w-6 h-6 rounded-md bg-[#27272A] hover:bg-[#323236] text-gray-400 hover:text-white transition-colors flex items-center justify-center text-xs" 
                                    title="Reset pencarian">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>

                        <!-- Garis Pemisah: Vertikal di Desktop, Horizontal di Layar Mobile -->
                        <div class="hidden sm:block w-px h-8 bg-[#323236] my-auto mx-1 shrink-0"></div>
                        <div class="sm:hidden w-full h-px bg-[#323236]"></div>

                        <!-- Sisi Kanan: Input Langsung Lacak Pesanan via ID Invoice -->
                        <form action="index.php" method="GET" class="w-full sm:w-auto sm:min-w-[270px] lg:min-w-[300px] flex items-center gap-2 relative pl-1 sm:pl-0">
                            <span class="text-gray-400 text-xs sm:text-sm pointer-events-none pl-2 sm:pl-1">
                                <i class="fa-solid fa-receipt"></i>
                            </span>
                            <input type="text" name="search_invoice" required 
                                   placeholder="Cek ID Invoice..." 
                                   autocomplete="off"
                                   class="w-full h-11 bg-transparent border-0 px-2 text-xs sm:text-sm font-medium placeholder-gray-500 text-white focus:outline-none">
                            <button type="submit" 
                                    class="h-9 px-3.5 rounded-xl bg-white hover:bg-gray-200 text-[#121212] font-bold text-xs shadow-sm transition-all flex items-center gap-1.5 shrink-0 active:scale-95">
                                <span>Cek</span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </section>

        <?php if(!$is_reseller): ?>
        <!-- Ajakan Reseller -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-8">
            <div class="bg-[#1B1B1E] border border-[#34343A] rounded-2xl p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center gap-4 sm:justify-between">
                <div class="flex items-start gap-3">
                    <div class="w-9 h-9 rounded-lg bg-poppyCoral/15 text-poppyCoral flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-store text-sm"></i>
                    </div>
                    <div>
                        <p class="text-sm font-extrabold text-white">Jual akun premium dengan harga modal ArkPrem</p>
                        <p class="text-[11px] text-[#A1A1AA] mt-0.5">Bandingkan harga Buyer dan Reseller, lalu daftar langsung lewat admin.</p>
                    </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <a href="join.php" class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-white hover:bg-gray-100 text-[#121212] text-xs font-bold transition-colors">
                        Lihat Harga Reseller
                    </a>
                    <?php if($join_wa_link): ?>
                    <a href="<?= htmlspecialchars($join_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                       class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-colors">
                        <i class="fa-brands fa-whatsapp text-sm"></i>
                        <span>Daftar</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- Catalog Container -->
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            
            <!-- Category Tabs -->
            <?php
            $count_all = count($library);
            $count_auto = count(array_filter($library, fn($b) => ($b['order_type'] ?? 'automatic') === 'automatic'));
            $count_manual = $count_all - $count_auto;
            ?>
            <div class="flex flex-wrap items-center gap-2 py-3 border-b border-[#323236] mb-5" role="tablist" aria-label="Kategori produk">
                <button type="button" onclick="filterOrder('all')" data-order="all" role="tab" aria-selected="true"
                        class="order-btn active px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-deepTeal text-white">
                    Semua Produk <span class="opacity-70">(<?= $count_all ?>)</span>
                </button>
                <button type="button" onclick="filterOrder('automatic')" data-order="automatic" role="tab" aria-selected="false"
                        class="order-btn px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-[#1E1E20] text-gray-300 border border-[#323236] hover:border-white/40 hover:text-white">
                    Automatic Order <span class="opacity-70">(<?= $count_auto ?>)</span>
                </button>
                <button type="button" onclick="filterOrder('manual')" data-order="manual" role="tab" aria-selected="false"
                        class="order-btn px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-[#1E1E20] text-gray-300 border border-[#323236] hover:border-white/40 hover:text-white">
                    Manual Order <span class="opacity-70">(<?= $count_manual ?>)</span>
                </button>
            </div>

            <!-- Info Alur Order -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5 mb-6">
                <div class="bg-[#1B1B1E] border border-[#34343A] rounded-xl p-4 flex gap-3">
                    <div class="w-9 h-9 rounded-lg bg-deepTeal/15 text-deepTeal flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-bolt text-sm"></i>
                    </div>
                    <div class="min-w-0">
                        <h2 class="text-xs font-extrabold text-white uppercase tracking-wide mb-1">Automatic Order</h2>
                        <p class="text-[11px] text-[#A1A1AA] leading-relaxed">
                            Bisa dibeli langsung kapan saja, 24 jam. Setelah pembayaran QRIS terverifikasi, detail akun
                            otomatis tampil di halaman invoice.
                        </p>
                    </div>
                </div>
                <div class="bg-[#1B1B1E] border border-[#34343A] rounded-xl p-4 flex gap-3">
                    <div class="w-9 h-9 rounded-lg bg-poppyCoral/15 text-poppyCoral flex items-center justify-center shrink-0">
                        <i class="fa-brands fa-whatsapp text-base"></i>
                    </div>
                    <div class="min-w-0">
                        <h2 class="text-xs font-extrabold text-white uppercase tracking-wide mb-1">Manual Order</h2>
                        <p class="text-[11px] text-[#A1A1AA] leading-relaxed">
                            Dipesan dengan mengarahkan kamu langsung ke WhatsApp Admin. Produk, paket, dan harga
                            otomatis tercantum di pesan.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Product Grid -->
            <div id="productGrid" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-3.5 md:gap-4">
                <?php foreach($library as $key => $brand):
                    $is_ready = !empty($brand['has_ready_stock']);
                    $is_manual = ($brand['order_type'] ?? 'automatic') === 'manual';
                    $jsonItems = htmlspecialchars(json_encode($brand['products']), ENT_QUOTES, 'UTF-8');
                    $variantNames = implode(' ', array_column($brand['products'], 'name'));
                    $searchKeywords = htmlspecialchars(strtolower($brand['brand_name'] . ' ' . $variantNames), ENT_QUOTES, 'UTF-8');
                    $card_class = 'card-item group block text-left h-full w-full';
                    if (!$is_ready) $card_class .= ' opacity-60 cursor-not-allowed';
                ?>
                <?php if($is_ready): ?>
                <a href="#productModal" onclick="openProductModal('<?= htmlspecialchars($brand['brand_name'], ENT_QUOTES) ?>', '<?= htmlspecialchars($brand['image'], ENT_QUOTES) ?>', <?= $jsonItems ?>); return false;"
                   class="<?= $card_class ?>"
                   aria-haspopup="dialog"
                   data-order="<?= $is_manual ? 'manual' : 'automatic' ?>"
                   data-name="<?= htmlspecialchars(strtolower($brand['brand_name']), ENT_QUOTES, 'UTF-8') ?>"
                   data-keywords="<?= $searchKeywords ?>">
                <?php else: ?>
                <div class="<?= $card_class ?>"
                     aria-disabled="true"
                     data-order="<?= $is_manual ? 'manual' : 'automatic' ?>"
                     data-name="<?= htmlspecialchars(strtolower($brand['brand_name']), ENT_QUOTES, 'UTF-8') ?>"
                     data-keywords="<?= $searchKeywords ?>">
                <?php endif; ?>
                    <div class="bg-darkSlate-card border border-[#34343A] rounded-2xl overflow-hidden <?= $is_ready ? 'group-hover:border-deepTeal/70' : '' ?> transition-colors duration-150 flex flex-col h-full">
                        
                        <!-- Thumbnail Area -->
                        <div class="py-5 sm:py-6 px-4 flex items-center justify-center relative bg-[#151517] border-b border-[#34343A]">
                            <img src="<?= htmlspecialchars($brand['image']) ?>" alt="<?= htmlspecialchars($brand['brand_name']) ?>" width="96" height="96" loading="lazy"
                                 class="w-20 h-20 sm:w-24 sm:h-24 rounded-2xl <?= $is_manual ? 'object-contain bg-[#121212]' : 'object-cover' ?> <?= $is_ready ? 'group-hover:scale-105' : 'grayscale-[35%]' ?> transition-transform duration-200">
                            
                            <!-- Stock Status -->
                            <?php if($is_ready): ?>
                            <span class="absolute top-2.5 left-2.5 px-2 py-0.5 rounded-md text-[9px] font-bold bg-emerald-500/10 text-emerald-300 border border-emerald-500/30">
                                Ready
                            </span>
                            <?php else: ?>
                            <span class="absolute top-2.5 left-2.5 px-2 py-0.5 rounded-md text-[9px] font-bold bg-red-500/10 text-red-300 border border-red-500/30">
                                Stok Habis
                            </span>
                            <?php endif; ?>

                            <?php if($is_manual): ?>
                            <span class="absolute top-2.5 right-2.5 px-2 py-0.5 rounded-md text-[9px] font-bold bg-poppyCoral/15 text-poppyCoral border border-poppyCoral/30">
                                Manual
                            </span>
                            <?php else: ?>
                            <span class="absolute top-2.5 right-2.5 px-2 py-0.5 rounded-md text-[9px] font-bold bg-[#27272A] text-gray-300 border border-[#34343A]">
                                <?= count($brand['products']) ?> Paket
                            </span>
                            <?php endif; ?>
                        </div>
                        
                        <!-- Details Area -->
                        <div class="p-3.5 sm:p-4 flex-1 flex flex-col justify-between">
                            <div class="mb-2.5">
                                <h3 class="font-bold text-xs sm:text-sm text-white truncate" title="<?= htmlspecialchars($brand['brand_name']) ?>">
                                    <?= htmlspecialchars($brand['brand_name']) ?>
                                </h3>
                                <?php if($is_manual && trim((string)($brand['description'] ?? '')) !== ''): ?>
                                <p class="text-[10px] text-[#A1A1AA] mt-0.5 leading-snug truncate" title="<?= htmlspecialchars($brand['description']) ?>">
                                    <?= htmlspecialchars($brand['description']) ?>
                                </p>
                                <?php else: ?>
                                <div class="text-[10px] text-[#A1A1AA] mt-0.5 font-medium">
                                    <?= $is_manual ? 'Order via WhatsApp' : ($is_ready ? 'Mulai dari' : 'Harga mulai') ?>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <div class="flex items-center justify-between gap-1 pt-2 border-t border-[#34343A]">
                                <span class="text-xs sm:text-sm font-extrabold <?= $is_ready ? 'text-white' : 'text-gray-500' ?> font-mono">
                                    Rp <?= number_format($brand['min_price'], 0, ',', '.') ?>
                                </span>
                                <?php if($is_ready): ?>
                                <span class="h-7 px-2.5 rounded-lg bg-white/10 text-white group-hover:bg-deepTeal group-hover:text-white transition-colors flex items-center gap-1 text-[11px] font-bold">
                                    <span><?= $is_manual ? 'Order' : 'Beli' ?></span>
                                    <?php if($is_manual): ?>
                                    <i class="fa-brands fa-whatsapp text-[11px]"></i>
                                    <?php else: ?>
                                    <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                    <?php endif; ?>
                                </span>
                                <?php else: ?>
                                <span class="h-7 px-2 rounded-lg bg-[#27272A] text-gray-400 border border-[#34343A] text-[10px] font-bold flex items-center gap-1">
                                    <i class="fa-solid fa-ban text-[9px]"></i>
                                    <span>Kosong</span>
                                </span>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                <?php if($is_manual && $is_ready): ?>
                </a>
                <?php elseif($is_ready): ?>
                </a>
                <?php else: ?>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <!-- Search Empty State -->
            <div id="searchEmptyState" class="hidden py-16 text-center max-w-md mx-auto">
                <div class="w-14 h-14 rounded-2xl bg-poppyCoral/10 text-poppyCoral flex items-center justify-center mx-auto mb-3.5 text-xl">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </div>
                <h3 class="text-base sm:text-lg font-bold text-charcoal dark:text-white mb-1">Layanan Tidak Ditemukan</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-5 leading-relaxed">
                    Tidak ada layanan atau aplikasi yang cocok dengan kata kunci tersebut. Coba kata kunci lain atau reset filter pencarian.
                </p>
                <button type="button" onclick="clearLiveSearch()" 
                        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-all shadow-sm">
                    <i class="fa-solid fa-rotate-left"></i>
                    <span>Reset Pencarian</span>
                </button>
            </div>
        </div>
    </main>

    <?php if(!$is_reseller && empty($_COOKIE['arkprem_mode'])): ?>
    <!-- Gerbang Pilihan Role -->
    <div id="roleGate" class="fixed inset-0 z-[60]" role="dialog" aria-modal="true" aria-labelledby="roleGateTitle">
        <div class="fixed inset-0 bg-black/75" data-gate-close="buyer"></div>
        <div class="fixed inset-0 flex items-center justify-center p-4 overflow-y-auto">
            <div class="bg-[#1B1B1E] border border-[#34343A] rounded-2xl w-full max-w-lg p-6 sm:p-7 my-8">
                <div class="flex items-start justify-between gap-3 mb-5">
                    <div>
                        <h2 id="roleGateTitle" class="text-lg sm:text-xl font-extrabold text-white leading-tight">Mau masuk sebagai apa?</h2>
                        <p class="text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">Harga dan tampilan katalog menyesuaikan pilihanmu. Bisa diganti kapan saja.</p>
                    </div>
                    <button type="button" onclick="dismissRoleGate()" aria-label="Tutup pilihan role"
                            class="w-8 h-8 rounded-lg bg-[#27272A] hover:bg-[#323236] text-gray-300 flex items-center justify-center shrink-0">
                        <i class="fa-solid fa-xmark text-sm"></i>
                    </button>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button type="button" onclick="dismissRoleGate()"
                            class="text-left p-4 rounded-xl bg-[#151517] border border-[#34343A] hover:border-deepTeal focus:outline-none focus-visible:ring-2 focus-visible:ring-deepTeal transition-colors">
                        <span class="w-9 h-9 rounded-lg bg-deepTeal/15 text-deepTeal flex items-center justify-center mb-3">
                            <i class="fa-solid fa-bag-shopping text-sm"></i>
                        </span>
                        <span class="block text-sm font-extrabold text-white">Masuk sebagai Buyer</span>
                        <span class="block text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">Langsung belanja tanpa login. Harga Buyer tampil di katalog.</span>
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-deepTeal mt-3">
                            Lanjut ke katalog <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </span>
                    </button>

                    <a href="login.php"
                       class="text-left p-4 rounded-xl bg-[#151517] border border-[#34343A] hover:border-poppyCoral focus:outline-none focus-visible:ring-2 focus-visible:ring-poppyCoral transition-colors block">
                        <span class="w-9 h-9 rounded-lg bg-poppyCoral/15 text-poppyCoral flex items-center justify-center mb-3">
                            <i class="fa-solid fa-store text-sm"></i>
                        </span>
                        <span class="block text-sm font-extrabold text-white">Masuk sebagai Reseller</span>
                        <span class="block text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">Login pakai username dan password untuk harga modal.</span>
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-poppyCoral mt-3">
                            Buka login <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </span>
                    </a>
                </div>

                <p class="text-[10px] text-[#8B8B93] mt-5 leading-relaxed">
                    Belum punya akun reseller? <a href="join.php" class="text-white underline hover:no-underline">Daftar lewat admin</a>.
                </p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Invoice Tracking Modal -->
    <div id="trackModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-black/60 backdrop-blur-sm transition-opacity" id="trackModalBackdrop" onclick="closeTrackModal()"></div>
        <div class="fixed inset-0 flex items-center justify-center p-4">
            <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl w-full max-w-md shadow-2xl overflow-hidden transition-all" id="trackModalPanel">
                <!-- Header -->
                <div class="p-4 border-b border-deepTeal/15 dark:border-darkSlate-border flex items-center justify-between bg-butter/60 dark:bg-darkSlate-card">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-deepTeal/10 text-deepTeal dark:bg-white/10 dark:text-white flex items-center justify-center text-sm">
                            <i class="fa-solid fa-receipt"></i>
                        </div>
                        <div>
                            <h2 class="text-sm sm:text-base font-bold text-charcoal dark:text-white leading-tight">Lacak Status Pesanan</h2>
                            <span class="text-[10px] text-gray-500 dark:text-[#A1A1AA]">Cek status pembayaran & data akun</span>
                        </div>
                    </div>
                    <button type="button" onclick="closeTrackModal()" class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-white/10 text-gray-500 dark:text-gray-300 flex items-center justify-center transition-colors">
                        <i class="fa-solid fa-xmark text-sm"></i>
                    </button>
                </div>
                <!-- Body -->
                <div class="p-5">
                    <form action="" method="GET">
                        <label class="block text-xs font-bold text-charcoal dark:text-white mb-2">
                            Order ID atau Nomor WhatsApp
                        </label>
                        <div class="relative mb-4">
                            <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs">
                                <i class="fa-solid fa-magnifying-glass"></i>
                            </span>
                            <input type="text" name="search_invoice" required 
                                   placeholder="Contoh: TRX-123456789 atau 0812xxxx" 
                                   class="w-full h-11 bg-gray-50 dark:bg-darkSlate-canvas border border-deepTeal/20 dark:border-darkSlate-border rounded-xl pl-9 pr-3.5 text-xs sm:text-sm font-medium text-charcoal dark:text-white placeholder-gray-400 focus:outline-none focus:border-deepTeal focus:ring-1 focus:ring-deepTeal transition-all shadow-sm">
                        </div>
                        <button type="submit" 
                                class="w-full h-11 rounded-xl bg-deepTeal hover:bg-deepTeal-hover dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] active:scale-[0.99] text-xs sm:text-sm font-bold shadow-md transition-all flex items-center justify-center gap-2">
                            <i class="fa-solid fa-magnifying-glass text-xs"></i>
                            <span>Cari Pesanan</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Product Selection Modal -->
    <div id="productModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-black/60 backdrop-blur-sm transition-opacity" id="modalBackdrop" onclick="closeModal()"></div>
        <div class="fixed inset-0 flex items-center justify-center p-3 sm:p-4">
            <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl w-full max-w-lg shadow-2xl flex flex-col max-h-[90vh] overflow-hidden transition-all" id="modalPanel">
                
                <!-- Modal Header -->
                <div class="p-4 sm:p-5 border-b border-deepTeal/15 dark:border-darkSlate-border flex items-center justify-between bg-butter/60 dark:bg-darkSlate-card">
                    <div class="flex items-center gap-3.5">
                        <div class="w-14 h-14 sm:w-16 sm:h-16 rounded-2xl overflow-hidden shadow-sm shrink-0">
                            <img id="modalImg" src="" alt="Brand Icon" class="w-full h-full object-cover">
                        </div>
                        <div class="min-w-0">
                            <h2 id="modalTitle" class="text-base sm:text-lg font-bold text-charcoal dark:text-white leading-tight">Brand Name</h2>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <span id="modalTypeBadge" class="px-2 py-0.5 rounded-md text-[9px] font-bold border border-emerald-500/30 bg-emerald-500/10 text-emerald-300">Automatic</span>
                                <div class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-deepTeal dark:text-[#A1A1AA]">
                                    <i id="modalSubtitleIcon" class="fa-solid fa-bolt text-poppyCoral dark:text-white"></i>
                                    <span id="modalSubtitleText">Pengiriman Otomatis Real-Time</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <button type="button" onclick="closeModal()" class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-white/10 text-gray-500 dark:text-gray-300 flex items-center justify-center transition-colors">
                        <i class="fa-solid fa-xmark text-sm"></i>
                    </button>
                </div>

                <!-- Modal Body (Form) -->
                <div class="p-5 sm:p-6 overflow-y-auto no-scrollbar flex-1">
                    <form id="buyForm" action="buy.php" method="POST">

                        <!-- Galeri produk manual -->
                        <div id="manualGallery" class="hidden mb-5">
                            <div class="relative rounded-xl overflow-hidden border border-[#34343A] bg-[#151517]">
                                <img id="galleryMain" src="" alt="Pratinjau produk" width="640" height="360" onclick="openLightbox()"
                                     tabindex="0" role="button" aria-label="Perbesar foto produk"
                                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openLightbox();}"
                                     class="w-full h-52 sm:h-64 object-contain cursor-zoom-in">
                                <button type="button" id="galleryPrev" onclick="galleryStep(-1)" aria-label="Foto sebelumnya"
                                        class="hidden absolute left-2 top-1/2 -translate-y-1/2 w-8 h-8 rounded-lg bg-black/60 hover:bg-black/80 text-white flex items-center justify-center">
                                    <i class="fa-solid fa-chevron-left text-xs"></i>
                                </button>
                                <button type="button" id="galleryNext" onclick="galleryStep(1)" aria-label="Foto berikutnya"
                                        class="hidden absolute right-2 top-1/2 -translate-y-1/2 w-8 h-8 rounded-lg bg-black/60 hover:bg-black/80 text-white flex items-center justify-center">
                                    <i class="fa-solid fa-chevron-right text-xs"></i>
                                </button>
                                <span id="galleryCounter" class="hidden absolute bottom-2 right-2 px-2 py-0.5 rounded-md bg-black/70 text-white text-[10px] font-bold">1 / 1</span>
                            </div>
                            <p id="manualDescription" class="hidden text-[11px] text-[#A1A1AA] leading-relaxed mt-3 whitespace-pre-line"></p>
                        </div>
                        
                        <!-- 1. Variant Radio List -->
                        <div class="mb-5">
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2.5">
                                Pilih Paket Langganan
                            </label>
                            <div class="space-y-2.5" id="variantContainer"></div>
                        </div>

                        <!-- 2. Kupon Promo -->
                        <div class="mb-5">
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2">
                                Kupon Promo (Opsional)
                            </label>
                            <div class="flex items-center gap-2.5">
                                <div class="relative flex-1">
                                    <input type="text" id="couponInput" name="coupon_code" placeholder="Ketik kode kupon..." 
                                           class="w-full h-11 bg-gray-50 dark:bg-darkSlate-canvas border border-deepTeal/20 dark:border-darkSlate-border rounded-xl px-3.5 text-xs font-semibold uppercase text-charcoal dark:text-white placeholder-gray-400 focus:outline-none focus:border-deepTeal focus:ring-1 focus:ring-deepTeal transition-all shadow-sm">
                                </div>
                                <button type="button" onclick="applyCoupon()" 
                                        class="h-11 px-5 rounded-xl bg-deepTeal hover:bg-deepTeal-hover active:scale-[0.98] text-white text-xs font-bold transition-all shadow-sm flex items-center justify-center shrink-0">
                                    Terapkan
                                </button>
                            </div>
                        </div>

                        <!-- 3. Quantity & WhatsApp Box (16px-20px separated) -->
                        <div class="bg-butter/50 dark:bg-darkSlate-canvas/80 border border-deepTeal/15 dark:border-darkSlate-border rounded-2xl p-4 sm:p-5 mb-6 space-y-4 shadow-sm">
                            
                            <!-- Row: Jumlah Pesanan -->
                            <div id="qtyRow" class="flex items-center justify-between pb-3.5 border-b border-deepTeal/10 dark:border-darkSlate-border">
                                <div>
                                    <span class="block text-xs font-bold text-charcoal dark:text-white">Jumlah Pesanan</span>
                                    <span class="text-[11px] font-medium text-gray-500 dark:text-gray-400 mt-0.5" id="stockLabel">Stok Tersedia: -</span>
                                </div>
                                <div class="flex items-center gap-1.5 bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-xl p-1 shadow-sm">
                                    <button type="button" onclick="updateQty(-1)" class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-gray-700 text-charcoal dark:text-white font-bold text-sm flex items-center justify-center transition-colors focus:outline-none">-</button>
                                    <input type="number" name="qty" id="qtyInput" value="1" min="1" readonly class="w-9 text-center font-bold text-xs sm:text-sm bg-transparent outline-none">
                                    <button type="button" onclick="updateQty(1)" class="w-8 h-8 rounded-lg bg-deepTeal hover:bg-deepTeal-hover text-white font-bold text-sm flex items-center justify-center transition-colors focus:outline-none">+</button>
                                </div>
                            </div>

                            <!-- Row: Nomor WhatsApp -->
                            <div id="waRow">
                                <label class="block text-xs font-bold text-charcoal dark:text-white mb-2">
                                    Nomor WhatsApp
                                </label>
                                <div class="relative">
                                    <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-xs font-bold text-gray-400 dark:text-gray-500 select-none">+62</span>
                                    <input type="number" name="wa" required placeholder="8123456789" 
                                           class="w-full h-11 bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-xl pl-12 pr-3.5 text-xs sm:text-sm font-medium text-charcoal dark:text-white placeholder-gray-400 focus:outline-none focus:border-deepTeal focus:ring-1 focus:ring-deepTeal transition-all shadow-sm">
                                </div>
                            </div>

                        </div>

                        <!-- 4. Total & Submit (Border-t and clean spacing) -->
                        <div class="pt-4 border-t border-deepTeal/15 dark:border-darkSlate-border flex items-center justify-between gap-4">
                            <div>
                                <div class="text-[10px] font-bold text-gray-500 dark:text-[#A1A1AA] uppercase tracking-wider">Total Pembayaran</div>
                                <div class="text-lg sm:text-2xl font-extrabold text-poppyCoral dark:text-white tracking-tight font-mono" id="totalPrice">Rp 0</div>
                            </div>
                            <button type="submit" id="btnBeli" disabled 
                                    class="h-11 px-4 sm:px-6 rounded-xl bg-poppyCoral hover:bg-poppyCoral-hover dark:bg-white dark:hover:bg-gray-100 dark:text-[#121212] disabled:opacity-40 disabled:cursor-not-allowed text-white text-[11px] sm:text-sm font-bold shadow-md hover:shadow-lg active:scale-[0.99] transition-all flex items-center gap-2 whitespace-nowrap">
                                <span>Beli Sekarang</span>
                                <i class="fa-solid fa-arrow-right text-xs"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Lightbox Pratinjau Foto -->
    <div id="imageLightbox" class="fixed inset-0 z-[70] hidden" role="dialog" aria-modal="true" aria-label="Pratinjau foto produk">
        <div class="absolute inset-0 bg-black/90" onclick="closeLightbox()"></div>
        <div class="relative h-full flex items-center justify-center p-4">
            <img id="lightboxImg" src="" alt="Pratinjau foto produk" class="max-h-[85vh] max-w-[92vw] object-contain rounded-xl">
            <button type="button" onclick="closeLightbox()" aria-label="Tutup pratinjau"
                    class="absolute top-4 right-4 w-10 h-10 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center">
                <i class="fa-solid fa-xmark"></i>
            </button>
            <button type="button" id="lightboxPrev" onclick="lightboxStep(-1)" aria-label="Foto sebelumnya"
                    class="hidden absolute left-3 sm:left-6 top-1/2 -translate-y-1/2 w-10 h-10 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center">
                <i class="fa-solid fa-chevron-left"></i>
            </button>
            <button type="button" id="lightboxNext" onclick="lightboxStep(1)" aria-label="Foto berikutnya"
                    class="hidden absolute right-3 sm:right-6 top-1/2 -translate-y-1/2 w-10 h-10 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center">
                <i class="fa-solid fa-chevron-right"></i>
            </button>
            <span id="lightboxCounter" class="hidden absolute bottom-5 left-1/2 -translate-x-1/2 px-3 py-1 rounded-lg bg-black/70 text-white text-xs font-bold">1 / 1</span>
        </div>
    </div>

    <!-- Modal Cara Order -->
    <div id="modalCaraOrder" class="fixed inset-0 z-50 hidden bg-black/60 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
        <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl max-w-2xl w-full shadow-2xl overflow-hidden my-6 max-h-[90vh] flex flex-col transition-colors">
            <!-- Modal Header -->
            <div class="px-5 py-4 border-b border-gray-100 dark:border-darkSlate-border flex items-center justify-between bg-warmCream/30 dark:bg-darkSlate-card">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-deepTeal/10 dark:bg-deepTeal/20 text-deepTeal flex items-center justify-center font-bold">
                        <i class="fa-solid fa-cart-shopping"></i>
                    </div>
                    <div>
                        <h3 class="font-extrabold text-charcoal dark:text-white text-base">Cara Order Cepat</h3>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">100% otomatis lewat 4 langkah singkat & akun langsung dikirim</p>
                    </div>
                </div>
                <button type="button" onclick="closeInfoModal('order')" class="w-8 h-8 rounded-lg text-gray-400 hover:text-charcoal dark:hover:text-white hover:bg-gray-100 dark:hover:bg-darkSlate-border flex items-center justify-center transition-colors">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Modal Body -->
            <div class="p-5 sm:p-6 overflow-y-auto space-y-6 text-xs text-charcoal dark:text-gray-300">
                <!-- 4 Langkah -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                        <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">1</div>
                        <div>
                            <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Pilih Produk</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Cari layanan yang diinginkan di halaman utama, lalu klik kartu produk untuk mengecek detail dan pilihan paket harga.</p>
                        </div>
                    </div>

                    <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                        <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">2</div>
                        <div>
                            <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Input No. WhatsApp</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Ketik nomor WhatsApp yang aktif sebagai kontak pembeli. Detail akun beserta invoice akan langsung muncul di halaman invoice setelah pembayaran selesai, dan jika ada kendala info akun silakan chat admin dengan sopan.</p>
                        </div>
                    </div>

                    <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                        <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">3</div>
                        <div>
                            <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Bayar via QRIS</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Pindai kode QRIS yang muncul di layar memakai aplikasi E-Wallet atau Mobile Banking.</p>
                        </div>
                    </div>

                    <div class="p-3.5 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A] flex gap-3">
                        <div class="w-7 h-7 rounded-lg bg-deepTeal text-white font-bold text-xs flex items-center justify-center shrink-0">4</div>
                        <div>
                            <div class="font-bold text-charcoal dark:text-white text-xs mb-1">Terima Akun</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA] leading-relaxed">Tunggu sekitar 1 sampai 10 detik hingga sistem memverifikasi pembayaran otomatis dan menampilkan rincian akun langsung di halaman invoice.</p>
                        </div>
                    </div>
                </div>

                <!-- Bagian Pertanyaan Umum (FAQ) -->
                <div class="pt-2 border-t border-gray-100 dark:border-darkSlate-border">
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-3 flex items-center gap-2">
                        <i class="fa-solid fa-circle-question text-deepTeal"></i>
                        Pertanyaan Umum
                    </h4>
                    <div class="space-y-3">
                        <div class="p-3 rounded-xl bg-warmCream/20 dark:bg-[#27272A] border border-warmCream dark:border-[#323236]">
                            <div class="font-bold text-charcoal dark:text-white mb-1">Berapa lama proses verifikasi pembayaran?</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Verifikasi berjalan instan secara otomatis melalui QRIS dalam waktu sekitar 1 sampai 10 detik setelah Anda menyelesaikan pembayaran.</p>
                        </div>
                        <div class="p-3 rounded-xl bg-warmCream/20 dark:bg-[#27272A] border border-warmCream dark:border-[#323236]">
                            <div class="font-bold text-charcoal dark:text-white mb-1">Bagaimana jika pembayaran gagal atau salah nominal transfer?</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Segera hubungi Customer Service kami via WhatsApp dengan melampirkan bukti transfer dan invoice untuk pengecekan manual.</p>
                        </div>
                        <div class="p-3 rounded-xl bg-warmCream/20 dark:bg-[#27272A] border border-warmCream dark:border-[#323236]">
                            <div class="font-bold text-charcoal dark:text-white mb-1">Apa fungsi kode unik pada total pembayaran?</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Kode unik berfungsi mempercepat pencocokan otomatis transaksi di sistem perbankan. Pastikan transfer sesuai hingga 3 digit terakhir.</p>
                        </div>
                        <div class="p-3 rounded-xl bg-warmCream/20 dark:bg-[#27272A] border border-warmCream dark:border-[#323236]">
                            <div class="font-bold text-charcoal dark:text-white mb-1">Bagaimana cara menggunakan kode voucher atau kupon promo?</div>
                            <p class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Masukkan kode voucher pada kolom kupon promo saat memilih produk, lalu klik tombol 'Terapkan' untuk mendapatkan potongan harga.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal Footer Action -->
            <div class="px-5 py-4 border-t border-gray-100 dark:border-darkSlate-border flex items-center justify-between bg-warmCream/20 dark:bg-darkSlate-card">
                <span class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Siap mencoba layanan kami?</span>
                <button type="button" onclick="scrollToCatalog()" class="px-4 py-2 rounded-xl bg-poppyCoral hover:bg-poppyCoral-hover dark:bg-white dark:hover:bg-gray-100 dark:text-[#121212] text-white text-xs font-bold shadow-md transition-all flex items-center gap-2">
                    <span>Mulai Belanja Sekarang</span>
                    <i class="fa-solid fa-arrow-right text-xs"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- Modal Klaim Garansi -->
    <div id="modalKlaimGaransi" class="fixed inset-0 z-50 hidden bg-black/60 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
        <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl max-w-2xl w-full shadow-2xl overflow-hidden my-6 max-h-[90vh] flex flex-col transition-colors">
            <!-- Modal Header -->
            <div class="px-5 py-4 border-b border-gray-100 dark:border-darkSlate-border flex items-center justify-between bg-warmCream/30 dark:bg-darkSlate-card">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-deepTeal/10 dark:bg-deepTeal/20 text-deepTeal flex items-center justify-center font-bold">
                        <i class="fa-solid fa-shield-halved"></i>
                    </div>
                    <div>
                        <h3 class="font-extrabold text-charcoal dark:text-white text-base">Kebijakan Garansi & Klaim</h3>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">Jaminan perlindungan purna jual untuk kenyamanan transaksi Anda</p>
                    </div>
                </div>
                <button type="button" onclick="closeInfoModal('warranty')" class="w-8 h-8 rounded-lg text-gray-400 hover:text-charcoal dark:hover:text-white hover:bg-gray-100 dark:hover:bg-darkSlate-border flex items-center justify-center transition-colors">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Modal Body -->
            <div class="p-5 sm:p-6 overflow-y-auto space-y-6 text-xs text-charcoal dark:text-gray-300">
                <!-- Tabel Masa Garansi Produk -->
                <div>
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-2.5 flex items-center gap-2">
                        <i class="fa-solid fa-table-list text-deepTeal"></i>
                        Daftar Masa Garansi Produk
                    </h4>
                    <div class="overflow-hidden border border-deepTeal/15 dark:border-[#323236] rounded-xl">
                        <table class="w-full text-left text-[11px]">
                            <thead class="bg-gray-50 dark:bg-[#27272A] border-b border-deepTeal/15 dark:border-[#323236] font-bold text-charcoal dark:text-[#E4E4E7]">
                                <tr>
                                    <th class="py-2.5 px-3">Nama Produk / Layanan</th>
                                    <th class="py-2.5 px-3 text-right">Durasi Garansi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-[#323236]">
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">CapCut Pro 1 Bulan</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">30 Hari</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">CapCut Pro Mingguan / Lainnya</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">7 Hari</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Alight Motion</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">3 Bulan</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Viu</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">3 Bulan</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Canva Pro / Edu</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">3 Bulan</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Spotify</td>
                                    <td class="py-2 px-3 text-right font-bold text-poppyCoral dark:text-white">Backfree (1x Penggantian)</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Prime Video</td>
                                    <td class="py-2 px-3 text-right font-bold text-poppyCoral dark:text-white">Backfree (1x Penggantian)</td>
                                </tr>
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-[#27272A]/50">
                                    <td class="py-2 px-3 font-medium dark:text-[#D4D4D8]">Lainnya</td>
                                    <td class="py-2 px-3 text-right font-bold text-deepTeal dark:text-white">7 Hari</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Kotak Penjelasan Backfree -->
                <div class="p-3.5 rounded-xl bg-warmCream/40 dark:bg-[#27272A] border border-warmCream dark:border-[#323236] text-[11px] leading-relaxed dark:text-[#D4D4D8]">
                    <strong class="text-charcoal dark:text-white">Arti Garansi Backfree:</strong> Garansi Backfree memberikan perlindungan perbaikan atau pergantian akun sebanyak 1 kali jika terjadi kendala pada masa aktif produk terkait.
                </div>

                <!-- 5 Aturan Klaim Garansi -->
                <div>
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-2 flex items-center gap-2">
                        <i class="fa-solid fa-list-check text-deepTeal"></i>
                        Syarat & Ketentuan Klaim Garansi
                    </h4>
                    <ul class="space-y-1.5 text-[11px] text-gray-600 dark:text-[#A1A1AA] list-disc list-inside">
                        <li>Garansi hanya berlaku untuk kendala dari pihak penyedia (seperti akun turun ke free/tier basic sebelum waktunya).</li>
                        <li>Garansi hangus apabila pembeli melanggar aturan penggunaan (mengubah email/kata sandi tanpa izin, multi-device melebihi batas, sharing ilegal).</li>
                        <li>Wajib menyertakan bukti kendala berupa screenshot layar atau video saat mengajukan komplain.</li>
                        <li>Proses klaim garansi ditangani maksimal 1x24 jam pada jam operasional layanan.</li>
                        <li>Bentuk garansi berupa perbaikan akun atau pergantian akun baru sesuai ketersediaan stok; tidak berlaku pengembalian uang tunai jika akun pengganti tersedia.</li>
                    </ul>
                </div>

                <!-- 4 Alur Pengajuan Komplain -->
                <div>
                    <h4 class="font-bold text-charcoal dark:text-white text-xs uppercase tracking-wider mb-2 flex items-center gap-2">
                        <i class="fa-solid fa-headset text-deepTeal"></i>
                        Alur Pengajuan Komplain
                    </h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[11px]">
                        <div class="p-2.5 rounded-lg border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                            <strong class="text-charcoal dark:text-white">1. Hubungi Admin:</strong> <span class="text-gray-600 dark:text-[#A1A1AA]">Kirim pesan ke WhatsApp CS kami.</span>
                        </div>
                        <div class="p-2.5 rounded-lg border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                            <strong class="text-charcoal dark:text-white">2. Data Transaksi:</strong> <span class="text-gray-600 dark:text-[#A1A1AA]">Lampirkan Invoice dan nomor WhatsApp order.</span>
                        </div>
                        <div class="p-2.5 rounded-lg border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                            <strong class="text-charcoal dark:text-white">3. Bukti Kendala:</strong> <span class="text-gray-600 dark:text-[#A1A1AA]">Jelaskan detail kendala beserta screenshot pendukung.</span>
                        </div>
                        <div class="p-2.5 rounded-lg border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                            <strong class="text-charcoal dark:text-white">4. Solusi:</strong> <span class="text-gray-600 dark:text-[#A1A1AA]">Tunggu verifikasi admin untuk perbaikan atau pergantian akun.</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal Footer Action -->
            <div class="px-5 py-4 border-t border-gray-100 dark:border-darkSlate-border flex items-center justify-between bg-warmCream/20 dark:bg-darkSlate-card">
                <span class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Mengalami kendala akun?</span>
                <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link ?: $nomor_admin) ?>" target="_blank" rel="noopener noreferrer"
                   class="px-4 py-2 rounded-xl bg-deepTeal hover:bg-deepTeal-hover dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] text-xs font-bold shadow-md transition-all flex items-center gap-2">
                    <i class="fa-brands fa-whatsapp text-sm"></i>
                    <span>Hubungi Admin</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Modal Syarat & Ketentuan -->
    <div id="modalSyaratKetentuan" class="fixed inset-0 z-50 hidden bg-black/60 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
        <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl max-w-2xl w-full shadow-2xl overflow-hidden my-6 max-h-[90vh] flex flex-col transition-colors">
            <!-- Modal Header -->
            <div class="px-5 py-4 border-b border-gray-100 dark:border-darkSlate-border flex items-center justify-between bg-warmCream/30 dark:bg-darkSlate-card">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-deepTeal/10 dark:bg-deepTeal/20 text-deepTeal flex items-center justify-center font-bold">
                        <i class="fa-solid fa-file-contract"></i>
                    </div>
                    <div>
                        <h3 class="font-extrabold text-charcoal dark:text-white text-base">Syarat & Ketentuan Layanan</h3>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">Ketentuan transaksi dan penggunaan layanan di ArkPrem (Terakhir diperbarui: 2026)</p>
                    </div>
                </div>
                <button type="button" onclick="closeInfoModal('terms')" class="w-8 h-8 rounded-lg text-gray-400 hover:text-charcoal dark:hover:text-white hover:bg-gray-100 dark:hover:bg-darkSlate-border flex items-center justify-center transition-colors">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Modal Body -->
            <div class="p-5 sm:p-6 overflow-y-auto space-y-4 text-xs text-charcoal dark:text-gray-300">
                <p class="text-[11px] text-gray-500 dark:text-gray-400 leading-relaxed">
                    Selamat datang di ArkPrem. Mohon luangkan waktu sejenak untuk membaca syarat dan ketentuan berikut dengan teliti sebelum melakukan pembelian produk digital di platform kami. Dengan bertransaksi, Anda dianggap telah menyetujui seluruh aturan yang berlaku.
                </p>

                <!-- 5 Poin Utama -->
                <div class="space-y-3 text-[11px]">
                    <div class="p-3 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                        <strong class="text-charcoal dark:text-white block mb-1">1. Penerimaan Syarat</strong>
                        <p class="text-gray-600 dark:text-[#D4D4D8]">Dengan mengakses atau melakukan pembelian di situs ini, pengguna menyetujui dan tunduk pada seluruh syarat dan ketentuan yang ditetapkan.</p>
                    </div>

                    <div class="p-3 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                        <strong class="text-charcoal dark:text-white block mb-1">2. Perubahan Syarat</strong>
                        <p class="text-gray-600 dark:text-[#D4D4D8]">Pengelola berhak memperbarui ketentuan sewaktu-waktu tanpa pemberitahuan sebelumnya demi penyempurnaan layanan.</p>
                    </div>

                    <div class="p-3 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                        <strong class="text-charcoal dark:text-white block mb-1">3. Pembelian Produk Digital</strong>
                        <ul class="list-disc list-inside space-y-1 text-gray-600 dark:text-[#D4D4D8] mt-1">
                            <li>Produk yang dijual berbentuk barang digital (akun, lisensi, atau voucher langganan).</li>
                            <li>Semua pesanan diproses otomatis setelah pembayaran sukses dikonfirmasi oleh sistem gateway QRIS.</li>
                            <li>Pembeli wajib mencantumkan nomor WhatsApp yang aktif untuk keperluan kontak dan bantuan layanan. Seluruh detail informasi akun akan langsung ditampilkan pada halaman invoice setelah pembayaran selesai, dan apabila terdapat kendala terkait informasi akun dapat langsung menghubungi admin dengan sopan.</li>
                            <li>Pengguna bertanggung jawab penuh atas keamanan data kredensial akun yang telah diterima.</li>
                        </ul>
                    </div>

                    <div class="p-3 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                        <strong class="text-charcoal dark:text-white block mb-1">4. Pengembalian Dana & Garansi</strong>
                        <p class="text-gray-600 dark:text-[#D4D4D8]">Produk digital yang sudah berhasil dikirimkan tidak dapat dikembalikan dalam bentuk dana tunai (non-refundable), kecuali stok pengganti tidak lagi tersedia saat klaim garansi valid diproses.</p>
                    </div>

                    <div class="p-3 rounded-xl border border-deepTeal/15 dark:border-[#323236] bg-gray-50/50 dark:bg-[#27272A]">
                        <strong class="text-charcoal dark:text-white block mb-1">5. Larangan Penggunaan</strong>
                        <p class="text-gray-600 dark:text-[#D4D4D8]">Dilarang menyalahgunakan akun yang dibeli untuk aktivitas ilegal, menjual kembali akun tanpa izin resmi, atau merusak sistem layanan kami.</p>
                    </div>
                </div>

                <!-- Butuh Bantuan Box -->
                <div class="p-3.5 rounded-xl bg-warmCream/30 dark:bg-[#27272A] border border-warmCream dark:border-[#323236] flex items-center justify-between gap-3">
                    <div>
                        <div class="font-bold text-charcoal dark:text-white text-xs">Punya Pertanyaan Tambahan?</div>
                        <div class="text-[11px] text-gray-500 dark:text-[#A1A1AA]">Tim kami siap membantu menjawab pertanyaan Anda terkait ketentuan layanan.</div>
                    </div>
                    <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link ?: $nomor_admin) ?>" target="_blank" rel="noopener noreferrer"
                       class="px-3 py-1.5 rounded-lg bg-deepTeal hover:bg-deepTeal-hover dark:bg-white dark:hover:bg-gray-100 text-white dark:text-[#121212] text-[11px] font-bold shrink-0 transition-colors">
                        Tanya Admin
                    </a>
                </div>
            </div>

            <!-- Modal Footer Action -->
            <div class="px-5 py-3.5 border-t border-gray-100 dark:border-darkSlate-border flex items-center justify-end bg-warmCream/20 dark:bg-darkSlate-card">
                <button type="button" onclick="closeInfoModal('terms')" class="px-4 py-2 rounded-xl bg-gray-100 dark:bg-[#27272A] hover:bg-gray-200 dark:hover:bg-[#323236] text-charcoal dark:text-white border border-transparent dark:border-[#323236] text-xs font-bold transition-all">
                    Tutup
                </button>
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
    <footer class="bg-white dark:bg-darkSlate-card border-t border-deepTeal/15 dark:border-darkSlate-border mt-auto transition-colors">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12 md:py-16">
            <div class="grid grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 lg:gap-12 items-start text-left">
                
                <!-- Kolom 1 Kiri: Logo, Deskripsi Singkat, & Tombol Ikon Bulat WA -->
                <div class="col-span-2 md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain dark:hidden">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain hidden dark:block">
                    </div>
                    <p class="text-xs sm:text-[13px] text-gray-500 dark:text-gray-400 max-w-md leading-relaxed mb-4">
                        ArkPrem adalah platform penyedia layanan digital dan akun premium terpercaya dengan sistem transaksi otomatis 24 jam yang cepat, aman, dan hemat.
                    </p>
                    <?php if($admin_wa_link): ?>
                    <div>
                        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                           class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border border-deepTeal/30 dark:border-white/20 text-deepTeal hover:text-white dark:text-gray-300 dark:hover:text-white hover:bg-deepTeal dark:hover:bg-deepTeal hover:border-deepTeal flex items-center justify-center transition-all shadow-sm focus:outline-none"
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
                        <?php if($is_reseller): ?>
                        <li>
                            <a href="pricelist.php" class="hover:text-deepTeal dark:hover:text-[#38b2ac] transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Pricelist Real-Time</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li>
                            <button type="button" onclick="openInfoModal('warranty')" class="hover:text-deepTeal dark:hover:text-[#38b2ac] transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Klaim Garansi</span>
                            </button>
                        </li>
                        <li>
                            <button type="button" onclick="openInfoModal('terms')" class="hover:text-deepTeal dark:hover:text-[#38b2ac] transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Syarat & Ketentuan</span>
                            </button>
                        </li>
                        <li>
                            <button type="button" onclick="openInfoModal('order')" class="hover:text-deepTeal dark:hover:text-[#38b2ac] transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Cara Order</span>
                            </button>
                        </li>
                        <li>
                            <?php if($is_reseller): ?>
                            <button type="button" onclick="openInfoModal('reseller')" class="hover:text-deepTeal dark:hover:text-white transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Panduan Reseller</span>
                            </button>
                            <?php else: ?>
                            <a href="join.php" class="hover:text-deepTeal dark:hover:text-white transition-colors focus:outline-none flex items-center gap-1.5 sm:gap-2 group text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-deepTeal dark:text-white transition-transform group-hover:translate-x-0.5 shrink-0"></i>
                                <span>Join Reseller</span>
                            </a>
                            <?php endif; ?>
                        </li>
                    </ul>
                </div>

                <!-- Kolom 3 Kanan: HUBUNGI KAMI -->
                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-charcoal dark:text-white mb-3 sm:mb-4">
                        HUBUNGI KAMI
                    </h4>
                    <div class="space-y-2.5 text-xs text-gray-600 dark:text-gray-300">
                        <!-- a. Pin Lokasi -->
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-location-dot text-[#0E9594] text-sm shrink-0 mt-0.5"></i>
                            <span class="font-medium leading-tight">Jawa Barat, Indonesia</span>
                        </div>

                        <!-- b. WhatsApp Admin -->
                        <?php if($admin_wa_link): ?>
                        <div class="flex items-start gap-2">
                            <i class="fa-brands fa-whatsapp text-[#0E9594] text-sm shrink-0 mt-0.5"></i>
                            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                               class="font-medium hover:text-deepTeal dark:hover:text-[#38b2ac] transition-colors break-all leading-tight">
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

    <?php if($error_msg): ?>
    <script>
        Swal.fire({
            icon: 'error',
            title: 'Pesanan Tidak Ditemukan',
            text: '<?= htmlspecialchars($error_msg, ENT_QUOTES) ?>',
            confirmButtonColor: '#0E9594'
        });
    </script>
    <?php endif; ?>

    <!-- Scripts: Modal & AJAX -->
    <script>
        // Lacak Pesanan Modal Toggle
        const trackModal = document.getElementById('trackModal');
        function openTrackModal() {
            if (trackModal) {
                trackModal.classList.remove('hidden');
                document.body.style.overflow = 'hidden';
                const input = trackModal.querySelector('input[name="search_invoice"]');
                if (input) setTimeout(() => input.focus(), 60);
            }
        }
        function closeTrackModal() {
            if (trackModal) {
                trackModal.classList.add('hidden');
                document.body.style.overflow = '';
            }
        }

        // Real-time Service Search & Catalog Filter
        let currentSearchQuery = '';
        let currentOrderType = 'all';

        function applyCatalogFilter() {
            const cards = document.querySelectorAll('.card-item');
            const q = currentSearchQuery.trim().toLowerCase();
            let visibleCount = 0;

            cards.forEach(card => {
                const type = card.dataset.order || 'automatic';
                const name = (card.dataset.name || '').toLowerCase();
                const keywords = (card.dataset.keywords || '').toLowerCase();

                const matchesType = (currentOrderType === 'all' || type === currentOrderType);
                const matchesQuery = (q === '' || name.includes(q) || keywords.includes(q));

                if (matchesType && matchesQuery) {
                    card.style.display = '';
                    visibleCount++;
                } else {
                    card.style.display = 'none';
                }
            });

            const emptyState = document.getElementById('searchEmptyState');
            if (emptyState) {
                if (visibleCount === 0) {
                    emptyState.classList.remove('hidden');
                } else {
                    emptyState.classList.add('hidden');
                }
            }
        }

        function handleLiveSearch(val) {
            currentSearchQuery = val || '';
            const clearBtn = document.getElementById('clearSearchBtn');
            if (clearBtn) {
                if (currentSearchQuery.trim().length > 0) {
                    clearBtn.classList.remove('hidden');
                } else {
                    clearBtn.classList.add('hidden');
                }
            }
            applyCatalogFilter();
        }

        function clearLiveSearch() {
            const input = document.getElementById('liveSearchInput');
            if (input) {
                input.value = '';
                input.focus();
            }
            handleLiveSearch('');
        }

        // Modal and Product Purchasing Logic
        const modal = document.getElementById('productModal');
        const variantContainer = document.getElementById('variantContainer');
        const totalPriceEl = document.getElementById('totalPrice');
        const stockLabel = document.getElementById('stockLabel');
        const qtyInput = document.getElementById('qtyInput');
        const btnBeli = document.getElementById('btnBeli');
        
        let selectedPrice = 0; 
        let maxStock = 0;
        let activeCoupon = null;
        let modalMode = 'auto';
        let modalProductName = '';
        let selectedVariantName = '';

        const ARK_ADMIN_WA = <?= json_encode($admin_wa_link) ?>;
        const ARK_WEB_NAME = <?= json_encode($web_name) ?>;
        const ARK_ROLE_LABEL = <?= json_encode($is_reseller ? 'Reseller (' . $current_reseller['username'] . ')' : 'Buyer') ?>;
        const ARK_MANUAL_TEMPLATE = <?= json_encode(ark_setting('wa_template_manual_order', ARK_MANUAL_ORDER_TEMPLATE)) ?>;

        function rupiah(n) {
            return 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(n));
        }

        function renderBuyButton() {
            if (maxStock < 1) {
                btnBeli.disabled = true;
                btnBeli.innerHTML = '<span>Stok Kosong</span>';
                return;
            }
            btnBeli.disabled = false;
            if (modalMode === 'manual') {
                btnBeli.innerHTML = '<span>Order Sekarang</span> <i class="fa-brands fa-whatsapp text-sm"></i>';
            } else {
                btnBeli.innerHTML = '<span>Beli Sekarang</span> <i class="fa-solid fa-arrow-right text-xs"></i>';
            }
        }

        let galleryImages = [];
        let galleryIndex = 0;

        function updateGalleryUI() {
            const main = document.getElementById('galleryMain');
            const counter = document.getElementById('galleryCounter');
            const prev = document.getElementById('galleryPrev');
            const next = document.getElementById('galleryNext');
            if (!main) return;
            if (galleryImages.length) {
                main.src = galleryImages[galleryIndex];
                counter.textContent = (galleryIndex + 1) + ' / ' + galleryImages.length;
                counter.classList.remove('hidden');
                prev.classList.toggle('hidden', galleryImages.length < 2);
                next.classList.toggle('hidden', galleryImages.length < 2);
            }
            const lightbox = document.getElementById('imageLightbox');
            if (lightbox && !lightbox.classList.contains('hidden')) {
                document.getElementById('lightboxImg').src = galleryImages[galleryIndex] || '';
                const lbCounter = document.getElementById('lightboxCounter');
                lbCounter.textContent = (galleryIndex + 1) + ' / ' + galleryImages.length;
                lbCounter.classList.toggle('hidden', galleryImages.length < 2);
                document.getElementById('lightboxPrev').classList.toggle('hidden', galleryImages.length < 2);
                document.getElementById('lightboxNext').classList.toggle('hidden', galleryImages.length < 2);
            }
        }

        function renderManualGallery(images, description) {
            const wrap = document.getElementById('manualGallery');
            if (!wrap) return;
            const box = wrap.firstElementChild;
            const desc = document.getElementById('manualDescription');
            galleryImages = Array.isArray(images) ? images.filter(Boolean).slice(0, 5) : [];
            galleryIndex = 0;

            if (galleryImages.length) {
                box.classList.remove('hidden');
                updateGalleryUI();
            } else {
                box.classList.add('hidden');
            }

            const text = (description || '').trim();
            if (text !== '') {
                desc.textContent = text;
                desc.classList.remove('hidden');
            } else {
                desc.textContent = '';
                desc.classList.add('hidden');
            }

            wrap.classList.toggle('hidden', galleryImages.length === 0 && text === '');
        }

        function galleryStep(direction) {
            if (galleryImages.length < 2) return;
            galleryIndex = (galleryIndex + direction + galleryImages.length) % galleryImages.length;
            updateGalleryUI();
        }

        function openLightbox() {
            if (!galleryImages.length) return;
            document.getElementById('lightboxImg').src = galleryImages[galleryIndex];
            document.getElementById('imageLightbox').classList.remove('hidden');
            updateGalleryUI();
        }

        function closeLightbox() {
            document.getElementById('imageLightbox').classList.add('hidden');
        }

        function lightboxStep(direction) {
            galleryStep(direction);
            updateGalleryUI();
        }

        function buildManualMessage(pkg, qty, unitPrice, couponText, total) {            const template = ARK_MANUAL_TEMPLATE || '';
            const vars = {
                web_name: ARK_WEB_NAME,
                produk: modalProductName,
                paket: pkg || '-',
                jenis: 'Manual',
                qty: qty,
                role: ARK_ROLE_LABEL,
                harga: rupiah(unitPrice),
                kupon: couponText,
                total: rupiah(total)
            };
            let message = template.replace(/\{(\w+)\}/g, function (match, key) {
                return Object.prototype.hasOwnProperty.call(vars, key) ? vars[key] : match;
            });
            const extras = [];
            if (!/\{produk\}/.test(template)) extras.push('Produk: ' + vars.produk);
            if (!/\{paket\}/.test(template)) extras.push('Paket: ' + vars.paket);
            if (!/\{qty\}/.test(template)) extras.push('Jumlah: ' + qty);
            if (!/\{kupon\}/.test(template)) extras.push('Kupon: ' + couponText);
            if (!/\{total\}/.test(template)) extras.push('Total: ' + rupiah(total));
            if (extras.length) message += (message ? '\n\n' : '') + extras.join('\n');
            return message;
        }

        function openProductModal(brandName, brandImg, products) {
            modalMode = (products && products.length && products[0].order_type === 'manual') ? 'manual' : 'auto';
            modalProductName = brandName;
            selectedVariantName = '';

            const typeBadge = document.getElementById('modalTypeBadge');
            const subtitleText = document.getElementById('modalSubtitleText');
            const subtitleIcon = document.getElementById('modalSubtitleIcon');
            const waRow = document.getElementById('waRow');
            const qtyRow = document.getElementById('qtyRow');
            const waInput = waRow ? waRow.querySelector('input') : null;

            if (modalMode === 'manual') {
                typeBadge.textContent = 'Manual';
                typeBadge.className = 'px-2 py-0.5 rounded-md text-[9px] font-bold border border-poppyCoral/30 bg-poppyCoral/10 text-poppyCoral';
                subtitleText.textContent = 'Order manual via WhatsApp Admin';
                subtitleIcon.className = 'fa-brands fa-whatsapp text-emerald-400';
                if (waRow) waRow.classList.add('hidden');
                if (qtyRow) qtyRow.classList.remove('border-b');
                if (waInput) waInput.required = false;
            } else {
                typeBadge.textContent = 'Automatic';
                typeBadge.className = 'px-2 py-0.5 rounded-md text-[9px] font-bold border border-emerald-500/30 bg-emerald-500/10 text-emerald-300';
                subtitleText.textContent = 'Pengiriman Otomatis Real-Time';
                subtitleIcon.className = 'fa-solid fa-bolt text-poppyCoral dark:text-white';
                if (waRow) waRow.classList.remove('hidden');
                if (qtyRow) qtyRow.classList.add('border-b');
                if (waInput) waInput.required = true;
            }

            document.getElementById('modalTitle').innerText = brandName;
            renderManualGallery(
                modalMode === 'manual' && products.length ? (products[0].images || []) : [],
                modalMode === 'manual' && products.length ? (products[0].product_description || '') : ''
            );
            document.getElementById('modalImg').src = brandImg;
            variantContainer.innerHTML = ''; 
            totalPriceEl.innerText = 'Rp 0';
            stockLabel.innerText = 'Stok Tersedia: -'; 
            qtyInput.value = 1; 
            selectedPrice = 0; 
            maxStock = 0; 
            btnBeli.disabled = true;
            document.getElementById('couponInput').value = ''; 
            activeCoupon = null;

            if (!products || products.length === 0) return;

            // Cari varian pertama yang memiliki stok > 0, jika tidak ada pakai produk pertama
            const firstAvail = products.find(p => parseInt(p.stock) > 0) || products[0];

            products.forEach(item => {
                const isSelected = firstAvail && (item.id === firstAvail.id);
                const isOutOfStock = parseInt(item.stock) < 1;
                const priceFmt = new Intl.NumberFormat('id-ID').format(item.price_jual);
                
                const html = `
                <label class="cursor-pointer block relative ${isOutOfStock ? 'opacity-60 cursor-not-allowed' : ''}">
                    <input type="radio" name="sid" value="${item.id}" class="peer sr-only" 
                           data-price="${item.price_jual}" data-stock="${item.stock}" 
                           data-name="${encodeURIComponent(item.name || '')}"
                           data-product="${encodeURIComponent(item.product_name || '')}"
                           ${isSelected ? 'checked' : ''} 
                           ${isOutOfStock ? 'disabled' : ''} 
                           onchange="selectVariant(this)">
                    <div class="p-3.5 sm:p-4 rounded-xl bg-white dark:bg-darkSlate-canvas border border-deepTeal/20 dark:border-darkSlate-border peer-checked:border-deepTeal dark:peer-checked:border-white peer-checked:ring-2 peer-checked:ring-deepTeal/25 dark:peer-checked:ring-white/20 peer-checked:bg-deepTeal/[0.04] dark:peer-checked:bg-white/[0.04] hover:border-deepTeal dark:hover:border-white/50 transition-all shadow-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center gap-2.5">
                                    <div class="variant-dot w-4 h-4 rounded-full border border-gray-300 dark:border-gray-500 flex items-center justify-center shrink-0 transition-colors"></div>
                                    <span class="font-bold text-xs sm:text-sm text-charcoal dark:text-white truncate">${item.name}</span>
                                </div>
                                <div class="text-[11px] text-gray-500 dark:text-[#A1A1AA] mt-1 pl-6 leading-relaxed">${item.description}</div>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="text-xs sm:text-sm font-extrabold text-poppyCoral dark:text-white font-mono">Rp ${priceFmt}</div>
                                <div class="text-[10px] font-semibold ${item.stock > 0 ? 'text-gray-400 dark:text-[#A1A1AA]' : 'text-red-500'} mt-0.5">
                                    ${item.stock > 0 ? 'Sisa ' + item.stock : 'Stok Habis'}
                                </div>
                            </div>
                        </div>
                    </div>
                </label>`;
                variantContainer.innerHTML += html;
            });

            // Otomatis pilih varian pertama yang tersedia
            if (firstAvail) {
                const targetRadio = variantContainer.querySelector(`input[value="${firstAvail.id}"]`);
                if (targetRadio) {
                    targetRadio.checked = true;
                    selectVariant(targetRadio);
                }
            }
            renderBuyButton();

            modal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        }

        function closeModal() {
            modal.classList.add('hidden'); 
            document.body.style.overflow = '';
        }

        function selectVariant(radio) {
            selectedPrice = parseInt(radio.getAttribute('data-price')) || 0;
            maxStock = parseInt(radio.getAttribute('data-stock')) || 0;
            selectedVariantName = decodeURIComponent(radio.getAttribute('data-name') || '');
            qtyInput.value = 1; 
            stockLabel.innerText = 'Stok Tersedia: ' + maxStock;
            
            if(activeCoupon) {
                document.getElementById('couponInput').value = '';
                activeCoupon = null;
            }
            
            calculateTotal(); 
            renderBuyButton();
        }

        function updateQty(val) {
            if(selectedPrice === 0) return;
            let current = parseInt(qtyInput.value); 
            let next = current + val;
            if(next < 1) next = 1;
            if(next > maxStock) { 
                next = maxStock; 
                Swal.fire({ 
                    icon: 'warning', 
                    title: 'Batas Stok Tercapai', 
                    text: 'Maksimal stok saat ini adalah ' + maxStock, 
                    toast: true, 
                    position: 'top-end', 
                    showConfirmButton: false, 
                    timer: 2000 
                }); 
            }
            qtyInput.value = next; 
            calculateTotal();
        }

        async function applyCoupon() {
            const code = document.getElementById('couponInput').value.trim();
            const subtotal = selectedPrice * parseInt(qtyInput.value);
            
            if(!code || selectedPrice === 0) {
                activeCoupon = null; 
                calculateTotal(); 
                return;
            }

            const fd = new FormData();
            fd.append('action', 'check_coupon');
            fd.append('code', code);
            fd.append('total', subtotal);

            Swal.fire({ 
                title: 'Mengecek kupon...', 
                allowOutsideClick: false, 
                showConfirmButton: false, 
                didOpen: () => { Swal.showLoading(); } 
            });

            try {
                const res = await fetch('index.php', { method: 'POST', body: fd });
                const data = await res.json();
                
                if(data.success) {
                    activeCoupon = data.data;
                    Swal.fire({
                        icon:'success', 
                        title:'Kupon Valid!', 
                        text:'Potongan harga berhasil diterapkan.', 
                        toast:true, 
                        position:'top-end', 
                        showConfirmButton:false, 
                        timer:2000
                    });
                    calculateTotal();
                } else {
                    activeCoupon = null;
                    calculateTotal();
                    Swal.fire({
                        icon:'error', 
                        title:'Gagal Menerapkan Kupon', 
                        text:data.msg, 
                        toast:true, 
                        position:'top-end', 
                        showConfirmButton:false, 
                        timer:3000
                    });
                }
            } catch(e) {
                Swal.close();
            }
        }

        function calculateTotal() {
            let subtotal = selectedPrice * parseInt(qtyInput.value);
            let discount = 0;
            
            if(activeCoupon) {
                if(subtotal >= parseFloat(activeCoupon.min_order)) {
                    discount = subtotal * (parseFloat(activeCoupon.discount_percent) / 100);
                    if(discount > parseFloat(activeCoupon.max_discount)) discount = parseFloat(activeCoupon.max_discount);
                } else {
                    activeCoupon = null; 
                    document.getElementById('couponInput').value = '';
                    Swal.fire({
                        icon:'warning', 
                        title:'Syarat Tidak Terpenuhi', 
                        text:'Total belanja kurang dari minimal kupon!', 
                        toast:true, 
                        position:'top-end', 
                        showConfirmButton:false, 
                        timer:3000
                    });
                }
            }
            
            let finalTotal = subtotal - discount;
            let html = `Rp ${new Intl.NumberFormat('id-ID').format(finalTotal)}`;
            
            if(discount > 0) {
                html = `<span class="text-xs text-gray-400 line-through mr-1.5 font-normal">Rp ${new Intl.NumberFormat('id-ID').format(subtotal)}</span>` + html;
            }
            
            totalPriceEl.innerHTML = html;
        }

        function scrollToCatalog() {
            closeInfoModal('order');
            const searchInput = document.getElementById('liveSearchInput');
            if(searchInput) {
                searchInput.focus();
                searchInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
            } else {
                const catalog = document.getElementById('catalog');
                if(catalog) catalog.scrollIntoView({ behavior: 'smooth' });
            }
        }

        function openInfoModal(type) {
            const map = { order: 'modalCaraOrder', warranty: 'modalKlaimGaransi', terms: 'modalSyaratKetentuan', reseller: 'modalPanduanReseller' };
            const id = map[type];
            if(id) {
                const modal = document.getElementById(id);
                if(modal) {
                    modal.classList.remove('hidden');
                    document.body.style.overflow = 'hidden';
                }
            }
        }

        function closeInfoModal(type) {
            const map = { order: 'modalCaraOrder', warranty: 'modalKlaimGaransi', terms: 'modalSyaratKetentuan', reseller: 'modalPanduanReseller' };
            const id = map[type];
            if(id) {
                const modal = document.getElementById(id);
                if(modal) {
                    modal.classList.add('hidden');
                    document.body.style.overflow = '';
                }
            }
        }

        // Close info modals on backdrop click
        ['modalCaraOrder', 'modalKlaimGaransi', 'modalSyaratKetentuan', 'modalPanduanReseller'].forEach(id => {
            const el = document.getElementById(id);
            if(el) {
                el.addEventListener('click', function(e) {
                    if(e.target === this) {
                        this.classList.add('hidden');
                        document.body.style.overflow = '';
                    }
                });
            }
        });

        function filterOrder(type) {
            currentOrderType = type;
            document.querySelectorAll('.order-btn').forEach(btn => {
                const active = btn.dataset.order === type;
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
                if(active) {
                    btn.className = 'order-btn active px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-deepTeal text-white';
                } else {
                    btn.className = 'order-btn px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-[#1E1E20] text-gray-300 border border-[#323236] hover:border-white/40 hover:text-white';
                }
            });
            applyCatalogFilter();
        }

        // Gerbang pilihan role: default buyer supaya bisa langsung belanja
        function dismissRoleGate() {
            const gate = document.getElementById('roleGate');
            if (gate) {
                gate.remove();
                document.body.style.overflow = '';
            }
            try {
                document.cookie = 'arkprem_mode=buyer; path=/; max-age=31536000; SameSite=Lax';
            } catch (err) {}
        }

        document.addEventListener('keydown', function (e) {
            const lightbox = document.getElementById('imageLightbox');
            if (lightbox && !lightbox.classList.contains('hidden')) {
                if (e.key === 'Escape') closeLightbox();
                if (e.key === 'ArrowLeft') lightboxStep(-1);
                if (e.key === 'ArrowRight') lightboxStep(1);
                return;
            }
            if (e.key === 'Escape') {
                const gate = document.getElementById('roleGate');
                if (gate) dismissRoleGate();
            }
        });

        (function initRoleGate() {
            const gate = document.getElementById('roleGate');
            if (!gate) return;
            document.body.style.overflow = 'hidden';
            const buyerBtn = gate.querySelector('button[onclick="dismissRoleGate()"]');
            if (buyerBtn) setTimeout(() => buyerBtn.focus(), 80);
            gate.addEventListener('click', function (e) {
                const closer = e.target.closest('[data-gate-close]');
                if (closer) dismissRoleGate();
            });
        })();

        document.getElementById('buyForm').addEventListener('submit', function(e) {
            e.preventDefault();

            if (modalMode === 'manual') {
                const qty = Math.max(1, parseInt(qtyInput.value) || 1);
                const unitPrice = selectedPrice;
                const subtotal = unitPrice * qty;
                let discount = 0;
                if (activeCoupon && subtotal >= parseFloat(activeCoupon.min_order || 0)) {
                    discount = subtotal * (parseFloat(activeCoupon.discount_percent || 0) / 100);
                    const maxDiscount = parseFloat(activeCoupon.max_discount || 0);
                    if (maxDiscount > 0 && discount > maxDiscount) discount = maxDiscount;
                }
                const total = subtotal - discount;
                const couponText = (activeCoupon && discount > 0)
                    ? activeCoupon.code + ' (potongan ' + rupiah(discount) + ')'
                    : '-';

                if (!ARK_ADMIN_WA) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Nomor admin belum diatur',
                        text: 'Admin belum mengisi nomor WhatsApp di setting web.',
                        confirmButtonColor: '#0E9594'
                    });
                    return;
                }

                const message = buildManualMessage(selectedVariantName, qty, unitPrice, couponText, total);
                const url = 'https://wa.me/' + ARK_ADMIN_WA + '?text=' + encodeURIComponent(message);
                window.open(url, '_blank', 'noopener');
                Swal.fire({
                    icon: 'success',
                    title: 'Membuka WhatsApp',
                    text: 'Pesanan manual diteruskan ke admin.',
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2600
                });
                return;
            }

            Swal.fire({ 
                title: 'Menyiapkan Pesanan...', 
                allowOutsideClick: false, 
                showConfirmButton: false, 
                didOpen: () => { Swal.showLoading(); } 
            });
            fetch('buy.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.json()).then(data => {
                if(data.success) {
                    window.location.href = 'pay.php?trx=' + encodeURIComponent(data.trx);
                } else {
                    Swal.fire({ 
                        icon: 'error', 
                        title: 'Pesanan Gagal', 
                        text: data.message, 
                        confirmButtonColor: '#0E9594' 
                    });
                }
            }).catch(err => {
                Swal.fire({ 
                    icon: 'error', 
                    title: 'Kesalahan Sistem', 
                    text: 'Tidak dapat terhubung ke server. Silakan coba lagi.',
                    confirmButtonColor: '#0E9594' 
                });
            });
        });
    </script>
</body>
</html>
