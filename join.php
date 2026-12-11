<?php
/**
 * ====================================================================
 * ArkPrem - JOIN RESELLER
 * ====================================================================
 * Halaman publik: perbandingan harga live + syarat & ketentuan reseller.
 * ====================================================================
 */
require 'config.php';
require 'core.php';

$current_reseller = ark_reseller();
$is_reseller = (bool)$current_reseller;
$web_name = ark_setting('web_name', 'ArkPrem');
$admin_wa = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa);

$terms = ark_reseller_terms();
$reseller_form = ark_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE);
$join_message = ark_wa_fill($reseller_form, ['web_name' => $web_name]);
$join_wa = ark_wa_link($join_message);

// ============================================================
// PERBANDINGAN HARGA LIVE
// ============================================================
$service_rows = ark_load_service_overrides();
$compare = [];

$res_api = requestAPI('products', []);
if (isset($res_api['success']) && $res_api['success'] && !empty($res_api['products'])) {
    foreach ($res_api['products'] as $p) {
        $id = (int)$p['id'];
        $override = $service_rows[$id] ?? [];
        $row = [
            'price' => (double)$p['price'],
            'price_reseller' => $override['price_reseller'] ?? null,
            'price_buyer' => $override['price_buyer'] ?? null,
            'price_jual' => $override['price_jual'] ?? 0,
            'order_type' => 'automatic',
        ];
        $buyer_price = (float)ark_variant_price($row, 'buyer');
        $reseller_price = (float)ark_variant_price($row, 'reseller');
        $stock = (int)($p['stock'] ?? 0);
        $status = strtolower($p['status'] ?? 'available');

        $compare[] = [
            'name' => (string)$p['name'],
            'buyer' => $buyer_price,
            'reseller' => $reseller_price,
            'stock' => $stock,
            'ready' => ($status === 'available' && $stock > 0),
            'kind' => 'Automatic',
        ];
    }
}

foreach (ark_manual_catalog() as $mp) {
    $name = trim((string)$mp['name']);
    if ($name === '') continue;

    $buyer_prices = [];
    $reseller_prices = [];
    foreach (($mp['packages'] ?? []) as $pkg) {
        $buyer_prices[] = (float)ark_variant_price([
            'price' => 0,
            'price_reseller' => $pkg['price_reseller'] ?? 0,
            'price_buyer' => $pkg['price_buyer'] ?? 0,
            'price_jual' => 0,
            'order_type' => 'manual',
        ], 'buyer');
        $reseller_prices[] = (float)ark_variant_price([
            'price' => 0,
            'price_reseller' => $pkg['price_reseller'] ?? 0,
            'price_buyer' => $pkg['price_buyer'] ?? 0,
            'price_jual' => 0,
            'order_type' => 'manual',
        ], 'reseller');
    }

    if (empty($buyer_prices)) {
        $fallback_row = [
            'price' => (float)($mp['price_modal'] ?? 0),
            'price_reseller' => $mp['price_reseller'] ?? 0,
            'price_buyer' => $mp['price_buyer'] ?? 0,
            'price_jual' => $mp['price_jual'] ?? 0,
            'order_type' => 'manual',
        ];
        $buyer_prices[] = (float)ark_variant_price($fallback_row, 'buyer');
        $reseller_prices[] = (float)ark_variant_price($fallback_row, 'reseller');
    }

    $stock = max(0, (int)($mp['stock'] ?? 0));
    $compare[] = [
        'name' => $name,
        'buyer' => min($buyer_prices),
        'reseller' => min($reseller_prices),
        'stock' => $stock,
        'ready' => $stock > 0,
        'kind' => count($mp['packages'] ?? []) > 1 ? 'Manual (' . count($mp['packages']) . ' paket)' : 'Manual',
    ];
}

usort($compare, function ($a, $b) {
    if ($a['ready'] !== $b['ready']) return $a['ready'] ? -1 : 1;
    return strcasecmp($a['name'], $b['name']);
});

$compare_total = count($compare);
$compare_ready = count(array_filter($compare, fn($r) => $r['ready']));
?>
<!DOCTYPE html>
<html lang="id" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Join Reseller - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Bandingkan harga Buyer dan harga Reseller <?= htmlspecialchars($web_name) ?>, lalu daftar sebagai reseller lewat WhatsApp admin.">
    <meta name="theme-color" content="#121212">

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">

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
                        darkSlate: { canvas: '#121212', card: '#1B1B1E', cardHover: '#232327', border: '#34343A' }
                    }
                }
            }
        }
    </script>
    <style>
        .divider-accent { height: 2px; background: linear-gradient(90deg, #0E9594 0%, #ED5535 50%, #0E9594 100%); }
        @media (max-width: 767px) {
            .rtable { min-width: 0 !important; width: 100%; }
            .rtable thead { display: none; }
            .rtable tbody tr { display: block; padding: 14px 16px; border-bottom: 1px solid #26262B; }
            .rtable tbody tr:last-child { border-bottom: 0; }
            .rtable tbody td { display: block; padding: 6px 0; text-align: left !important; }
            .rtable tbody td::before { content: attr(data-label); display: block; font-size: 9px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: #8B8B93; margin-bottom: 3px; }
            .rtable tbody td[colspan]::before { display: none; }
            .rtable tbody td > div { text-align: left; }
        }
    </style>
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
            .rtable tbody tr { display: block; padding: 12px; }
            .rtable tbody td { display: block; padding: 4px 0; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-3">
            <a href="index.php" class="flex items-center shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-8 w-auto object-contain">
            </a>
            <div class="flex items-center gap-2">
            <?php if ($is_reseller): ?>
            <?= ark_head_badge('tw', $current_reseller) ?>
            <?= ark_head_riwayat('tw') ?>
            <?php endif; ?>
                <a href="index.php" class="px-3 py-2 rounded-lg bg-[#1B1B1E] hover:bg-[#232327] border border-[#34343A] text-white text-xs font-semibold transition-colors">
                    Katalog
                </a>
                <?php if($is_reseller): ?>
                <a href="pricelist.php" class="px-3 py-2 rounded-lg bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-colors">
                    Pricelist
                </a>
                <?php else: ?>
                <a href="login.php" class="px-3 py-2 rounded-lg bg-[#1B1B1E] hover:bg-[#232327] border border-[#34343A] text-white text-xs font-semibold transition-colors">
                    Login Reseller
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="flex-1">
        <!-- Hero -->
        <section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pt-12 md:pt-16 pb-10">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">
                <div class="lg:col-span-7">
                    <p class="text-[11px] font-extrabold uppercase tracking-widest text-deepTeal mb-3">Program Reseller ArkPrem</p>
                    <h1 class="text-3xl sm:text-4xl lg:text-5xl font-extrabold tracking-tight leading-tight">
                        Ambil harga modal,<br class="hidden sm:block">
                        tentukan margin sendiri.
                    </h1>
                    <p class="text-sm text-[#A1A1AA] leading-relaxed mt-4 max-w-xl">
                        Halaman ini menampilkan perbandingan harga Buyer dan harga Reseller yang berlaku hari ini, diambil
                        langsung dari katalog <?= htmlspecialchars($web_name) ?>. Sebelum mendaftar, cek dulu selisih harganya
                        dan baca ketentuan reseller di bawah.
                    </p>

                    <div class="mt-6 flex flex-col sm:flex-row gap-3">
                        <?php if($join_wa): ?>
                        <a href="<?= htmlspecialchars($join_wa) ?>" target="_blank" rel="noopener noreferrer"
                           class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white text-sm font-bold transition-colors">
                            <i class="fa-brands fa-whatsapp text-base"></i>
                            Hubungi Admin untuk Mendaftar atau Tanya
                        </a>
                        <?php endif; ?>
                        <?php if($is_reseller): ?>
                        <a href="index.php" class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-[#1B1B1E] hover:bg-[#232327] border border-[#34343A] text-white text-sm font-bold transition-colors">
                            <i class="fa-solid fa-store text-sm"></i>
                            Buka Katalog Reseller
                        </a>
                        <?php else: ?>
                        <a href="login.php" class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-[#1B1B1E] hover:bg-[#232327] border border-[#34343A] text-white text-sm font-bold transition-colors">
                            <i class="fa-solid fa-right-to-bracket text-sm"></i>
                            Sudah punya akun
                        </a>
                        <?php endif; ?>
                    </div>
                    <div class="divider-accent mt-8 max-w-xs"></div>
                </div>

                <aside class="lg:col-span-5 bg-[#1B1B1E] border border-[#34343A] rounded-2xl p-5 sm:p-6">
                    <h2 class="text-sm font-extrabold uppercase tracking-wide text-white mb-4">Yang perlu kamu tahu</h2>
                    <dl class="space-y-4 text-xs">
                        <div class="flex gap-3">
                            <dt class="w-8 h-8 rounded-lg bg-deepTeal/15 text-deepTeal flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-chart-line text-xs"></i>
                            </dt>
                            <dd>
                                <span class="block font-bold text-white mb-0.5">Target 5 transaksi per minggu</span>
                                <span class="block text-[#A1A1AA] leading-relaxed">Evaluasi berkala. Dua minggu berturut-turut di bawah target tanpa konfirmasi berarti status turun jadi Buyer.</span>
                            </dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-8 h-8 rounded-lg bg-poppyCoral/15 text-poppyCoral flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-lock text-xs"></i>
                            </dt>
                            <dd>
                                <span class="block font-bold text-white mb-0.5">Harga modal bersifat rahasia</span>
                                <span class="block text-[#A1A1AA] leading-relaxed">Tangkapan layar atau daftar harga modal tidak boleh disebar, akun portal tidak boleh dipinjamkan.</span>
                            </dd>
                        </div>
                        <div class="flex gap-3">
                            <dt class="w-8 h-8 rounded-lg bg-[#27272A] text-gray-300 flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-receipt text-xs"></i>
                            </dt>
                            <dd>
                                <span class="block font-bold text-white mb-0.5">Klaim garansi pakai ID Invoice</span>
                                <span class="block text-[#A1A1AA] leading-relaxed">Sertakan ID invoice resmi dan bukti kendala yang valid saat mengajukan klaim.</span>
                            </dd>
                        </div>
                    </dl>
                </aside>
            </div>
        </section>

        <!-- Perbandingan Harga -->
        <section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pb-12" id="perbandingan">
            <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4 mb-4">
                <div>
                    <h2 class="text-xl sm:text-2xl font-extrabold tracking-tight">Perbandingan harga live</h2>
                    <p class="text-[11px] text-[#A1A1AA] mt-1">
                        <?= $compare_total ?> layanan terdaftar, <?= $compare_ready ?> siap stok. Harga mengikuti pengaturan markup yang aktif.
                    </p>
                </div>
                <div class="w-full sm:w-72">
                    <label for="priceFilter" class="sr-only">Cari layanan</label>
                    <div class="relative">
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-500 text-xs pointer-events-none">
                            <i class="fa-solid fa-magnifying-glass"></i>
                        </span>
                        <input id="priceFilter" type="text" placeholder="Cari layanan (cth: Spotify)" autocomplete="off"
                               class="w-full h-10 bg-[#1B1B1E] border border-[#34343A] rounded-lg pl-9 pr-3 text-xs font-medium text-white placeholder-gray-500 focus:outline-none focus:border-deepTeal">
                    </div>
                </div>
            </div>

            <div class="bg-[#1B1B1E] border border-[#34343A] rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="rtable w-full text-left min-w-[720px]" id="compareTable">
                        <caption class="sr-only">Perbandingan harga Buyer dan harga Reseller per layanan</caption>
                        <thead class="bg-[#151517] border-b border-[#34343A]">
                            <tr class="text-[10px] uppercase tracking-wider text-[#A1A1AA]">
                                <th scope="col" class="px-4 py-3 font-extrabold">Produk Layanan</th>
                                <th scope="col" class="px-4 py-3 font-extrabold text-right">Harga Buyer (Normal)</th>
                                <th scope="col" class="px-4 py-3 font-extrabold text-right">Harga Reseller</th>
                                <th scope="col" class="px-4 py-3 font-extrabold text-center">Status Stok</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#26262B] text-xs">
                            <?php if(!empty($compare)): foreach($compare as $row):
                                $selisih = $row['buyer'] - $row['reseller'];
                                $hemat = ($row['buyer'] > 0 && $selisih > 0) ? round(($selisih / $row['buyer']) * 100) : 0;
                                $search_key = strtolower($row['name']);
                            ?>
                            <tr class="hover:bg-[#232327] transition-colors" data-name="<?= htmlspecialchars($search_key, ENT_QUOTES) ?>">
                                <td class="px-4 py-3">
                                    <div class="font-bold text-white text-[12px] leading-snug"><?= htmlspecialchars($row['name']) ?></div>
                                    <div class="mt-1 flex items-center gap-2 text-[10px] text-[#8B8B93]">
                                        <span class="px-1.5 py-0.5 rounded border border-[#34343A] uppercase font-bold tracking-wide"><?= $row['kind'] ?></span>
                                        <?php if($row['ready']): ?>
                                        <span>stok <?= (int)$row['stock'] ?></span>
                                        <?php else: ?>
                                        <span>menunggu restock</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-right font-mono text-[#C7C7CE]">
                                    <?= ark_rupiah($row['buyer']) ?>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <div class="font-mono font-bold text-white"><?= ark_rupiah($row['reseller']) ?></div>
                                    <?php if($hemat > 0): ?>
                                    <div class="mt-1 flex items-center justify-end gap-1.5">
                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                                            Hemat <?= $hemat ?>%
                                        </span>
                                        <span class="text-[10px] text-[#8B8B93] font-semibold"><?= ark_rupiah($selisih) ?></span>
                                    </div>
                                    <?php else: ?>
                                    <div class="mt-1 text-[10px] text-[#8B8B93]">tanpa selisih</div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <?php if($row['ready']): ?>
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">Ready</span>
                                    <?php else: ?>
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-red-500/15 text-red-300 border border-red-500/30">Habis</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr>
                                <td colspan="4" class="px-4 py-10 text-center">
                                    <p class="text-sm font-bold text-white mb-1">Daftar harga belum bisa dimuat</p>
                                    <p class="text-[11px] text-[#A1A1AA]">Katalog pusat sedang tidak merespons. Coba muat ulang halaman ini, atau tanya langsung ke admin lewat WhatsApp.</p>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div id="compareEmpty" class="hidden px-4 py-8 text-center border-t border-[#34343A]">
                    <p class="text-xs font-bold text-white">Tidak ada layanan yang cocok</p>
                    <p class="text-[11px] text-[#A1A1AA] mt-1">Coba kata kunci lain, misalnya nama aplikasinya saja.</p>
                </div>
            </div>
        </section>

        <!-- Syarat & Ketentuan -->
        <section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pb-14" id="ketentuan">
            <div class="max-w-2xl mb-5">
                <h2 class="text-xl sm:text-2xl font-extrabold tracking-tight">Syarat dan ketentuan reseller</h2>
                <p class="text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">
                    Dengan mendaftar sebagai reseller, kamu menyetujui seluruh poin berikut. Pelanggaran dapat berujung pada penurunan status atau pemblokiran akun.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <?php if(!empty($terms)): foreach($terms as $index => $term): ?>
                <article class="bg-[#1B1B1E] border border-[#34343A] rounded-2xl p-5">
                    <div class="flex items-start gap-3">
                        <span class="w-8 h-8 rounded-lg bg-white/5 border border-[#34343A] text-white text-[11px] font-extrabold flex items-center justify-center shrink-0">
                            <?= str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT) ?>
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-sm font-extrabold text-white leading-snug"><?= htmlspecialchars($term['title']) ?></h3>
                            <p class="text-[11px] text-[#A1A1AA] leading-relaxed mt-1.5"><?= nl2br(htmlspecialchars($term['body'])) ?></p>
                        </div>
                    </div>
                </article>
                <?php endforeach; else: ?>
                <p class="text-xs text-[#A1A1AA]">Ketentuan reseller belum diisi admin.</p>
                <?php endif; ?>
            </div>
        </section>

        <!-- Penutup -->
        <section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pb-16">
            <div class="bg-[#1B1B1E] border border-[#34343A] rounded-2xl p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center gap-5 sm:justify-between">
                <div>
                    <h2 class="text-lg sm:text-xl font-extrabold tracking-tight">Siap mulai jualan?</h2>
                    <p class="text-[11px] text-[#A1A1AA] mt-1 leading-relaxed">
                        <?php if($admin_wa_formatted): ?>
                        Admin aktif di <?= htmlspecialchars($admin_wa_formatted) ?>.
                        <?php endif; ?>
                        Kirim pesan pendaftaran, admin akan membuatkan akun portal reseller untukmu.
                    </p>
                </div>
                <?php if($join_wa): ?>
                <a href="<?= htmlspecialchars($join_wa) ?>" target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-white hover:bg-gray-100 text-[#121212] text-sm font-bold transition-colors shrink-0">
                    <i class="fa-brands fa-whatsapp text-base"></i>
                    Daftar lewat WhatsApp
                </a>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <footer class="border-t border-[#323236] py-5">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 text-[11px] text-gray-500 font-medium">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
        </div>
    </footer>

    <script>
        // Label kolom untuk tampilan kartu di layar sempit.
        (function () {
            const table = document.getElementById('compareTable');
            if (!table) return;
            const heads = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) {
                return th.textContent.trim();
            });
            table.querySelectorAll('tbody tr').forEach(function (row) {
                Array.prototype.forEach.call(row.children, function (cell, index) {
                    if (cell.tagName === 'TD') cell.setAttribute('data-label', heads[index] || '');
                });
            });
        })();

        (function () {
            const input = document.getElementById('priceFilter');
            if (!input) return;
            const rows = Array.prototype.slice.call(document.querySelectorAll('#compareTable tbody tr[data-name]'));
            const empty = document.getElementById('compareEmpty');
            input.addEventListener('input', function () {
                const q = input.value.trim().toLowerCase();
                let shown = 0;
                rows.forEach(function (row) {
                    const match = q === '' || row.getAttribute('data-name').indexOf(q) !== -1;
                    row.style.display = match ? '' : 'none';
                    if (match) shown++;
                });
                if (empty) empty.classList.toggle('hidden', shown !== 0 || rows.length === 0);
            });
        })();
    </script>
</body>
</html>
