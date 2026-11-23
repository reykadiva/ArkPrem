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
$res_settings = mysqli_query($conn, "SELECT * FROM settings WHERE setting_key IN ('web_name', 'nomor_admin', 'profit_markup', 'markup_type', 'web_logo')");
$settings = [];
while($s = mysqli_fetch_assoc($res_settings)) {
    $settings[$s['setting_key']] = $s['setting_value'];
}
$web_name = $settings['web_name'] ?? 'ArkPrem';
$nomor_admin = $settings['nomor_admin'] ?? '';
$markup_val = (float)($settings['profit_markup'] ?? 10);
$markup_type = $settings['markup_type'] ?? 'percent'; 
$web_logo = $settings['web_logo'] ?? ''; 
$og_image = "logo_kit/masters/arkprem-horizontal.svg";

$error_msg = null;
if(isset($_GET['search_invoice'])) {
    $inv = mysqli_real_escape_string($conn, $_GET['search_invoice']);
    $q_inv = mysqli_query($conn, "SELECT trx_local FROM transactions WHERE trx_local = '$inv' OR target_wa = '$inv' ORDER BY id DESC LIMIT 1");
    $data = mysqli_fetch_assoc($q_inv);
    
    if($data) {
        header("Location: pay?trx=" . $data['trx_local']);
        exit;
    } else {
        $error_msg = "Pesanan tidak ditemukan. Mohon periksa kembali Order ID atau nomor WhatsApp Anda.";
    }
}

// ============================================================
// 2. DATA HARGA LOKAL & HIT API PUSAT
// ============================================================
$local_prices = [];
$q_prices = mysqli_query($conn, "SELECT id, price_jual FROM services");
while($row = mysqli_fetch_assoc($q_prices)) {
    $local_prices[$row['id']] = (double)$row['price_jual'];
}

$res_api = requestAPI('products', []);
$library = [];
$categories = ['Streaming', 'Editing', 'Lainnya'];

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

if(isset($res_api['success']) && $res_api['success']) {
    foreach($res_api['products'] as $row) {
        $current_stock = (int)$row['stock'];
        if($current_stock < 1 || $row['status'] != 'available') continue;

        $id = $row['id'];
        $api_price = (double)$row['price'];
        
        $auto_price = ($markup_type == 'nominal') ? ($api_price + $markup_val) : ($api_price + ($api_price * ($markup_val / 100)));
        $price_jual = isset($local_prices[$id]) ? $local_prices[$id] : $auto_price;
        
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

        $target_cat = 'Lainnya';
        if(preg_match('/netflix|viu|vidio|iqiyi|prime|youtube|yt|spotify|hbo|apple|wetv|loklok/i', $name_lower)) $target_cat = 'Streaming';
        elseif(preg_match('/canva|capcut|alight|picsart|remini|adobe|am/i', $name_lower)) $target_cat = 'Editing';
        
        if(!isset($library[$brand_name])) {
            $library[$brand_name] = [
                'brand_name' => $brand_name, 'category' => $target_cat, 'image' => $api_image, 'min_price' => $price_jual, 'products' => [] 
            ];
        }
        
        if($price_jual < $library[$brand_name]['min_price']) { 
            $library[$brand_name]['min_price'] = $price_jual; 
        }

        $library[$brand_name]['products'][] = [
            'id' => $id, 'name' => $row['name'], 'description' => $row['description'] ?? 'Garansi penuh. Proses otomatis 24 Jam.', 'price_jual' => $price_jual, 'stock' => $current_stock
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($web_name) ?> — Instant Digital Goods & Premium Subscriptions</title>
    
    <meta name="description" content="Platform resmi <?= htmlspecialchars($web_name) ?> untuk langganan aplikasi digital premium instan, legal, bergaransi, dan termurah. Proses otomatis 24 jam nonstop!">
    <meta name="keywords" content="beli akun premium, netflix murah, spotify premium, canva pro, youtube premium, akun digital murah, arkprem">
    <meta name="author" content="ArkPrem">
    <meta name="robots" content="index, follow">

    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#FFF4E0">

    <!-- Open Graph & Social Cards -->
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= htmlspecialchars($web_name) ?> — Instant Digital Goods Delivery">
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
                            canvas: '#0B1919',
                            card: '#112525',
                            cardHover: '#162E2E',
                            border: '#1A3636',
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
    </style>
</head>
<body class="bg-butter dark:bg-darkSlate-canvas text-charcoal dark:text-[#E8F1F1] font-sans min-h-screen flex flex-col transition-colors duration-200">

    <script>
        if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }
    </script>

    <!-- Top Lightning Stripe -->
    <div class="lightning-divider w-full"></div>

    <!-- Navigation Header -->
    <header class="sticky top-0 z-40 bg-butter/95 dark:bg-darkSlate-canvas/95 backdrop-blur-md border-b border-deepTeal/15 dark:border-darkSlate-border transition-colors duration-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
            
            <!-- Brand Logo -->
            <a href="index.php" class="flex items-center gap-2 shrink-0 group focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-8 md:h-9 object-contain dark:hidden">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-8 md:h-9 object-contain hidden dark:block">
            </a>

            <!-- Actions: Lacak Pesanan, Theme Toggle & Support -->
            <div class="flex items-center gap-2 sm:gap-3">
                <!-- Lacak Pesanan Button (Opens Modal) -->
                <button type="button" onclick="openTrackModal()" 
                        class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border text-charcoal dark:text-white hover:border-deepTeal text-xs font-semibold shadow-sm transition-all focus:outline-none">
                    <i class="fa-solid fa-receipt text-deepTeal dark:text-[#38b2ac]"></i>
                    <span>Lacak Pesanan</span>
                </button>

                <!-- Theme Switcher (Strict 2-state: Light / Dark) -->
                <button type="button" onclick="toggleTheme()" id="themeBtn" 
                        class="w-9 h-9 rounded-lg bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border text-charcoal dark:text-white hover:border-deepTeal flex items-center justify-center transition-all shadow-sm focus:outline-none" 
                        title="Ganti Tema">
                    <i id="themeIcon" class="fa-solid fa-moon text-xs text-deepTeal dark:text-amber-300"></i>
                </button>

                <?php if($nomor_admin): ?>
                <a href="https://wa.me/<?= htmlspecialchars($nomor_admin) ?>" target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-all shadow-sm focus:outline-none">
                    <i class="fa-brands fa-whatsapp text-sm"></i>
                    <span class="hidden sm:inline">Bantuan CS</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="flex-1 pb-16">
        <!-- Hero Section -->
        <section class="pt-10 md:pt-14 pb-8 text-center px-4 sm:px-6 lg:px-8">
            <div class="max-w-4xl mx-auto">
                <!-- Micro Badge -->
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-white dark:bg-darkSlate-card border border-deepTeal/25 dark:border-deepTeal/40 text-deepTeal dark:text-[#38b2ac] shadow-sm mb-5">
                    <span class="w-2 h-2 rounded-full bg-poppyCoral animate-pulse"></span>
                    <span>Dual-Wing Automation • Pengiriman Instan 24 Jam</span>
                </div>

                <!-- Main Headline -->
                <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight text-charcoal dark:text-white leading-tight mb-4">
                    Aplikasi Premium <span class="text-deepTeal">Legal</span>, <br class="hidden sm:inline">
                    Harga Bersahabat & <span class="text-poppyCoral">Instan</span>.
                </h1>

                <!-- Subtitle -->
                <p class="text-sm sm:text-base text-gray-600 dark:text-gray-300 max-w-2xl mx-auto font-medium leading-relaxed mb-6">
                    Solusi langganan digital favorit Anda dengan garansi penuh. Sistem otomatis memproses pesanan detik itu juga tanpa perlu menunggu lama.
                </p>

                <!-- Value Proposition Highlights -->
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 sm:gap-4 max-w-3xl mx-auto pt-2 text-left">
                    <div class="bg-white/80 dark:bg-darkSlate-card/80 border border-deepTeal/15 dark:border-darkSlate-border rounded-xl p-3 flex items-center gap-2.5 shadow-sm">
                        <div class="w-8 h-8 rounded-lg bg-poppyCoral/10 text-poppyCoral flex items-center justify-center shrink-0 text-sm font-bold">
                            <i class="fa-solid fa-bolt"></i>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-charcoal dark:text-white">Otomatis 24/7</div>
                            <div class="text-[10px] text-gray-500 dark:text-gray-400">Pengiriman detik ini</div>
                        </div>
                    </div>
                    <div class="bg-white/80 dark:bg-darkSlate-card/80 border border-deepTeal/15 dark:border-darkSlate-border rounded-xl p-3 flex items-center gap-2.5 shadow-sm">
                        <div class="w-8 h-8 rounded-lg bg-deepTeal/10 text-deepTeal flex items-center justify-center shrink-0 text-sm font-bold">
                            <i class="fa-solid fa-shield-halved"></i>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-charcoal dark:text-white">Garansi Penuh</div>
                            <div class="text-[10px] text-gray-500 dark:text-gray-400">Akun aman & legal</div>
                        </div>
                    </div>
                    <div class="bg-white/80 dark:bg-darkSlate-card/80 border border-deepTeal/15 dark:border-darkSlate-border rounded-xl p-3 flex items-center gap-2.5 shadow-sm">
                        <div class="w-8 h-8 rounded-lg bg-deepTeal/10 text-deepTeal flex items-center justify-center shrink-0 text-sm font-bold">
                            <i class="fa-solid fa-qrcode"></i>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-charcoal dark:text-white">QRIS Praktis</div>
                            <div class="text-[10px] text-gray-500 dark:text-gray-400">Semua bank & e-wallet</div>
                        </div>
                    </div>
                    <div class="bg-white/80 dark:bg-darkSlate-card/80 border border-deepTeal/15 dark:border-darkSlate-border rounded-xl p-3 flex items-center gap-2.5 shadow-sm">
                        <div class="w-8 h-8 rounded-lg bg-poppyCoral/10 text-poppyCoral flex items-center justify-center shrink-0 text-sm font-bold">
                            <i class="fa-solid fa-tags"></i>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-charcoal dark:text-white">Harga Hemat</div>
                            <div class="text-[10px] text-gray-500 dark:text-gray-400">Bikin senyum pelanggan</div>
                        </div>
                    </div>
                </div>

                <!-- Real-time Service Search Input -->
                <div class="mt-8 max-w-xl mx-auto px-2">
                    <div class="relative flex items-center">
                        <span class="absolute left-4 text-deepTeal dark:text-[#38b2ac] text-sm pointer-events-none">
                            <i class="fa-solid fa-magnifying-glass"></i>
                        </span>
                        <input type="text" id="liveSearchInput" oninput="handleLiveSearch(this.value)" 
                               placeholder="Cari layanan (cth: Spotify)..." 
                               autocomplete="off"
                               class="w-full h-12 bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-xl pl-11 pr-11 text-xs sm:text-sm font-medium placeholder-gray-400 dark:placeholder-gray-500 text-charcoal dark:text-white focus:outline-none focus:border-deepTeal focus:ring-2 focus:ring-deepTeal/20 transition-all shadow-md">
                        <button type="button" id="clearSearchBtn" onclick="clearLiveSearch()" 
                                class="hidden absolute right-3 w-7 h-7 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition-colors flex items-center justify-center text-xs" 
                                title="Reset pencarian">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Catalog Container -->
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            
            <!-- Category Tabs -->
            <div class="flex items-center gap-2 overflow-x-auto no-scrollbar py-3 border-b border-deepTeal/15 dark:border-darkSlate-border mb-6">
                <button onclick="filterCat('all')" data-cat="all" 
                        class="cat-btn active px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-deepTeal text-white shadow-sm">
                    SEMUA APLIKASI
                </button>
                <?php foreach($categories as $cat): ?>
                <button onclick="filterCat('<?= htmlspecialchars($cat) ?>')" data-cat="<?= htmlspecialchars($cat) ?>" 
                        class="cat-btn px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-white dark:bg-darkSlate-card text-charcoal dark:text-gray-300 border border-deepTeal/15 dark:border-darkSlate-border hover:border-deepTeal hover:text-deepTeal shadow-sm">
                    <?= strtoupper(htmlspecialchars($cat)) ?>
                </button>
                <?php endforeach; ?>
            </div>

            <!-- Product Grid -->
            <div id="productGrid" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-3.5 md:gap-4">
                <?php foreach($library as $key => $brand): 
                    $jsonItems = htmlspecialchars(json_encode($brand['products']), ENT_QUOTES, 'UTF-8');
                    $variantNames = implode(' ', array_column($brand['products'], 'name'));
                    $searchKeywords = htmlspecialchars(strtolower($brand['brand_name'] . ' ' . $variantNames), ENT_QUOTES, 'UTF-8');
                ?>
                <div class="card-item group cursor-pointer" 
                     data-cat="<?= htmlspecialchars($brand['category']) ?>" 
                     data-name="<?= htmlspecialchars(strtolower($brand['brand_name']), ENT_QUOTES, 'UTF-8') ?>"
                     data-keywords="<?= $searchKeywords ?>"
                     onclick="openProductModal('<?= htmlspecialchars($brand['brand_name'], ENT_QUOTES) ?>', '<?= htmlspecialchars($brand['image'], ENT_QUOTES) ?>', <?= $jsonItems ?>)">
                    <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/15 dark:border-darkSlate-border rounded-xl overflow-hidden hover:border-deepTeal dark:hover:border-deepTeal/60 hover:shadow-md transition-all duration-150 flex flex-col h-full">
                        
                        <!-- Thumbnail Area -->
                        <div class="aspect-square p-4 flex items-center justify-center bg-butter/40 dark:bg-darkSlate-canvas/60 relative border-b border-deepTeal/10 dark:border-darkSlate-border">
                            <img src="<?= htmlspecialchars($brand['image']) ?>" alt="<?= htmlspecialchars($brand['brand_name']) ?>" 
                                 class="w-14 h-14 sm:w-16 sm:h-16 object-contain transform group-hover:scale-105 transition-transform duration-150">
                            <span class="absolute top-2 right-2 px-1.5 py-0.5 rounded text-[9px] font-bold bg-deepTeal/10 text-deepTeal dark:bg-deepTeal/25 dark:text-[#5ce1e6]">
                                <?= count($brand['products']) ?> Paket
                            </span>
                        </div>
                        
                        <!-- Details Area -->
                        <div class="p-3 flex-1 flex flex-col justify-between">
                            <div class="mb-2">
                                <h3 class="font-bold text-xs sm:text-sm text-charcoal dark:text-white truncate" title="<?= htmlspecialchars($brand['brand_name']) ?>">
                                    <?= htmlspecialchars($brand['brand_name']) ?>
                                </h3>
                                <div class="text-[10px] text-gray-500 dark:text-gray-400 mt-0.5">Mulai dari</div>
                            </div>
                            
                            <div class="flex items-center justify-between gap-1 pt-1 border-t border-gray-100 dark:border-darkSlate-border">
                                <span class="text-xs sm:text-sm font-extrabold text-poppyCoral">
                                    Rp <?= number_format($brand['min_price'], 0, ',', '.') ?>
                                </span>
                                <span class="w-6 h-6 rounded-md bg-poppyCoral/10 text-poppyCoral group-hover:bg-poppyCoral group-hover:text-white transition-colors flex items-center justify-center text-[10px]">
                                    <i class="fa-solid fa-arrow-right"></i>
                                </span>
                            </div>
                        </div>

                    </div>
                </div>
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

    <!-- Invoice Tracking Modal -->
    <div id="trackModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-black/60 backdrop-blur-sm transition-opacity" id="trackModalBackdrop" onclick="closeTrackModal()"></div>
        <div class="fixed inset-0 flex items-center justify-center p-4">
            <div class="bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border rounded-2xl w-full max-w-md shadow-2xl overflow-hidden transition-all" id="trackModalPanel">
                <!-- Header -->
                <div class="p-4 border-b border-deepTeal/15 dark:border-darkSlate-border flex items-center justify-between bg-butter/60 dark:bg-darkSlate-canvas/80">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-deepTeal/10 text-deepTeal dark:text-[#38b2ac] flex items-center justify-center text-sm">
                            <i class="fa-solid fa-receipt"></i>
                        </div>
                        <div>
                            <h2 class="text-sm sm:text-base font-bold text-charcoal dark:text-white leading-tight">Lacak Status Pesanan</h2>
                            <span class="text-[10px] text-gray-500 dark:text-gray-400">Cek status pembayaran & data akun</span>
                        </div>
                    </div>
                    <button type="button" onclick="closeTrackModal()" class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-500 dark:text-gray-300 flex items-center justify-center transition-colors">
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
                                class="w-full h-11 rounded-xl bg-deepTeal hover:bg-deepTeal-hover active:scale-[0.99] text-white text-xs sm:text-sm font-bold shadow-md transition-all flex items-center justify-center gap-2">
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
                <div class="p-4 border-b border-deepTeal/15 dark:border-darkSlate-border flex items-center justify-between bg-butter/60 dark:bg-darkSlate-canvas/80">
                    <div class="flex items-center gap-3">
                        <div class="w-11 h-11 rounded-xl bg-white dark:bg-darkSlate-card border border-deepTeal/20 dark:border-darkSlate-border p-1.5 flex items-center justify-center shadow-sm">
                            <img id="modalImg" src="" alt="Brand Icon" class="w-full h-full object-contain">
                        </div>
                        <div>
                            <h2 id="modalTitle" class="text-base sm:text-lg font-bold text-charcoal dark:text-white leading-tight">Brand Name</h2>
                            <div class="inline-flex items-center gap-1.5 text-[10px] font-semibold text-deepTeal dark:text-[#38b2ac]">
                                <i class="fa-solid fa-bolt text-poppyCoral"></i> Pengiriman Otomatis Real-Time
                            </div>
                        </div>
                    </div>
                    <button type="button" onclick="closeModal()" class="w-8 h-8 rounded-lg bg-gray-100 dark:bg-darkSlate-border hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-500 dark:text-gray-300 flex items-center justify-center transition-colors">
                        <i class="fa-solid fa-xmark text-sm"></i>
                    </button>
                </div>

                <!-- Modal Body (Form) -->
                <div class="p-5 sm:p-6 overflow-y-auto no-scrollbar flex-1">
                    <form id="buyForm" action="buy.php" method="POST">
                        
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
                            <div class="flex items-center justify-between pb-3.5 border-b border-deepTeal/10 dark:border-darkSlate-border">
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
                            <div>
                                <label class="block text-xs font-bold text-charcoal dark:text-white mb-2">
                                    Nomor WhatsApp <span class="text-[11px] font-normal text-gray-500 dark:text-gray-400">(Untuk konfirmasi & akun)</span>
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
                                <div class="text-[10px] font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Total Pembayaran</div>
                                <div class="text-lg sm:text-2xl font-extrabold text-poppyCoral tracking-tight font-mono" id="totalPrice">Rp 0</div>
                            </div>
                            <button type="submit" id="btnBeli" disabled 
                                    class="h-11 px-6 rounded-xl bg-poppyCoral hover:bg-poppyCoral-hover disabled:opacity-40 disabled:cursor-not-allowed text-white text-xs sm:text-sm font-bold shadow-md hover:shadow-lg active:scale-[0.99] transition-all flex items-center gap-2">
                                <span>Beli Sekarang</span>
                                <i class="fa-solid fa-arrow-right text-xs"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="bg-white dark:bg-darkSlate-card border-t border-deepTeal/15 dark:border-darkSlate-border mt-auto transition-colors">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
            <div class="flex flex-col md:flex-row justify-between items-center gap-6">
                
                <!-- Brand Info -->
                <div class="text-center md:text-left">
                    <div class="flex items-center justify-center md:justify-start gap-2 mb-2">
                        <img src="logo_kit/masters/arkprem-horizontal.svg" alt="ArkPrem" class="h-6 object-contain dark:hidden">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 object-contain hidden dark:block">
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400 max-w-md">
                        Platform penyedia produk digital terpercaya dengan sistem otomatisasi Dual-Wing Synergy. Cepat, aman, legal, dan bergaransi penuh.
                    </p>
                </div>

                <!-- CS / Help Button -->
                <?php if($nomor_admin): ?>
                <div class="text-center md:text-right">
                    <div class="text-[10px] font-bold uppercase tracking-wider text-gray-400 mb-1.5">Butuh Bantuan Cepat?</div>
                    <a href="https://wa.me/<?= htmlspecialchars($nomor_admin) ?>" target="_blank" rel="noopener noreferrer"
                       class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold shadow-sm transition-all">
                        <i class="fa-brands fa-whatsapp text-sm"></i> Hubungi Customer Service
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Copyright & Mandatory Original Author Attribution -->
        <div class="border-t border-gray-100 dark:border-darkSlate-border py-4 text-center text-[11px] text-gray-500 dark:text-gray-400 font-medium">
            <div class="max-w-7xl mx-auto px-4 flex flex-col sm:flex-row items-center justify-between gap-2">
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

    <!-- Scripts: Smooth Theme Toggle, Modal & AJAX -->
    <script>
        // Smooth 2-State Theme Toggle (Light / Dark)
        function updateThemeIcon() {
            const icon = document.getElementById('themeIcon');
            if (!icon) return;
            const isDark = document.documentElement.classList.contains('dark');
            icon.className = isDark ? 'fa-solid fa-sun text-sm text-amber-300' : 'fa-solid fa-moon text-sm text-deepTeal';
        }

        function toggleTheme() {
            const isDark = document.documentElement.classList.toggle('dark');
            localStorage.theme = isDark ? 'dark' : 'light';
            updateThemeIcon();
        }
        
        document.addEventListener('DOMContentLoaded', updateThemeIcon);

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
        let currentCategory = 'all';

        function applyCatalogFilter() {
            const cards = document.querySelectorAll('.card-item');
            const q = currentSearchQuery.trim().toLowerCase();
            let visibleCount = 0;

            cards.forEach(card => {
                const cat = card.dataset.cat || '';
                const name = (card.dataset.name || '').toLowerCase();
                const keywords = (card.dataset.keywords || '').toLowerCase();

                const matchesCat = (currentCategory === 'all' || cat === currentCategory);
                const matchesQuery = (q === '' || name.includes(q) || keywords.includes(q));

                if (matchesCat && matchesQuery) {
                    card.style.display = 'block';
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

        function openProductModal(brandName, brandImg, products) {
            document.getElementById('modalTitle').innerText = brandName;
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
                           ${isSelected ? 'checked' : ''} 
                           ${isOutOfStock ? 'disabled' : ''} 
                           onchange="selectVariant(this)">
                    <div class="p-3.5 sm:p-4 rounded-xl bg-white dark:bg-darkSlate-canvas border border-deepTeal/20 dark:border-darkSlate-border peer-checked:border-deepTeal peer-checked:ring-2 peer-checked:ring-deepTeal/25 peer-checked:bg-deepTeal/[0.04] dark:peer-checked:bg-deepTeal/10 hover:border-deepTeal transition-all shadow-sm">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-4 h-4 rounded-full border border-gray-300 dark:border-gray-500 peer-checked:border-deepTeal peer-checked:bg-deepTeal flex items-center justify-center shrink-0 transition-colors">
                                        <div class="w-1.5 h-1.5 rounded-full bg-white opacity-0 peer-checked:opacity-100 transition-opacity"></div>
                                    </div>
                                    <span class="font-bold text-xs sm:text-sm text-charcoal dark:text-white truncate">${item.name}</span>
                                </div>
                                <div class="text-[11px] text-gray-500 dark:text-gray-400 mt-1 pl-6 leading-relaxed">${item.description}</div>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="text-xs sm:text-sm font-extrabold text-poppyCoral font-mono">Rp ${priceFmt}</div>
                                <div class="text-[10px] font-semibold ${item.stock > 0 ? 'text-gray-400' : 'text-red-500'} mt-0.5">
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
            qtyInput.value = 1; 
            stockLabel.innerText = 'Stok Tersedia: ' + maxStock;
            
            if(activeCoupon) {
                document.getElementById('couponInput').value = '';
                activeCoupon = null;
            }
            
            calculateTotal(); 
            btnBeli.disabled = (maxStock < 1);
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

        function filterCat(cat) {
            currentCategory = cat;
            document.querySelectorAll('.cat-btn').forEach(btn => {
                const active = btn.dataset.cat === cat;
                if(active) {
                    btn.className = 'cat-btn active px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-deepTeal text-white shadow-sm';
                } else {
                    btn.className = 'cat-btn px-4 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap bg-white dark:bg-darkSlate-card text-charcoal dark:text-gray-300 border border-deepTeal/15 dark:border-darkSlate-border hover:border-deepTeal hover:text-deepTeal shadow-sm';
                }
            });
            applyCatalogFilter();
        }

        document.getElementById('buyForm').addEventListener('submit', function(e) {
            e.preventDefault();
            Swal.fire({ 
                title: 'Menyiapkan Pesanan...', 
                allowOutsideClick: false, 
                showConfirmButton: false, 
                didOpen: () => { Swal.showLoading(); } 
            });
            fetch('buy.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.json()).then(data => {
                if(data.success) {
                    window.location.href = 'pay?trx=' + data.trx;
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
