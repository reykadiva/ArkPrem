<?php
/**
 * ====================================================================
 * ArkPrem - TOP UP GAME (katalog Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();

$brand = trim((string)($_GET['brand'] ?? ''));
$sku = trim((string)($_GET['sku'] ?? ''));
$region = strtoupper(trim((string)($_GET['region'] ?? '')));

function arb_price_col($role) {
    return $role === 'reseller' ? 'price_reseller' : 'price_buyer';
}

function arb_sku_row($sku, $onlyActive = true) {
    global $conn;
    $s = mysqli_real_escape_string($conn, (string)$sku);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND ext_id='$s'" . ($onlyActive ? " AND status=1" : '') . " LIMIT 1");
    return $q ? mysqli_fetch_assoc($q) : null;
}

function arb_row_price($row, $price_col) {
    $p = (float)($row[$price_col] ?? 0);
    if ($p <= 0) $p = (float)($row['price_buyer'] ?? 0);
    return $p;
}

if (!function_exists('arb_note_text')) {
    /** Catatan produk yang kosong atau hanya mengulang nama produk tidak ditampilkan. */
    function arb_note_text($note, $name = '') {
        $note = trim((string)$note);
        if ($note === '' || $note === '-' || $note === '—') return '';
        $name = trim((string)$name);
        if ($name !== '' && mb_strtolower($note) === mb_strtolower($name)) return '';
        return $note;
    }
}

if (!function_exists('arb_initial')) {
    function arb_initial($name) {
        return mb_strtoupper(mb_substr(trim((string)$name), 0, 1));
    }
}

$web_name = ark_setting('web_name', 'ArkPrem');
$price_col = arb_price_col($role);

$detail = null;
if ($sku !== '' && $ready) {
    $detail = arb_sku_row($sku);
    if ($detail) {
        $brand = (string)$detail['brand'];
    } else {
        $sku = '';
    }
}

// ------------------------------------------------------------
// Daftar paket satu brand beserta pengelompokan region
// ------------------------------------------------------------
$brand_products = [];
$regions = [];
$region_active = '';
$brand_all_count = 0;
if (!$detail && $brand !== '' && $ready) {
    $b = mysqli_real_escape_string($conn, $brand);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND status=1 AND brand='$b' ORDER BY price_modal ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $brand_products[] = $r;
    if (empty($brand_products)) {
        $brand = '';
    } else {
        $brand_all_count = count($brand_products);
        $regions = arb_region_list($brand_products, $price_col);
        if ($region !== '' && !isset($regions[$region])) $region = '';
        $region_active = $region;
        if ($region_active !== '') $brand_products = arb_region_filter($brand_products, $region_active);
    }
}
$brand_total = 0;
$brand_min = 0.0;
$brand_min_any = 0.0;
foreach ($brand_products as $p) {
    $brand_total++;
    $pr = arb_row_price($p, $price_col);
    if ($pr <= 0) continue;
    if ($brand_min_any <= 0 || $pr < $brand_min_any) $brand_min_any = $pr;
    if (arb_region_is_checker((string)$p['name'])) continue;
    if ($brand_min <= 0 || $pr < $brand_min) $brand_min = $pr;
}
if ($brand_min <= 0) $brand_min = $brand_min_any;

// ------------------------------------------------------------
// Daftar game untuk halaman depan
// ------------------------------------------------------------
$games = [];
$product_count = 0;
if (!$detail && $brand === '' && $ready) {
    $rows_by_brand = [];
    $q = mysqli_query($conn, "SELECT brand, name, price_buyer, price_reseller FROM arbakti_products
                              WHERE source='topup' AND status=1 AND brand<>'' ORDER BY brand ASC, price_modal ASC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) $rows_by_brand[(string)$r['brand']][] = $r;
    }
    foreach ($rows_by_brand as $gb => $rows) {
        $game_regions = arb_region_list($rows, $price_col);
        $min = 0.0;
        $min_any = 0.0;
        foreach ($rows as $r) {
            $pr = arb_row_price($r, $price_col);
            if ($pr <= 0) continue;
            if ($min_any <= 0 || $pr < $min_any) $min_any = $pr;
            if (arb_region_is_checker((string)$r['name'])) continue;
            if ($min <= 0 || $pr < $min) $min = $pr;
        }
        if ($min <= 0) $min = $min_any;
        $real_regions = 0;
        foreach ($game_regions as $code => $info) {
            if ($code !== 'UMUM') $real_regions++;
        }
        $picker = null;
        if ($real_regions >= 2) {
            $list = [];
            foreach ($game_regions as $code => $info) {
                $list[] = [
                    'code'  => $code,
                    'label' => $info['label'],
                    'count' => (int)$info['count'],
                    'min'   => (int)round((float)$info['min']),
                    'href'  => 'topup.php?brand=' . urlencode($gb) . '&region=' . urlencode($code),
                ];
            }
            $picker = [
                'brand'   => $gb,
                'all'     => 'topup.php?brand=' . urlencode($gb),
                'regions' => $list,
            ];
        }
        $games[] = [
            'brand'   => $gb,
            'jumlah'  => count($rows),
            'min'     => $min,
            'regions' => $game_regions,
            'picker'  => $picker,
        ];
        $product_count += count($rows);
    }
}

$page_title = $detail
    ? (string)$detail['name']
    : ($brand !== '' ? 'Top Up ' . $brand . ($region_active !== '' ? ' ' . arb_region_label($region_active) : '') : 'Top Up Game');
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Top up game otomatis di <?= htmlspecialchars($web_name) ?>. Diamond dan paket game diproses langsung setelah pembayaran QRIS masuk.">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        :root { color-scheme: dark; }
        body { background: #121212; color: #fff; font-family: 'Plus Jakarta Sans', system-ui, sans-serif; }
        .card { background: #1E1E20; border: 1px solid #323236; border-radius: 16px; }
        .thumb { background: #151517; border-bottom: 1px solid #323236; }
        .thumb .initial,
        .initial {
            width: 56px; height: 56px; border-radius: 14px; display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: 22px; color: #5EEAD4; background: rgba(14, 149, 148, .12); border: 1px solid rgba(14, 149, 148, .4);
        }
        .chip { display: inline-flex; align-items: center; gap: 5px; padding: 3px 8px; border-radius: 7px; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
        .chip-live { background: rgba(14, 149, 148, .16); color: #5EEAD4; border: 1px solid rgba(17, 94, 89, .9); }
        .chip-mute { background: #27272A; color: #C7C7CE; border: 1px solid #3F3F46; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 0 18px; border-radius: 11px; font-size: 13px; font-weight: 800; border: 1px solid transparent; cursor: pointer; }
        .btn-primary { background: #0B7B7A; color: #fff; }
        .btn-primary:hover { background: #096A69; }
        .btn-ghost { background: #232326; color: #E4E4E7; border-color: #34343A; }
        .btn-ghost:hover { background: #2C2C30; }
        .field { width: 100%; background: #151517; border: 1px solid #34343A; border-radius: 11px; padding: 12px 14px; font-size: 14px; color: #fff; }
        .field:focus { outline: none; border-color: #0E9594; }
        .prod { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 14px; border-bottom: 1px solid #27272A; }
        .prod:last-child { border-bottom: 0; }
        .money { font-variant-numeric: tabular-nums; }
        .clamp2 { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        a:focus-visible, button:focus-visible { outline: 2px solid #5EEAD4; outline-offset: 2px; }

        /* ---------- kartu game ---------- */
        .game-card {
            position: relative; display: block; overflow: hidden; border-radius: 16px;
            border: 1px solid #323236; background: #1E1E20; text-align: left; width: 100%;
            transition: border-color .18s ease, transform .18s ease;
        }
        .game-card .cover {
            display: block; width: 100%; height: auto; aspect-ratio: 5 / 7; object-fit: cover;
            transition: transform .35s cubic-bezier(.2,.7,.2,1);
        }
        .game-card .cover-empty { aspect-ratio: 5 / 7; display: grid; place-items: center; background: #151517; }
        .game-card:hover { border-color: #0E9594; }
        .game-badge {
            position: absolute; top: 8px; right: 8px; display: inline-flex; align-items: center; gap: 4px;
            padding: 4px 8px; border-radius: 8px; font-size: 10px; font-weight: 800; letter-spacing: .04em;
            color: #E9E9EE; background: rgba(8, 8, 10, .78); border: 1px solid rgba(63, 63, 70, .9);
        }
        .game-badge i { font-size: 9px; color: #5EEAD4; }
        .card-veil {
            position: absolute; inset-inline: 0; bottom: 0; padding: 46px 12px 12px;
            background: linear-gradient(to top, #08080A 0%, #08080A 58%, rgba(8, 8, 10, .86) 80%, rgba(8, 8, 10, 0) 100%);
        }

        /* ---------- hero game ---------- */
        .hero { position: relative; overflow: hidden; border: 1px solid #323236; border-radius: 20px; background: #17171A; }
        .hero-bg {
            position: absolute; inset: -12%; background-position: center; background-size: cover;
            opacity: .26; filter: blur(16px) saturate(1.05); pointer-events: none;
        }
        .hero-shade {
            position: absolute; inset: 0; pointer-events: none;
            background:
                linear-gradient(100deg, rgba(18, 18, 18, .94) 0%, rgba(18, 18, 18, .88) 36%, rgba(18, 18, 18, .58) 64%, rgba(18, 18, 18, .26) 100%),
                radial-gradient(130% 100% at 8% 0%, rgba(14, 149, 148, .16), transparent 56%),
                linear-gradient(180deg, rgba(18, 18, 18, 0) 0%, rgba(18, 18, 18, .45) 58%, #121212 100%);
        }
        .hero-inner {
            position: relative; display: grid; grid-template-columns: 116px minmax(0, 1fr);
            gap: 16px; padding: 16px;
        }
        .hero-art { position: relative; align-self: center; border-radius: 14px; overflow: hidden; border: 1px solid rgba(63, 63, 70, .85); background: #151517; }
        .hero-art img { display: block; width: 100%; height: auto; aspect-ratio: 5 / 7; object-fit: cover; }
        .hero-copy { min-width: 0; align-self: center; }
        .hero-kicker { font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .14em; color: #8FB9B7; }
        .hero-title { font-size: 22px; line-height: 1.12; font-weight: 800; letter-spacing: -.02em; margin-top: 2px; }
        .hero-stats { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 8px; }
        .hero-stat { font-size: 11.5px; font-weight: 700; color: #C7C7CE; }
        .hero-stat span { color: #fff; font-weight: 800; }
        .hero-note { font-size: 11.5px; line-height: 1.55; color: #9A9AA3; margin-top: 8px; }
        .hero-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .hero-in { animation: heroIn .42s cubic-bezier(.2,.8,.2,1) both; }
        .hero-in-2 { animation-delay: .06s; }
        @keyframes heroIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
        @media (hover: hover) {
            .hero:hover .hero-bg { transform: scale(1.04); }
            .hero-bg { transition: transform .7s ease; }
            .game-card:hover { transform: translateY(-2px); }
            .game-card:hover .cover { transform: scale(1.035); }
        }

        /* ---------- bar region ---------- */
        .region-bar { display: flex; gap: 8px; overflow-x: auto; padding: 2px 2px 4px; scrollbar-width: none; -ms-overflow-style: none; }
        .region-bar::-webkit-scrollbar { display: none; }
        .region-chip {
            flex: 0 0 auto; display: inline-flex; align-items: center; gap: 6px; min-height: 44px;
            padding: 0 14px; border-radius: 11px; border: 1px solid #34343A; background: #1E1E20;
            color: #E4E4E7; font-size: 12.5px; font-weight: 700; cursor: pointer;
            transition: border-color .15s ease, background .15s ease;
        }
        .region-chip:hover { border-color: #5EEAD4; }
        .region-chip .n { font-size: 10.5px; font-weight: 800; color: #9A9AA3; }
        .region-chip[aria-current="true"] { background: #0B7B7A; border-color: #0E9594; color: #fff; }
        .region-chip[aria-current="true"] .n { color: #CFFAF6; }

        /* ---------- kartu paket ---------- */
        .pack { transition: border-color .16s ease, background .16s ease; }
        @media (hover: hover) { .pack:hover { border-color: #3F6F6E; background: #202024; } }

        /* ---------- dialog region ---------- */
        .region-dialog {
            width: min(480px, calc(100vw - 24px)); max-height: min(78vh, 600px); padding: 0;
            border: 1px solid #323236; border-radius: 18px; background: #1A1A1D; color: #fff;
            overflow: hidden;
        }
        .region-dialog[open] { display: flex; flex-direction: column; animation: dialogIn .2s ease both; }
        .region-dialog::backdrop { background: rgba(8, 8, 10, .74); }
        @keyframes dialogIn { from { opacity: 0; transform: translateY(10px) scale(.99); } to { opacity: 1; transform: none; } }
        .region-head { display: flex; align-items: flex-start; gap: 12px; padding: 16px 18px 10px; border-bottom: 1px solid #26262A; }
        .region-head h2 { font-size: 16px; font-weight: 800; line-height: 1.2; }
        .region-head p { font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .12em; color: #8FB9B7; }
        .region-close {
            margin-left: auto; flex: 0 0 auto; display: grid; place-items: center; width: 44px; height: 44px;
            border-radius: 11px; border: 1px solid #34343A; background: #232326; color: #E4E4E7; cursor: pointer;
        }
        .region-close:hover { background: #2C2C30; }
        .region-body { padding: 10px; flex: 1 1 auto; min-height: 0; overflow-y: auto; }
        .region-row {
            display: flex; align-items: center; gap: 12px; min-height: 52px; padding: 8px 10px;
            border-radius: 12px; border: 1px solid transparent;
        }
        .region-row:hover { background: #232326; border-color: #34343A; }
        .region-code {
            flex: 0 0 auto; width: 46px; height: 28px; display: grid; place-items: center; border-radius: 7px;
            background: #151517; border: 1px solid #34343A; color: #5EEAD4;
            font-size: 10px; font-weight: 800; letter-spacing: .06em;
        }
        .region-text { min-width: 0; }
        .region-name { display: block; font-size: 13px; font-weight: 700; color: #fff; }
        .region-meta { display: block; font-size: 11px; color: #9A9AA3; margin-top: 1px; }
        .region-foot { padding: 12px 18px 14px; border-top: 1px solid #26262A; }
        .region-foot a { display: inline-flex; align-items: center; gap: 6px; min-height: 44px; color: #5EEAD4; font-size: 12px; font-weight: 700; }
        .region-foot a:hover { color: #A7F3EE; }
        .region-foot p { font-size: 11px; color: #8B8B93; margin-top: 2px; line-height: 1.5; }

        .pay-row { display: flex; align-items: center; gap: 10px; border-radius: 12px; background: #151517; border: 1px solid #34343A; padding: 12px 14px; }
        .pay-row i { color: #5EEAD4; font-size: 18px; }
        .pay-row b { font-size: 12.5px; font-weight: 800; }
        .pay-row span { display: block; font-size: 11px; color: #9A9AA3; margin-top: 1px; line-height: 1.5; }

        @media (min-width: 640px) {
            .hero-inner { grid-template-columns: 176px minmax(0, 1fr); gap: 22px; padding: 20px; }
            .hero-title { font-size: 30px; }
            .hero-note { font-size: 12.5px; }
        }
        @media (min-width: 1024px) {
            .hero-inner { grid-template-columns: 208px minmax(0, 1fr); gap: 26px; padding: 24px; }
            .hero-title { font-size: 34px; }
            .region-bar { flex-wrap: wrap; overflow: visible; }
        }
        @media (max-width: 639px) {
            .field { font-size: 16px; }
            .card-note { font-size: 12px; }
            .hero-inner { grid-template-columns: 132px minmax(0, 1fr); gap: 14px; padding: 14px; }
            .hero-title { font-size: 20px; }
            .hero-stats { gap: 4px 10px; margin-top: 6px; }
            .hero-stat { font-size: 11px; }
            .hero-note { font-size: 11px; margin-top: 6px; }
            .hero-actions { display: grid; grid-template-columns: 1fr; gap: 8px; margin-top: 10px; }
            .hero-actions .btn { width: 100%; }
            .region-dialog {
                width: 100%; max-width: 100%; max-height: 88vh; margin: auto 0 0;
                border-radius: 18px 18px 0 0; border-bottom: 0;
            }
        }
        @media (prefers-reduced-motion: reduce) {
            .hero-in, .region-dialog[open], .game-card, .game-card .cover, .hero-bg { animation: none !important; transition: none !important; }
            .hero:hover .hero-bg { transform: none; }
        }
    </style>
</head>
<body class="min-h-screen flex flex-col">

<header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-2">
        <a href="index.php" class="flex items-center gap-2 shrink-0" aria-label="ArkPrem Home">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain">
        </a>
        <div class="flex items-center gap-2">
            <a href="index.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i> <span class="hidden sm:inline">Layanan</span>
            </a>
            <?php if ($is_reseller): ?>
            <a href="riwayat.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i> <span class="hidden sm:inline">Riwayat</span>
            </a>
            <?php else: ?>
            <a href="login.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-right-to-bracket text-xs" aria-hidden="true"></i> Login
            </a>
            <?php endif; ?>
        </div>
    </div>
</header>

<main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10">

    <nav class="text-[11.5px] font-bold text-[#9A9AA3] mb-3" aria-label="Breadcrumb">
        <a href="index.php" class="hover:text-white">Layanan</a>
        <span class="mx-1.5">/</span>
        <?php if ($brand !== ''): ?>
        <a href="topup.php" class="hover:text-white">Top Up Game</a>
        <span class="mx-1.5">/</span>
        <span class="text-[#C7C7CE]"><?= htmlspecialchars($brand) ?><?= $region_active !== '' ? ' · ' . htmlspecialchars(arb_region_label($region_active)) : '' ?></span>
        <?php else: ?>
        <span class="text-[#C7C7CE]">Top Up Game</span>
        <?php endif; ?>
    </nav>

    <?php if (!$ready): ?>
    <div class="card p-6 max-w-xl">
        <h1 class="text-lg font-extrabold mb-1">Top up belum tersambung</h1>
        <p class="text-[13px] text-[#A1A1AA] leading-relaxed">Admin belum mengaktifkan supplier Arbakti. Coba lagi nanti atau hubungi admin.</p>
        <a href="index.php" class="btn btn-ghost mt-4">Kembali ke layanan</a>
    </div>
    <?php elseif ($detail): ?>
    <!-- DETAIL PRODUK -->
    <?php
        $price = arb_row_price($detail, $price_col);
        $needZone = arb_idgame_enabled() ? arb_idgame_needs_zone((string)$detail['ext_id'], (string)$detail['brand'], (string)$detail['name']) : false;
        $detailCover = arb_game_cover((string)$detail['brand']);
        $detailRegion = arb_region_from_name((string)$detail['name'], (string)$detail['brand']);
        $detailNote = arb_note_text($detail['note'], $detail['name']);
        $brandBack = 'topup.php?brand=' . urlencode($brand) . ($region !== '' ? '&region=' . urlencode($region) : '');
    ?>
    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_360px] items-start">
        <section class="card p-5 sm:p-6">
            <div class="flex items-start gap-3 mb-4">
                <?php if ($detailCover !== ''): ?>
                <img src="<?= htmlspecialchars($detailCover) ?>" alt="" width="48" height="68" class="w-12 h-[68px] rounded-xl object-cover border border-[#323236] shrink-0">
                <?php else: ?>
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(arb_initial($detail['brand'])) ?></div>
                <?php endif; ?>
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-[#9A9AA3]">
                        <?= htmlspecialchars($detail['brand']) ?><?php if ($detailRegion !== 'UMUM'): ?> · <?= htmlspecialchars(arb_region_label($detailRegion)) ?><?php endif; ?>
                    </p>
                    <h1 class="text-lg sm:text-xl font-extrabold leading-tight"><?= htmlspecialchars($detail['name']) ?></h1>
                </div>
            </div>

            <?php if ($detailNote !== ''): ?>
            <p class="flex items-start gap-2 text-[12px] text-[#A1A1AA] leading-relaxed mb-4">
                <i class="fa-solid fa-circle-info text-[#0E9594] text-[11px] mt-0.5" aria-hidden="true"></i>
                <span><?= htmlspecialchars($detailNote) ?></span>
            </p>
            <?php endif; ?>

            <form method="post" action="topup-order.php" class="space-y-4">
                <input type="hidden" name="sku" value="<?= htmlspecialchars($detail['ext_id']) ?>">
                <input type="hidden" name="brand" value="<?= htmlspecialchars($brand) ?>">
                <input type="hidden" name="region" value="<?= htmlspecialchars($region) ?>">
                <?php if (!empty($_GET['err'])): ?>
                <div class="rounded-xl px-4 py-3 text-[12.5px] font-semibold bg-red-500/10 border border-red-500/30 text-red-200">
                    <?= htmlspecialchars((string)$_GET['err']) ?>
                </div>
                <?php endif; ?>

                <div>
                    <label class="block text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1.5" for="target">Tujuan / ID akun game</label>
                    <input id="target" name="target" class="field" required minlength="3" maxlength="40" inputmode="numeric" placeholder="<?= $needZone ? 'Contoh: 12345678 1234' : 'Contoh: 12345678' ?>" value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    <p class="text-[11.5px] text-[#8B8B93] mt-1.5"><?= $needZone ? 'Game ini memakai Zone ID. Tulis ID lalu Zone dipisah spasi, contoh 12345678 1234.' : 'Masukkan ID game sesuai petunjuk produk. Salah ID bukan tanggung jawab toko.' ?></p>
                </div>

                <div class="flex items-center justify-between gap-3 rounded-xl bg-[#151517] border border-[#34343A] p-3.5">
                    <div>
                        <p class="text-[11px] font-bold uppercase tracking-widest text-[#9A9AA3]">Total bayar</p>
                        <p class="money text-xl font-extrabold">Rp <?= number_format($price, 0, ',', '.') ?></p>
                    </div>
                    <span class="chip <?= $is_reseller ? 'chip-live' : 'chip-mute' ?>"><?= $is_reseller ? 'Harga reseller' : 'Harga buyer' ?></span>
                </div>

                <div class="pay-row">
                    <i class="fa-solid fa-qrcode" aria-hidden="true"></i>
                    <div>
                        <b>QRIS</b>
                        <span>Semua bank dan e-wallet. Kode bayar muncul di invoice setelah pesanan dibuat.</span>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary w-full sm:w-auto">
                    Lanjut ke pembayaran <i class="fa-solid fa-arrow-right text-xs" aria-hidden="true"></i>
                </button>
            </form>
        </section>

        <aside class="card p-5">
            <h2 class="text-[12px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-3">Cara order</h2>
            <ol class="space-y-2.5 text-[12.5px] text-[#C7C7CE] leading-relaxed list-decimal list-inside">
                <li>Isi ID akun game dengan benar.</li>
                <li>Bayar tagihan QRIS yang muncul di halaman invoice.</li>
                <li>Pesanan diproses otomatis setelah pembayaran terverifikasi.</li>
                <li>Hasil atau bukti transaksi tampil di halaman invoice.</li>
            </ol>
            <a href="<?= htmlspecialchars($brandBack) ?>" class="btn btn-ghost w-full mt-4"><i class="fa-solid fa-arrow-left text-[11px]" aria-hidden="true"></i> Paket lain</a>
        </aside>
    </div>
    <?php elseif ($brand !== ''): ?>
    <!-- HALAMAN GAME -->
    <?php
        $cover = arb_game_cover($brand);
        $region_total = arb_region_real_count($regions);
        $showRegions = count($regions) > 1;
        $baseBrand = 'topup.php?brand=' . urlencode($brand);
    ?>
    <section class="hero">
        <?php if ($cover !== ''): ?>
        <div class="hero-bg" style="background-image:url('<?= htmlspecialchars($cover) ?>')" aria-hidden="true"></div>
        <?php endif; ?>
        <div class="hero-shade" aria-hidden="true"></div>
        <div class="hero-inner">
            <div class="hero-art hero-in">
                <?php if ($cover !== ''): ?>
                <img src="<?= htmlspecialchars($cover) ?>" alt="Artwork <?= htmlspecialchars($brand) ?>" width="520" height="736" fetchpriority="high" decoding="async">
                <?php else: ?>
                <div class="cover-empty" aria-hidden="true"><div class="initial"><?= htmlspecialchars(arb_initial($brand)) ?></div></div>
                <?php endif; ?>
            </div>
            <div class="hero-copy hero-in hero-in-2">
                <p class="hero-kicker">Top up game</p>
                <h1 class="hero-title">Top Up <?= htmlspecialchars($brand) ?></h1>
                <div class="hero-stats">
                    <span class="hero-stat"><span><?= (int)$brand_total ?></span> paket</span>
                    <span class="hero-stat">mulai <span>Rp <?= number_format($brand_min, 0, ',', '.') ?></span></span>
                    <?php if ($region_total > 1): ?>
                    <span class="hero-stat"><span><?= (int)$region_total ?></span> region</span>
                    <?php endif; ?>
                </div>
                <p class="hero-note">Pilih paket, isi ID akun, lalu bayar pakai QRIS. Pesanan diproses otomatis setelah dana masuk.</p>
                <div class="hero-actions">
                    <a href="#paket" class="btn btn-primary">Lihat paket</a>
                    <a href="topup.php" class="btn btn-ghost"><i class="fa-solid fa-arrow-left text-[11px]" aria-hidden="true"></i> Ganti game</a>
                </div>
            </div>
        </div>
    </section>

    <?php if ($showRegions): ?>
    <section class="mt-5" aria-labelledby="regionBarTitle">
        <div class="flex items-center justify-between gap-3 mb-2">
            <h2 id="regionBarTitle" class="text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3]">Region</h2>
            <p class="text-[11px] text-[#8B8B93]">Pilih sesuai server akun</p>
        </div>
        <div class="region-bar">
            <a href="<?= htmlspecialchars($baseBrand) ?>" class="region-chip" <?= $region_active === '' ? 'aria-current="true"' : '' ?>>
                Semua <span class="n"><?= (int)$brand_all_count ?></span>
            </a>
            <?php foreach ($regions as $code => $info): ?>
            <?php if ((int)$info['count'] === 0) continue; ?>
            <a href="<?= htmlspecialchars($baseBrand . '&region=' . urlencode($code)) ?>" class="region-chip" <?= $region_active === $code ? 'aria-current="true"' : '' ?>>
                <?= htmlspecialchars($info['label']) ?> <span class="n"><?= (int)$info['count'] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="mt-6" id="paket" aria-labelledby="paketTitle">
        <div class="flex items-end justify-between gap-3 mb-3">
            <div>
                <h2 id="paketTitle" class="text-lg sm:text-xl font-extrabold tracking-tight leading-tight">
                    <?= $region_active !== '' ? 'Paket ' . htmlspecialchars(arb_region_label($region_active)) : 'Semua paket' ?>
                </h2>
                <p class="text-[12px] text-[#A1A1AA] mt-0.5"><?= (int)$brand_total ?> paket · harga <?= $is_reseller ? 'reseller' : 'buyer' ?><?php if ($region_active === ''): ?> · region tertulis di tiap paket<?php endif; ?></p>
            </div>
        </div>

        <?php if (empty($brand_products)): ?>
        <div class="card p-6">
            <p class="text-[13px] font-bold">Belum ada paket untuk region ini.</p>
            <a href="<?= htmlspecialchars($baseBrand) ?>" class="btn btn-ghost mt-3">Lihat semua paket</a>
        </div>
        <?php else: ?>
        <div class="grid gap-3 sm:grid-cols-2">
            <?php foreach ($brand_products as $p): ?>
            <?php
                $pr = arb_row_price($p, $price_col);
                $pRegion = arb_region_from_name((string)$p['name'], (string)$p['brand']);
                $pNote = arb_note_text($p['note'], $p['name']);
                $skuUrl = $baseBrand . '&sku=' . urlencode((string)$p['ext_id']) . ($region_active !== '' ? '&region=' . urlencode($region_active) : '');
            ?>
            <div class="card pack p-4 flex flex-col gap-3">
                <div>
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-[13px] font-bold leading-snug"><?= htmlspecialchars((string)$p['name']) ?></p>
                        <?php if ($region_active === '' && $pRegion !== 'UMUM'): ?>
                        <span class="chip chip-mute shrink-0"><?= htmlspecialchars(arb_region_label($pRegion)) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($pNote !== ''): ?>
                    <p class="text-[11.5px] text-[#8B8B93] mt-1 leading-relaxed"><?= htmlspecialchars($pNote) ?></p>
                    <?php endif; ?>
                </div>
                <div class="mt-auto flex items-center justify-between gap-3">
                    <div>
                        <p class="money text-[15px] font-extrabold">Rp <?= number_format($pr, 0, ',', '.') ?></p>
                        <p class="text-[10.5px] font-bold uppercase tracking-wider text-[#8B8B93]"><?= (int)$p['stock'] > 0 ? 'Stok ' . (int)$p['stock'] : 'Siap diproses' ?></p>
                    </div>
                    <a href="<?= htmlspecialchars($skuUrl) ?>" class="btn btn-primary px-4" aria-label="Beli <?= htmlspecialchars((string)$p['name']) ?>">Beli</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <script>
    (function () {
        const bar = document.querySelector('.region-bar');
        if (!bar) return;
        const active = bar.querySelector('[aria-current="true"]');
        if (!active) return;
        const offset = active.getBoundingClientRect().left - bar.getBoundingClientRect().left;
        if (offset > 8) bar.scrollLeft = offset - 12;
    })();
    </script>
    <?php else: ?>
    <!-- DAFTAR GAME -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">Top Up Game</h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($games) ?> game · <?= (int)$product_count ?> paket<span class="hidden sm:inline"> · diproses otomatis 24 jam</span></p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]" aria-hidden="true"></i> Instan</span>
    </div>

    <?php if (empty($games)): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Katalog game belum tersedia.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1">Admin perlu menjalankan sinkron produk dari panel Arbakti.</p>
    </div>
    <?php else: ?>
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
        <?php foreach ($games as $g): ?>
        <?php
            $cover = arb_game_cover($g['brand']);
            $realRegions = 0;
            foreach ($g['regions'] as $code => $info) if ($code !== 'UMUM') $realRegions++;
            $pickerJson = $g['picker'] ? htmlspecialchars(json_encode($g['picker'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') : '';
        ?>
        <a href="topup.php?brand=<?= urlencode($g['brand']) ?>"
           class="game-card"
           <?= $g['picker'] ? 'data-region-picker="' . $pickerJson . '"' : '' ?>
           aria-label="Top up <?= htmlspecialchars($g['brand']) ?><?= $realRegions > 1 ? ', pilih region dulu' : '' ?>">
            <div class="relative bg-[#151517]">
                <?php if ($cover !== ''): ?>
                <img src="<?= htmlspecialchars($cover) ?>" alt="Artwork <?= htmlspecialchars($g['brand']) ?>" width="520" height="736" loading="lazy" decoding="async" class="cover">
                <?php else: ?>
                <div class="cover-empty">
                    <div class="initial" aria-hidden="true"><?= htmlspecialchars(arb_initial($g['brand'])) ?></div>
                </div>
                <?php endif; ?>
                <?php if ($realRegions > 1): ?>
                <span class="game-badge"><i class="fa-solid fa-globe" aria-hidden="true"></i> <?= (int)$realRegions ?> region</span>
                <?php endif; ?>
                <div class="card-veil">
                    <p class="text-[12px] font-extrabold leading-snug clamp2" title="<?= htmlspecialchars($g['brand']) ?>"><?= htmlspecialchars($g['brand']) ?></p>
                    <p class="text-[10.5px] text-[#C7C7CE] mt-0.5"><?= (int)$g['jumlah'] ?> paket</p>
                    <p class="money text-[12px] font-extrabold mt-1">Rp <?= number_format((float)$g['min'], 0, ',', '.') ?></p>
                </div>
            </div>
        </a>
        <?php endforeach; ?>
    </div>

    <?php
        $pickers = 0;
        foreach ($games as $g) if ($g['picker'] !== null) $pickers++;
    ?>
    <?php if ($pickers > 0): ?>
    <dialog id="regionPicker" class="region-dialog" aria-labelledby="regionPickerTitle">
        <div class="region-head">
            <div class="min-w-0">
                <p>Pilih region</p>
                <h2 id="regionPickerTitle">Region</h2>
            </div>
            <button type="button" class="region-close" id="regionPickerClose" aria-label="Tutup pilihan region">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <div class="region-body">
            <nav id="regionPickerList" aria-label="Daftar region"></nav>
        </div>
        <div class="region-foot">
            <a id="regionPickerAll" href="topup.php">Lihat semua paket</a>
            <p>Pilih region sesuai server akun game. Paket Umum untuk pembelian tanpa keterangan region.</p>
        </div>
    </dialog>
    <script>
    (function () {
        const dlg = document.getElementById('regionPicker');
        if (!dlg || typeof dlg.showModal !== 'function') return;

        const list = document.getElementById('regionPickerList');
        const title = document.getElementById('regionPickerTitle');
        const allLink = document.getElementById('regionPickerAll');
        const rupiah = new Intl.NumberFormat('id-ID');

        function makeRow(item) {
            const a = document.createElement('a');
            a.className = 'region-row';
            a.href = item.href;

            const code = document.createElement('span');
            code.className = 'region-code';
            code.textContent = item.code === 'UMUM' ? 'UMUM' : item.code;

            const text = document.createElement('span');
            text.className = 'region-text';

            const name = document.createElement('span');
            name.className = 'region-name';
            name.textContent = item.label;
            const meta = document.createElement('span');
            meta.className = 'region-meta';
            meta.textContent = item.count + ' paket' + (item.min > 0 ? ' · mulai Rp ' + rupiah.format(item.min) : '');
            text.appendChild(name);
            text.appendChild(meta);

            a.appendChild(code);
            a.appendChild(text);
            return a;
        }

        document.querySelectorAll('[data-region-picker]').forEach(function (card) {
            card.addEventListener('click', function (ev) {
                if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
                let data;
                try { data = JSON.parse(card.getAttribute('data-region-picker')); } catch (e) { return; }
                if (!data || !data.regions) return;
                ev.preventDefault();
                title.textContent = 'Top up ' + data.brand;
                list.replaceChildren();
                data.regions.forEach(function (r) { list.appendChild(makeRow(r)); });
                if (allLink) allLink.href = data.all;
                dlg.showModal();
            });
        });

        document.getElementById('regionPickerClose').addEventListener('click', function () {
            dlg.close();
        });

        dlg.addEventListener('click', function (ev) {
            if (ev.target === dlg) dlg.close();
        });
    })();
    </script>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>

</main>

<footer class="bg-[#1E1E20] border-t border-[#323236] mt-auto">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 py-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <p class="text-[11.5px] text-[#8B8B93]">&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</p>
        <div class="flex flex-wrap items-center gap-3 text-[11.5px] font-semibold text-[#C7C7CE]">
            <a href="index.php" class="hover:text-white">Layanan</a>
            <a href="appspremium.php" class="hover:text-white">Apps Premium</a>
            <a href="botwa.php" class="hover:text-white">Bot WA</a>
        </div>
    </div>
</footer>
</body>
</html>
