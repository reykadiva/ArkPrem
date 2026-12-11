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
            height: 100%;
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
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-2 sm:gap-3">
            <a href="index.php" class="flex items-center gap-2 shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain">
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
                <a href="logout.php" title="Keluar akun reseller"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-300 border border-red-500/20 text-xs font-bold transition-colors focus:outline-none">
                    <i class="fa-solid fa-arrow-right-from-bracket text-xs" aria-hidden="true"></i>
                    <span class="hidden sm:inline">Logout</span>
                </a>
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

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12">
        <div class="mb-5 rounded-2xl border border-darkSlate-border bg-darkSlate-card p-4 sm:p-5">
            <label for="wa" class="block text-xs font-bold text-white mb-2">Nomor WhatsApp</label>
            <div class="relative max-w-sm">
                <span class="absolute left-1 top-1 bottom-1 w-12 flex items-center justify-center rounded-l-xl bg-[#202126] border-r border-[#323236] text-xs font-extrabold text-[#B4B6BD] select-none">+62</span>
                <input id="wa" name="wa" type="tel" inputmode="numeric" maxlength="16" autocomplete="tel"
                       placeholder="81234567890"
                       class="w-full h-11 rounded-xl bg-[#191A1D] border border-[#323236] pl-16 pr-3 text-sm font-medium text-white placeholder-[#7C7F88] focus:outline-none focus:border-[#0E9594]">
            </div>
            <p class="text-[11px] text-[#A1A1AA] mt-2">Masukkan nomor tanpa angka 0 atau 62 di awal (contoh: 81234567890)</p>
        </div>
        <div class="max-w-3xl mb-8">
            <p class="text-[11px] font-bold text-[#9A9AA3] mb-2">
                <a href="index.php" class="hover:text-white transition-colors">Layanan</a>
                <span aria-hidden="true">/</span>
                <span class="text-[#C7C7CE]">Bot WA &amp; Telegram</span>
            </p>
            <h1 class="text-2xl sm:text-3xl lg:text-4xl font-extrabold tracking-tight leading-tight">Bot WA &amp; Telegram</h1>
            <p class="mt-2 text-sm text-[#A1A1AA] leading-relaxed">
                Bot pesan otomatis untuk jualan, CS, dan notifikasi order. Pilih paket, lalu lanjutkan order lewat WhatsApp admin.
            </p>
            <p class="mt-4 inline-flex items-center gap-2 px-3 py-1.5 rounded-lg bg-[#1B1B1E] border border-[#34343A] text-[11px] font-bold text-[#C7C7CE]">
                <i class="fa-solid fa-tag text-deepTeal" aria-hidden="true"></i>
                Harga aktif:
                <span class="text-white"><?= $is_reseller ? 'Harga Reseller' : 'Harga Buyer' ?></span>
            </p>
        </div>

        <?php if (!empty($products)): ?>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($products as $prod): ?>
            <?php
            $ready = $prod['stock'] > 0;
            $initial = mb_strtoupper(mb_substr($prod['name'], 0, 1));
            $fallback = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" rx="20" fill="#151517"/><text x="48" y="62" font-family="Plus Jakarta Sans,Arial,sans-serif" font-size="36" font-weight="800" fill="#0E9594" text-anchor="middle">' . $initial . '</text></svg>');
            ?>
            <article class="bp-card">
                <div class="bp-cover">
                    <span class="bp-badge<?= $ready ? ' bp-badge--ready' : '' ?>"><?= $ready ? 'Ready' : 'Stok habis' ?></span>
                    <img src="<?= htmlspecialchars($prod['cover'] ?: $fallback) ?>" alt="<?= htmlspecialchars($prod['name']) ?>" width="64" height="64" loading="lazy"
                         onerror="this.onerror=null;this.src='<?= htmlspecialchars($fallback, ENT_QUOTES) ?>';">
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
                    <?php if ($desc !== ''): ?>
                    <p class="bp-desc"><?= htmlspecialchars($desc) ?></p>
                    <?php endif; ?>
                    <div class="bp-pkgs">
                        <?php foreach ($prod['packages'] as $pkg): ?>
                        <?php
                        // Paket yang belum berharga resmi ditandai "Harga Custom",
                        // bukan angka Rp 1 yang membingungkan.
                        $is_custom = ($pkg['price'] <= 1) || (stripos((string)$pkg['name'], 'custom') !== false);
                        // Nama paket yang kosong atau hanya "-" diganti label jelas.
                        $pkg_label = trim((string)$pkg['name']);
                        if ($pkg_label === '' || $pkg_label === '-') $pkg_label = 'Paket Custom';
                        $price_fmt = $is_custom ? 'Harga Custom' : 'Rp ' . number_format($pkg['price'], 0, ',', '.');
                        $pkg_note = $is_custom ? 'Konsultasi & penyesuaian fitur via Admin' : '';
                        $message = ark_wa_fill($wa_template, [
                            'web_name' => $web_name,
                            'produk'   => $prod['name'],
                            'paket'    => $pkg_label,
                            'jenis'    => 'Bot WA/Telegram',
                            'qty'      => '1',
                            'role'     => $role_label,
                            'harga'    => $price_fmt,
                            'kupon'    => '-',
                            'total'    => $price_fmt,
                        ]);
                        $order_url = ark_wa_link($message);
                        ?>
                        <div class="bp-pkg">
                            <span class="min-w-0">
                                <span class="bp-pkg-name block"><?= htmlspecialchars($pkg_label) ?></span>
                                <span class="bp-pkg-price block"><?= $price_fmt ?></span>
                                <?php if ($pkg_note !== ''): ?><span class="bp-pkg-note block" style="font-size:10.5px;color:#9A9AA3;margin-top:2px"><?= $pkg_note ?></span><?php endif; ?>
                            </span>
                            <?php if ($ready): ?>
                            <a class="bp-order" href="<?= htmlspecialchars($order_url) ?>" target="_blank" rel="noopener noreferrer">
                                Order
                                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21 5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2zm5.8 14.06c-.24.68-1.4 1.3-1.93 1.35-.53.05-1.03.24-3.47-.72-2.94-1.16-4.79-4.2-4.93-4.4-.14-.2-1.17-1.55-1.17-2.96 0-1.41.74-2.1 1-2.39.26-.29.57-.36.76-.36.19 0 .38 0 .55.01.18.01.41-.07.64.49.24.58.81 1.99.88 2.13.07.14.12.31.02.5-.1.19-.15.31-.29.48-.14.17-.3.38-.43.51-.14.14-.29.29-.12.57.17.28.74 1.22 1.59 1.98 1.09.97 2.01 1.27 2.29 1.41.28.14.44.12.6-.07.17-.19.69-.8.87-1.08.18-.28.36-.23.61-.14.25.09 1.59.75 1.86.89.27.14.45.21.52.33.07.12.07.7-.17 1.38z"/></svg>
                            </a>
                            <?php else: ?>
                            <span class="bp-order bp-order--off">Stok habis</span>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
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
        var wa = document.getElementById('wa');
        if (!wa) return;
        var digits = function (v) {
            var d = String(v || '').replace(/\D+/g, '');
            while (d.indexOf('62') === 0) d = d.slice(2);
            while (d.charAt(0) === '0') d = d.slice(1);
            return d;
        };
        try {
            var saved = window.localStorage.getItem('arkprem.wa');
            if (saved) wa.value = digits(saved);
        } catch (e) {}
        wa.addEventListener('input', function () {
            var d = digits(wa.value);
            if (wa.value !== d) wa.value = d;
        });
        wa.addEventListener('paste', function () { window.setTimeout(function () { wa.value = digits(wa.value); }, 0); });

        // Nomor ikut dilampirkan ke pesan WhatsApp saat tombol Order ditekan.
        document.addEventListener('click', function (ev) {
            var link = ev.target.closest ? ev.target.closest('.bp-order') : null;
            if (!link || !link.getAttribute('href')) return;
            var d = digits(wa.value);
            if (d.length < 8 || d.length > 14) {
                ev.preventDefault();
                wa.focus();
                wa.classList.add('border-red-400');
                return;
            }
            try { window.localStorage.setItem('arkprem.wa', d); } catch (e) {}
            var url = new URL(link.href);
            var text = url.searchParams.get('text') || '';
            text += '\nNomor WhatsApp: +62' + d;
            url.searchParams.set('text', text);
            link.href = url.toString();
        }, true);
    })();
    </script>
</main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <script src="assets/js/media.js" defer></script>
</body>
</html>
