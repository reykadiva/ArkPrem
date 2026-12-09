<?php
/**
 * ====================================================================
 * ArkPrem - AKUN PREMIUM (stok Arbakti)
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/arbakti.php';
arb_migrate();

$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$price_col = $is_reseller ? 'price_reseller' : 'price_buyer';

$rows = [];
if ($ready) {
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='premium' AND status=1 ORDER BY brand ASC, price_buyer ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
}

$grouped = [];
foreach ($rows as $r) {
    $key = (string)$r['brand'] !== '' ? (string)$r['brand'] : (string)$r['name'];
    if (!isset($grouped[$key])) $grouped[$key] = ['name' => $key, 'image' => (string)$r['image'], 'items' => []];
    if ($grouped[$key]['image'] === '' && (string)$r['image'] !== '') $grouped[$key]['image'] = (string)$r['image'];
    $grouped[$key]['items'][] = $r;
}

$web_name = ark_setting('web_name', 'ArkPrem');
$err = (string)($_GET['err'] ?? '');
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Akun Premium - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Akun premium siap pakai di <?= htmlspecialchars($web_name) ?>. Stok harian, pengiriman otomatis setelah pembayaran.">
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
        .thumb { background: #151517; border-bottom: 1px solid #323236; display: flex; align-items: center; justify-content: center; height: 7rem; }
        .thumb .initial { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 20px; color: #5EEAD4; background: rgba(14,149,148,.12); border: 1px solid rgba(14,149,148,.4); }
        .chip { display: inline-flex; align-items: center; gap: 5px; padding: 3px 8px; border-radius: 7px; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
        .chip-live { background: rgba(14,149,148,.16); color: #5EEAD4; border: 1px solid rgba(17,94,89,.9); }
        .chip-mute { background: #27272A; color: #C7C7CE; border: 1px solid #3F3F46; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 42px; padding: 0 16px; border-radius: 11px; font-size: 12.5px; font-weight: 800; border: 1px solid transparent; cursor: pointer; }
        .btn-primary { background: #0B7B7A; color: #fff; }
        .btn-primary:hover { background: #096A69; }
        .btn-ghost { background: #232326; color: #E4E4E7; border-color: #34343A; }
        .btn-ghost:hover { background: #2C2C30; }
        .money { font-variant-numeric: tabular-nums; }
        .variant { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 0; border-top: 1px solid #27272A; }
        .variant:first-of-type { border-top: 0; }
    </style>
</head>
<body class="min-h-screen flex flex-col">

<header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-2">
        <a href="index.php" class="flex items-center gap-2 shrink-0" aria-label="ArkPrem Home">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain">
        </a>
        <div class="flex items-center gap-2">
            <a href="appspremium.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-store text-xs"></i> <span class="hidden sm:inline">Katalog lama</span>
            </a>
            <a href="index.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-layer-group text-xs"></i> <span class="hidden sm:inline">Layanan</span>
            </a>
        </div>
    </div>
</header>

<main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10">

    <nav class="text-[11.5px] font-bold text-[#9A9AA3] mb-3" aria-label="Breadcrumb">
        <a href="index.php" class="hover:text-white">Layanan</a>
        <span class="mx-1.5">/</span>
        <span class="text-[#C7C7CE]">Akun Premium</span>
    </nav>

    <div class="flex items-end justify-between gap-3 mb-5">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">Akun Premium</h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1">Stok harian dari supplier · harga <?= $is_reseller ? 'reseller' : 'buyer' ?> · kirim otomatis</p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]"></i> Instan</span>
    </div>

    <?php if ($err !== ''): ?>
    <div class="mb-4 rounded-xl px-4 py-3 text-[12.5px] font-semibold bg-red-500/10 border border-red-500/30 text-red-200">
        <?= htmlspecialchars($err) ?>
    </div>
    <?php endif; ?>

    <?php if (!$ready): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Katalog belum tersambung.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1">Admin belum mengaktifkan supplier Arbakti.</p>
    </div>
    <?php elseif (empty($grouped)): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Belum ada stok akun premium.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1">Coba lagi nanti atau lihat katalog lama.</p>
        <a href="appspremium.php" class="btn btn-ghost mt-4">Buka katalog lama</a>
    </div>
    <?php else: ?>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <?php foreach ($grouped as $g): ?>
        <article class="card overflow-hidden flex flex-col">
            <div class="thumb">
                <?php if ($g['image'] !== ''): ?>
                <img src="<?= htmlspecialchars($g['image']) ?>" alt="" width="56" height="56" loading="lazy" class="w-14 h-14 rounded-xl object-contain"
                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <div class="initial" style="display:none" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($g['name'], 0, 1))) ?></div>
                <?php else: ?>
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($g['name'], 0, 1))) ?></div>
                <?php endif; ?>
            </div>
            <div class="p-4 flex flex-col flex-1">
                <h2 class="text-[13.5px] font-bold leading-snug"><?= htmlspecialchars($g['name']) ?></h2>
                <div class="mt-2 flex-1">
                    <?php foreach ($g['items'] as $item): ?>
                    <?php $price = (float)$item[$price_col] > 0 ? (float)$item[$price_col] : (float)$item['price_buyer']; ?>
                    <div class="variant">
                        <div class="min-w-0">
                            <p class="text-[12px] font-semibold truncate"><?= htmlspecialchars($item['variant'] !== '' ? $item['variant'] : 'Paket standar') ?></p>
                            <p class="money text-[12px] text-[#C7C7CE] font-bold mt-0.5">Rp <?= number_format($price, 0, ',', '.') ?></p>
                        </div>
                        <form method="post" action="premium-order.php" class="shrink-0">
                            <input type="hidden" name="pid" value="<?= (int)$item['id'] ?>">
                            <button class="btn btn-primary px-3.5" type="submit">Beli</button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php if ((string)$g['items'][0]['note'] !== ''): ?>
                <p class="text-[11px] text-[#8B8B93] mt-3 leading-relaxed"><?= htmlspecialchars((string)$g['items'][0]['note']) ?></p>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</main>

<footer class="border-t border-[#323236] mt-auto">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 py-5 text-[11.5px] text-[#8B8B93] flex flex-wrap items-center justify-between gap-2">
        <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
        <div class="flex flex-wrap items-center gap-3 font-semibold text-[#C7C7CE]">
            <a href="topup.php" class="hover:text-white">Top Up Game</a>
            <a href="appspremium.php" class="hover:text-white">Katalog lama</a>
            <a href="index.php" class="hover:text-white">Layanan</a>
        </div>
    </div>
</footer>
</body>
</html>
