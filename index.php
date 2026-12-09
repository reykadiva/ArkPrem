<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 * Halaman utama: pemilih kategori layanan ArkPrem.
 * Katalog akun premium ada di appspremium.php.
 */
require 'config.php';
require 'core.php';

// ============================================================
// DUAL MODE: BUYER (tanpa login) / RESELLER (login ketat)
// ============================================================
$current_reseller = ark_reseller();
$is_reseller     = (bool)$current_reseller;
$role            = $is_reseller ? 'reseller' : 'buyer';

if (!$is_reseller && isset($_GET['mode']) && $_GET['mode'] === 'buyer') {
    ark_cookie_set(ARK_MODE_COOKIE, 'buyer', 365, false);
    header('Location: index.php');
    exit;
}

// ============================================================
// PENGATURAN WEB
// ============================================================
$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');
$admin_wa_link = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa_link);
$join_wa_link = ark_wa_link(ark_wa_fill(
    ark_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE),
    ['web_name' => $web_name]
));

// ============================================================
// DAFTAR KATEGORI LAYANAN
// Tiap kartu memakai poster (lapisan bawah) dan potongan subjek
// (lapisan atas) yang di-zoom saat hover. Kedua gambar sebangun
// supaya subjek menempel persis di atas poster ketika diam.
// ============================================================
$services = [
    [
        'code' => '01',
        'name' => 'Akun Premium',
        'desc' => 'Langganan aplikasi hiburan dan produktivitas siap pakai, harga buyer dan reseller terpisah.',
        'art'  => 'assets/services/apps-premium.webp',
        'live' => true,
        'href' => 'appspremium.php',
        'cta'  => 'Buka katalog',
    ],
    [
        'code' => '02',
        'name' => 'Top Up Game',
        'desc' => 'Diamond, UC, dan voucher game diproses otomatis setelah pembayaran terverifikasi.',
        'art'  => 'assets/services/topup-game.webp',
        'live' => true,
        'href' => 'topup.php',
        'cta'  => 'Top up sekarang',
    ],
    [
        'code' => '03',
        'name' => 'Nomor Kosong',
        'desc' => 'Nomor baru untuk verifikasi OTP, kode masuk otomatis dan tampil di halaman invoice.',
        'art'  => 'assets/services/nomor-kosong.webp',
        'live' => true,
        'href' => 'nomor-kosong.php',
        'cta'  => 'Sewa nomor',
    ],
    [
        'code' => '04',
        'name' => 'Bot WA & Telegram',
        'desc' => 'Bot pesan otomatis untuk jualan, CS, dan notifikasi order di WhatsApp atau Telegram.',
        'art'  => 'assets/services/bot-wa.webp',
        'live' => true,
        'href' => 'botwa.php',
        'cta'  => 'Lihat produk',
    ],
    [
        'code' => '05',
        'name' => 'Sosmed Booster',
        'desc' => 'Followers, likes, views, dan komentar untuk akun sosial media kamu atau klien.',
        'art'  => 'assets/services/sosmed-booster.webp',
        'live' => true,
        'href' => 'sosmed.php',
        'cta'  => 'Lihat layanan',
    ],
];

$total_services = count($services);
$active_services = 0;
foreach ($services as $svc) {
    if (!empty($svc['live'])) $active_services++;
}
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pilih Layanan - <?= htmlspecialchars($web_name) ?></title>

    <meta name="description" content="Pilih layanan <?= htmlspecialchars($web_name) ?>: akun premium, top up game, nomor kosong, bot WhatsApp dan Telegram, serta sosmed booster.">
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
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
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

        /* Kartu kategori layanan */
        .svc-tile {
            display: flex;
            flex-direction: column;
            background: #1E1E20;
            border: 1px solid #323236;
            border-radius: 18px;
            overflow: hidden;
            transition: border-color .25s ease, transform .25s ease;
        }
        a.svc-tile:hover { border-color: #0E9594; transform: translateY(-3px); }
        a.svc-tile:focus-visible { outline: 2px solid #0E9594; outline-offset: 2px; }

        .svc-art {
            position: relative;
            aspect-ratio: 3 / 4;
            background: #151517;
            border-bottom: 1px solid #323236;
            overflow: hidden;
        }
        .svc-art img {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: 50% 42%;
            z-index: 1;
        }
        /* Lapisan subjek: hanya diunduh dan diaktifkan pada perangkat ber-hover.
           Posternya 3:4 sama seperti kanvas, jadi subjek menempel persis saat diam. */
        @media (hover: hover) and (pointer: fine) {
            a.svc-tile .svc-art::before {
                content: "";
                position: absolute;
                inset: 0;
                z-index: 2;
                background-image: var(--subject);
                background-size: cover;
                background-position: 50% 42%;
                opacity: 1;
                transform: scale(1);
                transform-origin: 50% 58%;
                transition: transform .65s cubic-bezier(.22, .61, .36, 1);
                will-change: transform;
                pointer-events: none;
            }
            a.svc-tile:hover .svc-art::before,
            a.svc-tile:focus-visible .svc-art::before {
                transform: scale(1.08);
            }
        }
        @media (prefers-reduced-motion: reduce) {
            a.svc-tile .svc-art::before { transition: none; }
            a.svc-tile:hover .svc-art::before { transform: none; }
        }
        /* bayangan bawah supaya tepi poster menyatu dengan badan kartu */
        .svc-art::after {
            content: "";
            position: absolute;
            inset: auto 0 0 0;
            height: 42%;
            z-index: 3;
            background: linear-gradient(to top, rgba(18, 18, 18, .82), rgba(18, 18, 18, 0));
            pointer-events: none;
        }
        .svc-tile--soon .svc-art img { filter: brightness(.72) saturate(.88); }
        .svc-chip {
            position: absolute;
            top: .6rem;
            left: .6rem;
            z-index: 4;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: .05em;
            text-transform: uppercase;
            background: rgba(18, 18, 18, .72);
            color: #C7C7CE;
            border: 1px solid #3F3F46;
            backdrop-filter: blur(6px);
        }
        .svc-chip--live {
            background: rgba(14, 149, 148, .22);
            color: #5EEAD4;
            border-color: rgba(17, 94, 89, .9);
        }
        .svc-num {
            position: absolute;
            right: .7rem;
            bottom: .5rem;
            z-index: 4;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: .12em;
            color: rgba(255, 255, 255, .68);
        }
        .svc-body {
            padding: .85rem .9rem 1rem;
            display: flex;
            flex-direction: column;
            gap: .3rem;
            flex: 1;
        }
        .svc-name {
            font-size: .95rem;
            font-weight: 800;
            color: #fff;
            line-height: 1.3;
        }
        .svc-desc {
            font-size: .75rem;
            color: #A1A1AA;
            line-height: 1.55;
        }
        .svc-foot {
            margin-top: auto;
            padding-top: .45rem;
            display: flex;
            align-items: center;
            gap: .3rem;
            font-size: .7rem;
            font-weight: 800;
            color: #9A9AA3;
        }
        a.svc-tile .svc-foot { color: #5EEAD4; }
        .svc-foot svg { width: .8rem; height: .8rem; transition: transform .18s ease; }
        a.svc-tile:hover .svc-foot svg { transform: translateX(2px); }

        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
            .svc-chip { font-size: 10.5px; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <script>document.documentElement.classList.add('dark');</script>

    <!-- Navigation Header -->
    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-2 sm:gap-3">
            <a href="index.php" class="flex items-center gap-2 shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 sm:h-8 w-auto object-contain">
            </a>

            <div class="flex items-center gap-2 sm:gap-3">
                <?php if ($is_reseller): ?>
                <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-deepTeal/10 border border-deepTeal/30 text-deepTeal text-[11px] font-bold">
                    <?= htmlspecialchars($current_reseller['username']) ?>
                </span>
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
                <a href="join.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-poppyCoral hover:bg-poppyCoral-hover text-white text-xs font-bold transition-colors focus:outline-none">
                    <i class="fa-solid fa-store text-xs" aria-hidden="true"></i>
                    <span class="hidden min-[380px]:inline">Join Reseller</span><span class="min-[380px]:hidden">Join</span>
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

    <main class="flex-1">
        <!-- Hero -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-10 sm:pt-14 pb-8">
            <div class="max-w-3xl">
                <h1 class="text-3xl sm:text-4xl lg:text-5xl font-extrabold tracking-tight leading-tight">
                    Pilih layanan ArkPrem.
                </h1>
                <p class="mt-3 text-sm sm:text-base text-[#A1A1AA] leading-relaxed max-w-2xl">
                    Semua layanan sudah bisa dipesan sekarang: akun premium, top up game, nomor kosong untuk OTP, sosmed booster, dan bot WhatsApp/Telegram. Pembayaran QRIS otomatis, pesanan jalan 24 jam.
                </p>
                <p class="mt-4 inline-flex items-center gap-2 px-3 py-1.5 rounded-lg bg-[#1B1B1E] border border-[#34343A] text-[11px] font-bold text-[#C7C7CE]">
                    <i class="fa-solid fa-tag text-deepTeal" aria-hidden="true"></i>
                    Harga aktif:
                    <span class="text-white"><?= $is_reseller ? 'Harga Reseller' : 'Harga Buyer' ?></span>
                </p>
            </div>
        </section>

        <!-- Kategori layanan -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-12" aria-labelledby="kategori-title">
            <div class="flex items-end justify-between gap-3 mb-4">
                <h2 id="kategori-title" class="text-xs font-extrabold uppercase tracking-widest text-[#A1A1AA]">Kategori layanan</h2>
                <span class="text-[11px] font-bold text-[#9A9AA3]"><?= $active_services ?> dari <?= $total_services ?> tersedia</span>
            </div>

            <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-3 sm:gap-4">
                <?php foreach ($services as $svc): ?>
                <?php $subject = preg_replace('/\.webp$/', '-subject.webp', $svc['art']); ?>
                <?php if (!empty($svc['live'])): ?>
                <a href="<?= htmlspecialchars($svc['href']) ?>" class="svc-tile group">
                <?php else: ?>
                <div class="svc-tile svc-tile--soon">
                <?php endif; ?>
                    <div class="svc-art"<?php if (!empty($svc['live'])): ?> style="--subject:url('<?= htmlspecialchars($subject) ?>')"<?php endif; ?>>
                        <img src="<?= htmlspecialchars($svc['art']) ?>" alt="" width="520" height="693" loading="lazy" decoding="async">
                        <span class="svc-chip<?= !empty($svc['live']) ? ' svc-chip--live' : '' ?>"><?= !empty($svc['live']) ? 'Tersedia' : 'Segera' ?></span>
                        <span class="svc-num"><?= $svc['code'] ?></span>
                    </div>
                    <div class="svc-body">
                        <h3 class="svc-name"><?= htmlspecialchars($svc['name']) ?></h3>
                        <p class="svc-desc hidden sm:block"><?= htmlspecialchars($svc['desc']) ?></p>
                        <span class="svc-foot">
                            <?= htmlspecialchars($svc['cta']) ?>
                            <?php if (!empty($svc['live'])): ?>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>
                            <?php endif; ?>
                        </span>
                    </div>
                <?php if (!empty($svc['live'])): ?>
                </a>
                <?php else: ?>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Catatan layanan -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-14">
            <ul class="grid gap-2.5 sm:grid-cols-3 text-xs text-[#A1A1AA] leading-relaxed">
                <li class="flex items-start gap-2">
                    <span class="mt-1.5 w-1.5 h-1.5 rounded-full bg-deepTeal shrink-0" aria-hidden="true"></span>
                    Pembayaran QRIS, status pesanan dicek otomatis oleh sistem.
                </li>
                <li class="flex items-start gap-2">
                    <span class="mt-1.5 w-1.5 h-1.5 rounded-full bg-deepTeal shrink-0" aria-hidden="true"></span>
                    Detail akun tampil di halaman invoice setelah pembayaran masuk.
                </li>
                <li class="flex items-start gap-2">
                    <span class="mt-1.5 w-1.5 h-1.5 rounded-full bg-deepTeal shrink-0" aria-hidden="true"></span>
                    Butuh bantuan? WhatsApp admin tersedia di bagian bawah halaman.
                </li>
            </ul>
        </section>
    </main>

    <!-- Footer -->
    <footer class="bg-darkSlate-card border-t border-darkSlate-border mt-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-12">
            <div class="grid grid-cols-1 min-[360px]:grid-cols-2 md:grid-cols-12 gap-x-6 gap-y-8 lg:gap-12 items-start text-left">
                <div class="col-span-full md:col-span-6 flex flex-col items-start text-left">
                    <div class="flex items-center gap-2 mb-3">
                        <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-6 sm:h-7 object-contain">
                    </div>
                    <p class="text-xs sm:text-[13px] text-[#A1A1AA] max-w-md leading-relaxed mb-4">
                        ArkPrem menyediakan layanan digital dan akun premium dengan transaksi otomatis 24 jam.
                    </p>
                    <?php if ($admin_wa_link): ?>
                    <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                       class="w-9 h-9 sm:w-10 sm:h-10 rounded-full border border-white/20 text-gray-300 hover:text-white hover:bg-deepTeal hover:border-deepTeal flex items-center justify-center transition-all focus:outline-none"
                       title="Hubungi WhatsApp Admin" aria-label="Hubungi WhatsApp Admin">
                        <svg viewBox="0 0 24 24" fill="currentColor" class="w-4 h-4 sm:w-5 sm:h-5" aria-hidden="true"><path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21 5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2zm5.8 14.06c-.24.68-1.4 1.3-1.93 1.35-.53.05-1.03.24-3.47-.72-2.94-1.16-4.79-4.2-4.93-4.4-.14-.2-1.17-1.55-1.17-2.96 0-1.41.74-2.1 1-2.39.26-.29.57-.36.76-.36.19 0 .38 0 .55.01.18.01.41-.07.64.49.24.58.81 1.99.88 2.13.07.14.12.31.02.5-.1.19-.15.31-.29.48-.14.17-.3.38-.43.51-.14.14-.29.29-.12.57.17.28.74 1.22 1.59 1.98 1.09.97 2.01 1.27 2.29 1.41.28.14.44.12.6-.07.17-.19.69-.8.87-1.08.18-.28.36-.23.61-.14.25.09 1.59.75 1.86.89.27.14.45.21.52.33.07.12.07.7-.17 1.38z"/></svg>
                    </a>
                    <?php endif; ?>
                </div>

                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-white mb-3 sm:mb-4">LAYANAN</h4>
                    <ul class="space-y-2.5 text-xs font-semibold text-gray-300">
                        <li>
                            <a href="appspremium.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Katalog Akun Premium</span>
                            </a>
                        </li>
                        <li>
                            <a href="topup.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Top Up Game</span>
                            </a>
                        </li>
                        <li>
                            <a href="botwa.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Bot WA &amp; Telegram</span>
                            </a>
                        </li>
                        <?php if ($is_reseller): ?>
                        <li>
                            <a href="riwayat.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Riwayat Pesanan</span>
                            </a>
                        </li>
                        <li>
                            <a href="pricelist.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Pricelist Real-Time</span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <li>
                            <a href="join.php" class="hover:text-white transition-colors flex items-center gap-2 text-left">
                                <i class="fa-solid fa-chevron-right text-[10px] text-white shrink-0" aria-hidden="true"></i>
                                <span>Join Reseller</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <div class="col-span-1 md:col-span-3 flex flex-col items-start text-left">
                    <h4 class="text-xs font-extrabold uppercase tracking-widest text-white mb-3 sm:mb-4">HUBUNGI KAMI</h4>
                    <div class="space-y-2.5 text-xs text-gray-300">
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-location-dot text-white text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span class="font-medium leading-tight">Jawa Barat, Indonesia</span>
                        </div>
                        <?php if ($admin_wa_link): ?>
                        <div class="flex items-start gap-2">
                            <svg viewBox="0 0 24 24" fill="currentColor" class="w-3.5 h-3.5 text-white shrink-0 mt-0.5" aria-hidden="true"><path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21 5.46 0 9.91-4.45 9.91-9.91S17.5 2 12.04 2zm5.8 14.06c-.24.68-1.4 1.3-1.93 1.35-.53.05-1.03.24-3.47-.72-2.94-1.16-4.79-4.2-4.93-4.4-.14-.2-1.17-1.55-1.17-2.96 0-1.41.74-2.1 1-2.39.26-.29.57-.36.76-.36.19 0 .38 0 .55.01.18.01.41-.07.64.49.24.58.81 1.99.88 2.13.07.14.12.31.02.5-.1.19-.15.31-.29.48-.14.17-.3.38-.43.51-.14.14-.29.29-.12.57.17.28.74 1.22 1.59 1.98 1.09.97 2.01 1.27 2.29 1.41.28.14.44.12.6-.07.17-.19.69-.8.87-1.08.18-.28.36-.23.61-.14.25.09 1.59.75 1.86.89.27.14.45.21.52.33.07.12.07.7-.17 1.38z"/></svg>
                            <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer"
                               class="font-medium hover:text-white transition-colors whitespace-nowrap leading-tight">
                                <?= htmlspecialchars($admin_wa_formatted ?: ('+' . $admin_wa_link)) ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="border-t border-[#323236] py-4 text-[11px] text-[#A1A1AA] font-medium">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1.5 sm:gap-2 text-left sm:text-center">
                <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
            </div>
        </div>
    </footer>

    <?php if (!$is_reseller && empty($_COOKIE[ARK_MODE_COOKIE])): ?>
    <!-- Gerbang pilihan role -->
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
                        <i class="fa-solid fa-xmark text-sm" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button type="button" onclick="dismissRoleGate()"
                            class="text-left p-4 rounded-xl bg-[#151517] border border-[#34343A] hover:border-deepTeal focus:outline-none focus-visible:ring-2 focus-visible:ring-deepTeal transition-colors">
                        <span class="w-9 h-9 rounded-lg bg-deepTeal/15 text-deepTeal flex items-center justify-center mb-3">
                            <i class="fa-solid fa-bag-shopping text-sm" aria-hidden="true"></i>
                        </span>
                        <span class="block text-sm font-extrabold text-white">Masuk sebagai Buyer</span>
                        <span class="block text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">Belanja tanpa login. Harga Buyer tampil di katalog.</span>
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-deepTeal mt-3">
                            Jelajahi layanan <i class="fa-solid fa-arrow-right text-[10px]" aria-hidden="true"></i>
                        </span>
                    </button>

                    <a href="login.php"
                       class="text-left p-4 rounded-xl bg-[#151517] border border-[#34343A] hover:border-poppyCoral focus:outline-none focus-visible:ring-2 focus-visible:ring-poppyCoral transition-colors block">
                        <span class="w-9 h-9 rounded-lg bg-poppyCoral/15 text-poppyCoral flex items-center justify-center mb-3">
                            <i class="fa-solid fa-store text-sm" aria-hidden="true"></i>
                        </span>
                        <span class="block text-sm font-extrabold text-white">Masuk sebagai Reseller</span>
                        <span class="block text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">Login pakai username dan password untuk harga modal.</span>
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-poppyCoral mt-3">
                            Buka login <i class="fa-solid fa-arrow-right text-[10px]" aria-hidden="true"></i>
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

    <script>
        function dismissRoleGate() {
            const gate = document.getElementById('roleGate');
            if (!gate) return;
            gate.remove();
            document.body.style.overflow = '';
            try {
                document.cookie = '<?= ARK_MODE_COOKIE ?>=buyer; path=/; max-age=31536000; SameSite=Lax';
            } catch (err) {}
        }

        (function initRoleGate() {
            const gate = document.getElementById('roleGate');
            if (!gate) return;
            document.body.style.overflow = 'hidden';
            const buyerBtn = gate.querySelector('button[onclick="dismissRoleGate()"]');
            if (buyerBtn) setTimeout(function () { buyerBtn.focus(); }, 80);
            gate.addEventListener('click', function (e) {
                if (e.target.closest('[data-gate-close]')) dismissRoleGate();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') dismissRoleGate();
            });
        })();
    </script>
</body>
</html>
