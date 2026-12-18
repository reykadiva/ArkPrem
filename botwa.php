<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 * Kategori Bot WA & Telegram. Produk manual dikelola admin dan
 * diproses lewat WhatsApp.
 */
require 'config.php';
require 'core.php';

// Halaman publik hanya membaca sesi. Kunci sesi dilepas lebih awal supaya
// permintaan bersamaan tidak saling menunggu dan worker tidak menumpuk.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();


$current_reseller = ark_reseller();
$is_reseller     = (bool)$current_reseller;
$role            = $is_reseller ? 'reseller' : 'buyer';

$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');
$admin_wa_link = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa_link);
$wa_template = ark_setting('wa_template_manual_order', ARK_MANUAL_ORDER_TEMPLATE);
$role_label = ark_role_label($role);
if ($is_reseller) $role_label .= ' (' . $current_reseller['username'] . ')';

$products = [];
$allowedPlacements = ['', 'botwa', 'all'];
foreach (ark_manual_catalog() as $mp) {
    $mpPlace = (string)($mp['manual_placement'] ?? '');
    if (!in_array($mpPlace, $allowedPlacements, true)) continue;
    $name = trim((string)($mp['name'] ?? ''));
    if ($name === '') continue;
    $stock = max(0, (int)($mp['stock'] ?? 0));
    $images = array_values(array_map(function ($img) { return $img['file_path']; }, $mp['images'] ?? []));
    $packages = [];
    foreach (($mp['packages'] ?? []) as $pkg) {
        $pkg_name = trim((string)($pkg['name'] ?? ''));
        if ($pkg_name === '') $pkg_name = $name;
        $price = (float)ark_variant_price([
            'price' => 0,
            'price_reseller' => $pkg['price_reseller'] ?? 0,
            'price_buyer' => $pkg['price_buyer'] ?? 0,
            'price_jual' => 0,
            'order_type' => 'manual',
        ], $role);
        if ($price <= 0) continue;
        $packages[] = ['name' => $pkg_name, 'price' => $price];
    }
    if (empty($packages)) {
        $fallback = (float)ark_variant_price([
            'price' => (float)($mp['price_modal'] ?? 0),
            'price_reseller' => $mp['price_reseller'] ?? 0,
            'price_buyer' => $mp['price_buyer'] ?? 0,
            'price_jual' => $mp['price_jual'] ?? 0,
            'order_type' => 'manual',
        ], $role);
        if ($fallback <= 0) continue;
        $packages[] = ['name' => $name, 'price' => $fallback];
    }
    $products[] = [
        'name' => $name,
        'description' => trim((string)($mp['description'] ?? '')),
        'stock' => $stock,
        'cover' => $images[0] ?? 'logo_kit/masters/arkprem-symbol.svg',
        'packages' => $packages,
    ];
}
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bot WA &amp; Telegram - <?= htmlspecialchars($web_name) ?></title>

    <meta name="description" content="Bot WhatsApp dan Telegram siap pakai untuk jualan, CS, dan notifikasi order. Order langsung lewat WhatsApp admin <?= htmlspecialchars($web_name) ?>.">
    <meta name="author" content="ArkPrem">
    <meta name="robots" content="index, follow">

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#121212">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/cats.css') ?>" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>

    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'] },
                    colors: {
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: {
                            canvas: '#121212',
                            card: '#1E1E20',
                            cardHover: '#27272A',
                            border: '#323236',
                        },
                    }
                }
            }
        }
    </script>
    <style>
        .bg-deepTeal { background-color: #0B7B7A !important; }
        .hover\:bg-deepTeal-hover:hover { background-color: #096A69 !important; }
        .bg-poppyCoral { background-color: #C9411F !important; }
        .hover\:bg-poppyCoral-hover:hover { background-color: #AE3719 !important; }

        .bp-card {
            display: flex;
            flex-direction: column;
            height: auto;
            align-self: start;
            background: #1E1E20;
            border: 1px solid #323236;
            border-radius: 18px;
            overflow: hidden;
        }
        .bp-cover {
            position: relative;
            height: 7rem;
            background: #151517;
            border-bottom: 1px solid #323236;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        @media (min-width: 768px) { .bp-cover { height: 7.5rem; } }
        .bp-cover img { width: 4.25rem; height: 4.25rem; object-fit: contain; }
        .bp-badge {
            position: absolute;
            top: .6rem;
            left: .6rem;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .05em;
            text-transform: uppercase;
            border: 1px solid #3F3F46;
            background: #27272A;
            color: #C7C7CE;
        }
        .bp-badge--ready { background: rgba(14, 149, 148, .14); color: #5EEAD4; border-color: #115E59; }
        .bp-body { padding: 1rem; display: flex; flex-direction: column; gap: .5rem; flex: 1; }
        .bp-name { font-size: 1rem; font-weight: 800; color: #fff; line-height: 1.3; }
        .bp-desc { font-size: .78rem; color: #A1A1AA; line-height: 1.55; }
        .bp-pkgs { margin-top: .35rem; border-top: 1px solid #323236; }
        .bp-pkg {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .6rem;
            padding: .6rem 0;
            border-bottom: 1px solid #27272A;
        }
        .bp-pkg:last-child { border-bottom: 0; padding-bottom: 0; }
        .bp-pkg-name { font-size: .78rem; font-weight: 700; color: #E4E4E7; line-height: 1.4; }
        .bp-pkg-price { font-size: .8rem; font-weight: 800; color: #fff; white-space: nowrap; }
        .bp-order {
            display: inline-flex;
            align-items: center;
            gap: .3rem;
            padding: .4rem .6rem;
            border-radius: 9px;
            background: rgba(14, 149, 148, .14);
            border: 1px solid #115E59;
            color: #5EEAD4;
            font-size: .7rem;
            font-weight: 800;
            white-space: nowrap;
            transition: background-color .18s ease, color .18s ease;
        }
        .bp-order:hover { background: #0B7B7A; color: #fff; }
        .bp-order svg { width: .8rem; height: .8rem; }
        .bp-order--off { background: #27272A; border-color: #3F3F46; color: #9A9AA3; cursor: not-allowed; }

        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
            .bp-badge { font-size: 10.5px; }
            .bp-order { font-size: 11.5px; padding: .45rem .55rem; }
        }
    
        /* hero compact */
        .bp-hero { position: relative; overflow: hidden; min-height: 190px; max-height: 220px; border-radius: 16px;
            border: 1px solid #323236; background: #16181d; display: flex; align-items: center; margin-bottom: 18px; }
        .bp-hero-art { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; object-position: right 28%; }
        .bp-hero::after { content: ""; position: absolute; inset: 0; z-index: 1;
            background: linear-gradient(90deg, #16181d 0%, #16181d 42%, rgba(22,24,29,.78) 65%, rgba(22,24,29,.15) 100%); }
        .bp-hero-copy { position: relative; z-index: 2; padding: 20px 22px; width: 100%; max-width: 520px; }
        .bp-hero-tag { position: absolute; z-index: 2; top: 16px; right: 18px; padding: 4px 10px; border-radius: 999px;
            background: rgba(14,149,148,.16); border: 1px solid rgba(14,149,148,.42); color: #5EEAD4; font-size: 10.5px; font-weight: 800; }
        @media (max-width: 640px) {
            .bp-hero { min-height: 176px; max-height: 230px; }
            .bp-hero::after { background: rgba(22,24,29,.85); }
            .bp-hero-copy { max-width: 100%; padding: 16px; }
            .bp-hero-tag { display: none; }
        }

        /* slider foto demo 16:9 */
        .bp-slider { position: relative; width: 100%; aspect-ratio: 16 / 9; background: #101113; overflow: hidden; border-bottom: 1px solid #26262A; }
        .bp-slides { position: absolute; inset: 0; }
        .bp-slide { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity .28s ease; }
        .bp-slide.is-active { opacity: 1; }
        .bp-nav { position: absolute; top: 50%; transform: translateY(-50%); width: 30px; height: 30px; border-radius: 50%;
            border: 1px solid rgba(255,255,255,.22); background: rgba(10,11,13,.66); color: #fff; cursor: pointer; z-index: 3;
            display: grid; place-items: center; font-size: 11px; }
        .bp-nav:hover { background: rgba(10,11,13,.9); }
        .bp-nav--prev { left: 8px; }
        .bp-nav--next { right: 8px; }
        .bp-dots { position: absolute; left: 0; right: 0; bottom: 8px; display: flex; gap: 5px; justify-content: center; z-index: 3; }
        .bp-dot { width: 6px; height: 6px; border-radius: 50%; border: 0; padding: 0; background: rgba(255,255,255,.4); cursor: pointer; }
        .bp-dot.is-active { background: #EA580C; width: 16px; border-radius: 999px; }
        .bp-zoom { position: absolute; right: 8px; top: 8px; width: 28px; height: 28px; border-radius: 8px; z-index: 3;
            border: 1px solid rgba(255,255,255,.2); background: rgba(10,11,13,.66); color: #fff; cursor: pointer; display: grid; place-items: center; font-size: 11px; }

        /* paket 2x2 + CTA tunggal */
        .bp-pkggrid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 4px; }
        .bp-pkgcard { display: block; cursor: pointer; }
        .bp-pkgcard-in { display: flex; flex-direction: column; gap: 2px; padding: 9px 11px; border-radius: 10px;
            border: 1px solid #34343A; background: #191A1D; transition: border-color .15s, background .15s; }
        .bp-pkgcard input:checked + .bp-pkgcard-in { border-color: #0E9594; background: rgba(14,149,148,.12); }
        .bp-pkgcard-name { font-size: 11.5px; font-weight: 700; color: #E4E4E7; }
        .bp-pkgcard-price { font-size: 12px; font-weight: 800; color: #5EEAD4; }
        .bp-main-cta { margin-top: 12px; display: flex; align-items: center; justify-content: center; gap: 8px;
            height: 40px; border-radius: 10px; background: #0E9594; color: #06201f; font-size: 12px; font-weight: 800; text-decoration: none; }
        .bp-main-cta:hover { background: #12b3b2; }
        .bp-main-cta--off { background: #27272A; color: #9A9AA3; cursor: not-allowed; }
        .bp-custom { display: flex; flex-direction: column; gap: 2px; margin-top: 6px; }
        .bp-custom-note { font-size: 10.5px; color: #9A9AA3; }
        /* lightbox */
        .bp-lightbox { position: fixed; inset: 0; z-index: 90; display: none; align-items: center; justify-content: center;
            background: rgba(8,8,10,.9); padding: 20px; }
        .bp-lightbox.is-open { display: flex; }
        .bp-lightbox img { max-width: min(1100px, 94vw); max-height: 88vh; border-radius: 12px; border: 1px solid #323236; }
        .bp-lightbox-close { position: absolute; top: 14px; right: 14px; width: 38px; height: 38px; border-radius: 50%;
            border: 1px solid rgba(255,255,255,.2); background: rgba(10,11,13,.7); color: #fff; cursor: pointer; }
</style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-2 sm:gap-3">
            <a href="index.php" class="flex items-center gap-2 shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain" data-no-media>
            </a>

            <div class="flex items-center gap-2 sm:gap-3">
                <?php if ($is_reseller): ?>
                <?= ark_head_badge('tw', $current_reseller) ?>
                <a href="appspremium.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-store text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Katalog</span>
                </a>
                <a href="riwayat.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Riwayat</span>
                </a>
                <a href="pricelist.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-tags text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Pricelist</span>
                </a>
                <form method="post" action="logout.php" class="inline m-0">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(ark_logout_csrf()) ?>">
                    <button type="submit" title="Keluar akun reseller"
                            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-300 border border-red-500/20 text-xs font-bold transition-colors focus:outline-none">
                        <i class="fa-solid fa-arrow-right-from-bracket text-xs" aria-hidden="true"></i>
                        <span class="hidden sm:inline">Logout</span>
                    </button>
                </form>
                <?php else: ?>
                <a href="index.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Layanan</span>
                </a>
                <a href="login.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-right-to-bracket text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Login Reseller</span>
                    <span class="sm:hidden">Login</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8">
        <?php $botwaArt = 'assets/services/bot-wa.webp'; ?>
        <section class="bp-hero" aria-labelledby="botwaTitle">
            <div class="ark-cat ark-cat-botwa-header">
                <img src="assets/cats/kucing_02_ngintip_tepi.png" alt="" width="64" height="60" loading="eager" decoding="async" aria-hidden="true" draggable="false">
            </div>
            <?php if (is_file(__DIR__ . '/' . $botwaArt)): ?>
            <img class="bp-hero-art" data-no-media src="<?= htmlspecialchars($botwaArt) ?>" alt="" width="520" height="693" fetchpriority="high" decoding="async">
            <?php endif; ?>
            <div class="bp-hero-copy">
                <p class="text-[10.5px] font-extrabold tracking-[.14em] uppercase text-[#5EEAD4]">Bot otomatis</p>
                <h1 id="botwaTitle" class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight mt-1">Bot WA &amp; Telegram</h1>
                <p class="mt-1.5 text-[12.5px] text-[#B4B6BD] leading-relaxed max-w-[62ch]">Bot pesan otomatis untuk jualan, CS, dan notifikasi order. Pilih paket, lanjutkan order lewat WhatsApp admin.</p>
            </div>
            <span class="bp-hero-tag"><?= $is_reseller ? 'Harga Reseller' : 'Harga Buyer' ?></span>
        </section>

        <?php if (!empty($products)): ?>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4 items-start">
            <?php foreach ($products as $prod): ?>
            <?php
            $ready = $prod['stock'] > 0;
            $initial = mb_strtoupper(mb_substr($prod['name'], 0, 1));
            $fallback = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" rx="20" fill="#151517"/><text x="48" y="62" font-family="Plus Jakarta Sans,Arial,sans-serif" font-size="36" font-weight="800" fill="#0E9594" text-anchor="middle">' . $initial . '</text></svg>');
            ?>
            <article class="bp-card">
                <?php
                $images = array_values(array_filter((array)($prod['images'] ?? []), static function ($im) {
                    return trim((string)$im) !== '';
                }));
                if (empty($images) && !empty($prod['cover'])) $images = [$prod['cover']];
                if (empty($images)) $images = [$fallback];
                $ready = $prod['stock'] > 0;
                $is_custom_card = (count($prod['packages']) === 1 && ((float)$prod['packages'][0]['price'] <= 1 || stripos((string)$prod['packages'][0]['name'], 'custom') !== false));
                ?>
                <div class="bp-slider" data-slider>
                    <span class="bp-badge<?= $ready ? ' bp-badge--ready' : '' ?>"><?= $ready ? 'Ready' : 'Stok habis' ?></span>
                    <div class="bp-slides">
                        <?php foreach ($images as $idx => $img): ?>
                        <img class="bp-slide<?= $idx === 0 ? ' is-active' : '' ?>" src="<?= htmlspecialchars($img) ?>" alt="Demo <?= htmlspecialchars($prod['name']) ?> <?= $idx + 1 ?>" width="640" height="360" loading="<?= $idx === 0 ? 'eager' : 'lazy' ?>" decoding="async">
                        <?php endforeach; ?>
                    </div>
                    <?php if (count($images) > 1): ?>
                    <button type="button" class="bp-nav bp-nav--prev" data-dir="-1" aria-label="Foto sebelumnya"><i class="fa-solid fa-chevron-left"></i></button>
                    <button type="button" class="bp-nav bp-nav--next" data-dir="1" aria-label="Foto berikutnya"><i class="fa-solid fa-chevron-right"></i></button>
                    <div class="bp-dots">
                        <?php foreach ($images as $idx => $img): ?><button type="button" class="bp-dot<?= $idx === 0 ? ' is-active' : '' ?>" data-i="<?= $idx ?>" aria-label="Foto <?= $idx + 1 ?>"></button><?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <button type="button" class="bp-zoom" data-zoom aria-label="Perbesar foto"><i class="fa-solid fa-expand"></i></button>
                </div>
                <div class="bp-body">
                    <h2 class="bp-name"><?= htmlspecialchars($prod['name']) ?></h2>
                    <?php
                    $desc = trim((string)$prod['description']);
                    if ($desc === '-' || $desc === '') $desc = '';
                    if ($desc === '' && stripos((string)$prod['name'], 'custom') !== false) {
                        $desc = 'Konsultasi & penyesuaian fitur via Admin';
                    }
                    ?>
                    <?php if ($desc !== ''): ?><p class="bp-desc"><?= htmlspecialchars($desc) ?></p><?php endif; ?>

                    <?php if ($is_custom_card): $pkg = $prod['packages'][0]; ?>
                        <?php
                        $price_fmt = 'Harga Custom';
                        $message = ark_wa_fill($wa_template, [
                            'web_name' => $web_name, 'produk' => $prod['name'], 'paket' => 'Paket Custom',
                            'jenis' => 'Bot WA/Telegram', 'qty' => '1', 'role' => $role_label,
                            'harga' => $price_fmt, 'kupon' => '-', 'total' => $price_fmt,
                        ]);
                        $order_url = ark_wa_link($message);
                        ?>
                        <div class="bp-custom">
                            <span class="bp-pkg-price">Harga Custom</span>
                            <span class="bp-custom-note">Konsultasi &amp; penyesuaian fitur via Admin</span>
                        </div>
                        <?php if ($ready): ?>
                        <a class="bp-main-cta" href="<?= htmlspecialchars($order_url) ?>" target="_blank" rel="noopener noreferrer">
                            <i class="fa-brands fa-whatsapp"></i> Konsultasi via WhatsApp
                        </a>
                        <?php else: ?><span class="bp-main-cta bp-main-cta--off">Stok habis</span><?php endif; ?>
                    <?php else: ?>
                        <div class="bp-pkggrid" role="radiogroup" aria-label="Pilih paket <?= htmlspecialchars($prod['name']) ?>">
                            <?php foreach ($prod['packages'] as $pi => $pkg): ?>
                            <?php
                            $pkg_label = trim((string)$pkg['name']);
                            if ($pkg_label === '' || $pkg_label === '-') $pkg_label = 'Paket ' . ($pi + 1);
                            $price_fmt = 'Rp ' . number_format((float)$pkg['price'], 0, ',', '.');
                            $message = ark_wa_fill($wa_template, [
                                'web_name' => $web_name, 'produk' => $prod['name'], 'paket' => $pkg_label,
                                'jenis' => 'Bot WA/Telegram', 'qty' => '1', 'role' => $role_label,
                                'harga' => $price_fmt, 'kupon' => '-', 'total' => $price_fmt,
                            ]);
                            $order_url = ark_wa_link($message);
                            ?>
                            <label class="bp-pkgcard">
                                <input type="radio" name="pkg-<?= (int)$prod['id'] ?>" value="<?= htmlspecialchars($order_url) ?>" data-label="<?= htmlspecialchars($pkg_label . ' · ' . $price_fmt) ?>" <?= $pi === 0 ? 'checked' : '' ?> class="peer sr-only">
                                <span class="bp-pkgcard-in">
                                    <span class="bp-pkgcard-name"><?= htmlspecialchars($pkg_label) ?></span>
                                    <span class="bp-pkgcard-price"><?= $price_fmt ?></span>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php
                        $first = $prod['packages'][0];
                        $first_label = trim((string)$first['name']);
                        if ($first_label === '' || $first_label === '-') $first_label = 'Paket 1';
                        $first_msg = ark_wa_fill($wa_template, [
                            'web_name' => $web_name, 'produk' => $prod['name'], 'paket' => $first_label,
                            'jenis' => 'Bot WA/Telegram', 'qty' => '1', 'role' => $role_label,
                            'harga' => 'Rp ' . number_format((float)$first['price'], 0, ',', '.'),
                            'kupon' => '-', 'total' => 'Rp ' . number_format((float)$first['price'], 0, ',', '.'),
                        ]);
                        ?>
                        <?php if ($ready): ?>
                        <a class="bp-main-cta" data-cta href="<?= htmlspecialchars(ark_wa_link($first_msg)) ?>" target="_blank" rel="noopener noreferrer">
                            <i class="fa-brands fa-whatsapp"></i> Pesan via WhatsApp
                        </a>
                        <?php else: ?><span class="bp-main-cta bp-main-cta--off">Stok habis</span><?php endif; ?>
                    <?php endif; ?>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="bg-[#1E1E20] border border-[#323236] rounded-2xl p-8 text-center max-w-xl">
            <p class="text-sm font-bold">Belum ada produk Bot WA &amp; Telegram.</p>
            <p class="text-xs text-[#A1A1AA] mt-1 leading-relaxed">Admin belum menambahkan produk untuk kategori ini. Hubungi admin lewat WhatsApp untuk permintaan.</p>
            <?php if ($admin_wa_link): ?>
            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center gap-2 mt-4 px-4 py-2.5 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-colors">
                <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Tanya admin
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <script>
    (function () {
        // Slider foto demo per kartu produk.
        document.querySelectorAll('[data-slider]').forEach(function (box) {
            var slides = Array.prototype.slice.call(box.querySelectorAll('.bp-slide'));
            var dots = Array.prototype.slice.call(box.querySelectorAll('.bp-dot'));
            var i = 0;
            function paint(n) {
                if (!slides.length) return;
                i = (n + slides.length) % slides.length;
                slides.forEach(function (img, k) { img.classList.toggle('is-active', k === i); });
                dots.forEach(function (d, k) { d.classList.toggle('is-active', k === i); });
            }
            box.querySelectorAll('.bp-nav').forEach(function (btn) {
                btn.addEventListener('click', function () { paint(i + parseInt(btn.getAttribute('data-dir'), 10)); });
            });
            dots.forEach(function (d) {
                d.addEventListener('click', function () { paint(parseInt(d.getAttribute('data-i'), 10)); });
            });
            var zoom = box.querySelector('[data-zoom]');
            if (zoom) {
                zoom.addEventListener('click', function () {
                    var img = slides[i];
                    if (!img) return;
                    openLightbox(img.getAttribute('src'), img.getAttribute('alt'));
                });
            }
        });

        // Lightbox sederhana.
        var lb = document.getElementById('bpLightbox');
        var lbImg = document.getElementById('bpLightboxImg');
        function openLightbox(src, alt) {
            if (!lb || !lbImg) return;
            lbImg.hidden = false;
            lbImg.src = src;
            lbImg.alt = alt || '';
            lb.classList.add('is-open');
        }
        function closeLightbox() {
            if (!lb) return;
            lb.classList.remove('is-open');
            if (lbImg) {
                lbImg.hidden = true;
                lbImg.removeAttribute('src');
            }
        }
        if (lb) {
            lb.addEventListener('click', function (e) {
                if (e.target === lb || e.target.closest('[data-lb-close]')) closeLightbox();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') closeLightbox();
            });
        }

        // Pemilih paket: satu tombol WhatsApp mengikuti paket terpilih.
        document.querySelectorAll('.bp-card').forEach(function (card) {
            var cta = card.querySelector('[data-cta]');
            var radios = Array.prototype.slice.call(card.querySelectorAll('.bp-pkggrid input[type="radio"]'));
            if (!cta || !radios.length) return;
            radios.forEach(function (r) {
                r.addEventListener('change', function () {
                    if (r.checked) cta.href = r.value;
                });
            });
            card.querySelectorAll('.bp-pkgcard').forEach(function (cardLabel) {
                cardLabel.addEventListener('click', function () {
                    var r = cardLabel.querySelector('input[type="radio"]');
                    if (r) cta.href = r.value;
                });
            });
        });
    })();
    </script>

    <div class="bp-lightbox" id="bpLightbox" role="dialog" aria-modal="true" aria-label="Foto demo">
        <button type="button" class="bp-lightbox-close" data-lb-close aria-label="Tutup"><i class="fa-solid fa-xmark"></i></button>
        <img id="bpLightboxImg" alt="" hidden>
    </div>

</main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <script src="<?= ark_asset('assets/js/media.js') ?>" defer></script>
</body>
</html>
