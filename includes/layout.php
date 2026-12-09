<?php
/**
 * ====================================================================
 * ArkPrem - TATA LETAK PUBLIK
 * ====================================================================
 * Dipakai halaman katalog supaya kepala, header, dan kaki tidak
 * ditulis ulang di setiap berkas.
 * ====================================================================
 */

if (!function_exists('ark_page_head')) {
    function ark_page_head($title, $description, $web_name = 'ArkPrem') {
        ob_start();
        ?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="<?= htmlspecialchars($description) ?>">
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
        .initial { width: 56px; height: 56px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 22px; color: #5EEAD4; background: rgba(14, 149, 148, .12); border: 1px solid rgba(14, 149, 148, .4); }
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
        .money { font-variant-numeric: tabular-nums; }
        @media (max-width: 767px) { .field { font-size: 16px; } }
    </style>
</head>
<body class="min-h-screen flex flex-col">

<header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-2">
        <a href="index.php" class="flex items-center gap-2 shrink-0" aria-label="<?= htmlspecialchars($web_name) ?> Home">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain">
        </a>
        <div class="flex items-center gap-2">
            <a href="index.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
                <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i> <span class="hidden sm:inline">Layanan</span>
            </a>
            <?php if (ark_role() === 'reseller'): ?>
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
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('ark_page_foot')) {
    function ark_page_foot($web_name = 'ArkPrem') {
        ob_start();
        ?>
<footer class="bg-[#1E1E20] border-t border-[#323236] mt-auto">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 py-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <p class="text-[11.5px] text-[#8B8B93]">&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</p>
        <div class="flex flex-wrap items-center gap-3 text-[11.5px] font-semibold text-[#C7C7CE]">
            <a href="index.php" class="hover:text-white">Layanan</a>
            <a href="topup.php" class="hover:text-white">Top Up Game</a>
            <a href="nomor-kosong.php" class="hover:text-white">Nomor Kosong</a>
            <a href="sosmed.php" class="hover:text-white">Sosmed</a>
            <a href="appspremium.php" class="hover:text-white">Apps Premium</a>
        </div>
    </div>
</footer>
</body>
</html>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('ark_initial')) {
    function ark_initial($name) {
        return mb_strtoupper(mb_substr(trim((string)$name), 0, 1));
    }
}
