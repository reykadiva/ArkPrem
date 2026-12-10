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

function arb_price_col($role) {
    return $role === 'reseller' ? 'price_reseller' : 'price_buyer';
}

function arb_sku_row($sku, $onlyActive = true) {
    global $conn;
    $s = mysqli_real_escape_string($conn, (string)$sku);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND ext_id='$s'" . ($onlyActive ? " AND status=1" : '') . " LIMIT 1");
    return $q ? mysqli_fetch_assoc($q) : null;
}

// ------------------------------------------------------------
// Daftar brand
// ------------------------------------------------------------
$brands = [];
$product_count = 0;
if ($ready) {
    $q = mysqli_query($conn, "SELECT brand, COUNT(*) jumlah, MIN(price_buyer) min_buyer, MIN(price_reseller) min_reseller, MAX(image) image
                              FROM arbakti_products WHERE source='topup' AND status=1 AND brand<>''
                              GROUP BY brand ORDER BY brand ASC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $brands[] = $r;
            $product_count += (int)$r['jumlah'];
        }
    }
}

$brand_products = [];
$brand_info = null;
if ($brand !== '' && $ready) {
    $b = mysqli_real_escape_string($conn, $brand);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND status=1 AND brand='$b' ORDER BY price_modal ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $brand_products[] = $r;
    if (empty($brand_products)) $brand = '';
}

$detail = null;
if ($sku !== '' && $ready) {
    $detail = arb_sku_row($sku);
    if ($detail) {
        $brand = (string)$detail['brand'];
    } else {
        $sku = '';
    }
}

if (!function_exists('arb_initial')) {
    function arb_initial($name) {
        return mb_strtoupper(mb_substr(trim((string)$name), 0, 1));
    }
}

$web_name = ark_setting('web_name', 'ArkPrem');
$price_col = arb_price_col($role);
$page_title = $detail ? (string)$detail['name'] : ($brand !== '' ? 'Top Up ' . $brand : 'Top Up Game');
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Top up game otomatis di <?= htmlspecialchars($web_name) ?>. Diamond, voucher, dan paket game lain diproses langsung setelah pembayaran.">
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
        .thumb .initial {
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
        @media (max-width: 767px) {
            .field { font-size: 16px; }
            .card-note { font-size: 12px; }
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
                <i class="fa-solid fa-layer-group text-xs"></i> <span class="hidden sm:inline">Layanan</span>
            </a>
            <?php if ($is_reseller): ?>
            <a href="riwayat.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-clock-rotate-left text-xs"></i> <span class="hidden sm:inline">Riwayat</span>
            </a>
            <?php else: ?>
            <a href="login.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-right-to-bracket text-xs"></i> Login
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
        <span class="text-[#C7C7CE]"><?= htmlspecialchars($brand) ?></span>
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
    <?php $price = (float)$detail[$price_col] > 0 ? (float)$detail[$price_col] : (float)$detail['price_buyer']; ?>
    <?php $needZone = arb_idgame_enabled() ? arb_idgame_needs_zone((string)$detail['ext_id'], (string)$detail['brand'], (string)$detail['name']) : false; ?>
    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_360px] items-start">
        <section class="card p-5 sm:p-6">
            <div class="flex items-center gap-3 mb-4">
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(arb_initial($detail['brand'])) ?></div>
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-[#9A9AA3]"><?= htmlspecialchars($detail['brand']) ?></p>
                    <h1 class="text-lg sm:text-xl font-extrabold leading-tight"><?= htmlspecialchars($detail['name']) ?></h1>
                </div>
            </div>

            <?php if ((string)$detail['note'] !== ''): ?>
            <p class="flex items-start gap-2 text-[12px] text-[#A1A1AA] leading-relaxed mb-4">
                <i class="fa-solid fa-circle-info text-[#0E9594] text-[11px] mt-0.5" aria-hidden="true"></i>
                <span><?= htmlspecialchars($detail['note']) ?></span>
            </p>
            <?php endif; ?>

            <form method="post" action="topup-order.php" class="space-y-4">
                <input type="hidden" name="sku" value="<?= htmlspecialchars($detail['ext_id']) ?>">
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

                <button type="submit" class="btn btn-primary w-full sm:w-auto">
                    Lanjut ke pembayaran <i class="fa-solid fa-arrow-right text-xs"></i>
                </button>
                <p class="text-[11.5px] text-[#8B8B93]">Pembayaran QRIS otomatis, pesanan diproses setelah dana masuk.</p>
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
            <a href="topup.php?brand=<?= urlencode($brand) ?>" class="btn btn-ghost w-full mt-4"><i class="fa-solid fa-arrow-left text-[11px]"></i> Paket lain</a>
        </aside>
    </div>
    <?php elseif ($brand !== ''): ?>
    <!-- DAFTAR PAKET SATU BRAND -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div class="flex items-center gap-3 min-w-0">
            <?php $brandCover = arb_game_cover($brand); ?>
            <?php if ($brandCover !== ''): ?>
            <img src="<?= htmlspecialchars($brandCover) ?>" alt="" width="48" height="68" loading="lazy" class="w-12 h-[68px] rounded-xl object-cover border border-[#323236] shrink-0">
            <?php endif; ?>
            <div class="min-w-0">
                <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight truncate">Top Up <?= htmlspecialchars($brand) ?></h1>
                <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($brand_products) ?> paket tersedia · harga <?= $is_reseller ? 'reseller' : 'buyer' ?></p>
            </div>
        </div>
        <a href="topup.php" class="btn btn-ghost shrink-0"><i class="fa-solid fa-arrow-left text-[11px]"></i> Semua game</a>
    </div>

    <section class="grid gap-3 sm:grid-cols-2">
        <?php foreach ($brand_products as $p): ?>
        <?php $pr = (float)$p[$price_col] > 0 ? (float)$p[$price_col] : (float)$p['price_buyer']; ?>
        <div class="card p-4 flex flex-col gap-3">
            <div>
                <p class="text-[13px] font-bold leading-snug"><?= htmlspecialchars($p['name']) ?></p>
                <?php if ((string)$p['note'] !== ''): ?>
                <p class="text-[11.5px] text-[#8B8B93] mt-1 leading-relaxed"><?= htmlspecialchars((string)$p['note']) ?></p>
                <?php endif; ?>
            </div>
            <div class="mt-auto flex items-center justify-between gap-3">
                <div>
                    <p class="money text-[15px] font-extrabold">Rp <?= number_format($pr, 0, ',', '.') ?></p>
                    <p class="text-[10.5px] font-bold uppercase tracking-wider text-[#8B8B93]"><?= (int)$p['stock'] > 0 ? 'Stok ' . (int)$p['stock'] : 'Siap diproses' ?></p>
                </div>
                <a href="topup.php?brand=<?= urlencode($brand) ?>&amp;sku=<?= urlencode($p['ext_id']) ?>" class="btn btn-primary px-4" aria-label="Beli <?= htmlspecialchars($p['name']) ?>">Beli</a>
            </div>
        </div>
        <?php endforeach; ?>
    </section>
    <?php else: ?>
    <!-- DAFTAR BRAND -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">Top Up Game</h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($brands) ?> game · <?= $product_count ?> paket<span class="hidden sm:inline"> · diproses otomatis 24 jam</span></p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]"></i> Instan</span>
    </div>

    <?php if (empty($brands)): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Katalog game belum tersedia.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1">Admin perlu menjalankan sinkron produk dari panel Arbakti.</p>
    </div>
    <?php else: ?>
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
        <?php foreach ($brands as $b): ?>
        <?php
            $min = $is_reseller ? (float)$b['min_reseller'] : (float)$b['min_buyer'];
            $cover = arb_game_cover($b['brand']);
        ?>
        <a href="topup.php?brand=<?= urlencode($b['brand']) ?>" class="group relative overflow-hidden rounded-2xl border border-[#323236] bg-[#1E1E20] hover:border-[#0E9594] focus-visible:border-[#0E9594] transition-colors">
            <div class="relative aspect-[5/7] bg-[#151517]">
                <?php if ($cover !== ''): ?>
                <img src="<?= htmlspecialchars($cover) ?>" alt="<?= htmlspecialchars($b['brand']) ?>" width="520" height="736" loading="lazy" decoding="async" class="absolute inset-0 w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.04]">
                <?php else: ?>
                <div class="absolute inset-0 flex items-center justify-center">
                    <div class="initial" aria-hidden="true"><?= htmlspecialchars(arb_initial($b['brand'])) ?></div>
                </div>
                <?php endif; ?>
                <div class="absolute inset-x-0 bottom-0 p-2.5 pt-10 bg-gradient-to-t from-[#08080A] via-[#08080A]/90 to-transparent">
                    <p class="text-[12px] font-extrabold leading-snug clamp2" title="<?= htmlspecialchars($b['brand']) ?>"><?= htmlspecialchars($b['brand']) ?></p>
                    <p class="text-[10.5px] text-[#C7C7CE] mt-0.5"><?= (int)$b['jumlah'] ?> paket</p>
                    <p class="money text-[12px] font-extrabold mt-1">Rp <?= number_format($min, 0, ',', '.') ?></p>
                </div>
            </div>
        </a>
        <?php endforeach; ?>
    </div>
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
