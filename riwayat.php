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
// RESELLER ONLY. Data akun hanya milik akun yang login.
// ============================================================
$current_reseller = ark_require_reseller();
$reseller_id = (int)$current_reseller['id'];
$reseller_username = (string)($current_reseller['username'] ?? '');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');

// ============================================================
// RIWAYAT: hanya transaksi COMPLETED milik reseller ini.
// ============================================================
$history = [];
$limited = false;

$sql = "SELECT t.id, t.service_id, t.product_name, t.package_name, t.qty, t.account_data,
               NULLIF(s.name, '') AS service_name
        FROM transactions t
        LEFT JOIN services s ON s.id = t.service_id
        WHERE t.reseller_id = '$reseller_id'
          AND t.status = 'COMPLETED'
          AND t.account_data IS NOT NULL
          AND t.account_data <> ''
        ORDER BY t.id DESC
        LIMIT 201";

$q = mysqli_query($conn, $sql);
$missing_ids = [];
if ($q) {
    while ($row = mysqli_fetch_assoc($q)) {
        if (count($history) >= 200) { $limited = true; break; }

        // Nama produk yang benar-benar dibeli: snapshot transaksi dulu,
        // lalu nama layanan, lalu riwayat transaksi lain untuk layanan yang sama.
        $label = trim((string)$row['product_name']);
        if ($label === '') $label = trim((string)$row['service_name']);
        if ($label === '') $missing_ids[(int)$row['service_id']] = true;

        $history[] = [
            'service_id' => (int)$row['service_id'],
            'label' => $label,
            'qty' => max(1, (int)$row['qty']),
            'accounts' => ark_parse_accounts((string)$row['account_data']),
        ];
    }
}

if (!empty($missing_ids)) {
    $service_names = [];
    $id_list = implode(',', array_map('intval', array_keys($missing_ids)));
    $q_names = mysqli_query($conn, "SELECT service_id, MAX(NULLIF(product_name, '')) AS product_name
                                    FROM transactions
                                    WHERE service_id IN ($id_list) AND product_name IS NOT NULL AND product_name <> ''
                                    GROUP BY service_id");
    if ($q_names) {
        while ($n = mysqli_fetch_assoc($q_names)) {
            $service_names[(int)$n['service_id']] = trim((string)$n['product_name']);
        }
    }
    $q_srv = mysqli_query($conn, "SELECT id, NULLIF(name, '') AS name FROM services WHERE id IN ($id_list)");
    if ($q_srv) {
        while ($n = mysqli_fetch_assoc($q_srv)) {
            $sid = (int)$n['id'];
            if (!isset($service_names[$sid]) || $service_names[$sid] === '') {
                $service_names[$sid] = trim((string)$n['name']);
            }
        }
    }

    $needs_api = [];
    foreach ($history as &$item) {
        if ($item['label'] !== '') continue;
        $name = trim((string)($service_names[$item['service_id']] ?? ''));
        if ($name !== '') {
            $item['label'] = $name;
        } else {
            $needs_api[$item['service_id']] = true;
        }
    }
    unset($item);

    if (!empty($needs_api)) {
        $api_names = ark_product_names_quick(5);
        foreach ($history as &$item) {
            if ($item['label'] !== '') continue;
            $item['label'] = trim((string)($api_names[$item['service_id']] ?? ''));
        }
        unset($item);
    }
}

foreach ($history as &$item) {
    if ($item['label'] === '') $item['label'] = 'Produk';
}
unset($item);

$total_orders = count($history);
?>
<!DOCTYPE html>
<html lang="id" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Riwayat Pesanan - <?= htmlspecialchars($web_name) ?></title>

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <meta name="theme-color" content="#121212">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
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
                        mono: ['"JetBrains Mono"', 'monospace'],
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
                        charcoal: '#161616',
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

        /* Skala teks layar sempit: label terkecil dinaikkan supaya tidak perlu diperbesar manual */
        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
            header a, header button { min-height: 44px; min-width: 44px; }
            .history-card button { min-height: 40px; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col">

    <!-- Navigation Header -->
    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-2">
            <a href="index.php" class="flex items-center gap-2 shrink-0 focus:outline-none" aria-label="ArkPrem Home">
                <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-7 sm:h-8 object-contain">
            </a>

            <div class="flex items-center gap-2">
            <?= ark_head_badge('tw', $current_reseller) ?>
                <a href="appspremium.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-store text-xs"></i>
                    <span class="hidden sm:inline">Katalog</span>
                </a>
                <a href="pricelist.php"
                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">
                    <i class="fa-solid fa-tags text-xs"></i>
                    <span class="hidden sm:inline">Pricelist</span>
                </a>
                <form method="post" action="logout.php" class="inline m-0">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(ark_logout_csrf()) ?>">
                    <button type="submit" title="Keluar akun reseller"
                            class="inline-flex items-center justify-center px-3 py-2 rounded-lg bg-red-500/10 hover:bg-red-500/20 text-red-300 border border-red-500/20 text-xs font-bold transition-colors focus:outline-none">
                        <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                    </button>
                </form>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-10">
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-6 pb-6 border-b border-[#323236]">
            <div>
                <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#1E1E20] border border-[#323236] text-[11px] font-bold text-[#A1A1AA] tracking-wide mb-2">
                    <i class="fa-solid fa-clock-rotate-left text-deepTeal"></i> Tersimpan Permanen
                </div>
                <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight">Riwayat Pesanan</h1>
                <p class="text-xs sm:text-sm text-[#A1A1AA] mt-1 max-w-2xl leading-relaxed">
                    Semua data akun dari pesanan yang sudah selesai tersimpan di sini. Kalau popup atau halaman invoice sempat tertutup, tinggal buka halaman ini.
                </p>
            </div>

            <div class="flex items-center gap-3 self-start md:self-auto">
                <div class="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-[#1E1E20] border border-[#323236] text-[11px] font-bold text-[#A1A1AA]">
                    <i class="fa-solid fa-receipt text-[#9A9AA3]"></i>
                    <span><?= $total_orders ?> pesanan selesai</span>
                </div>
            </div>
        </div>

        <?php if ($total_orders > 0): ?>
        <div class="mb-5 flex flex-col sm:flex-row sm:items-center gap-3">
            <div class="relative flex-1">
                <i class="fa-solid fa-magnifying-glass absolute left-4 top-1/2 -translate-y-1/2 text-xs text-[#9A9AA3]"></i>
                <input id="historySearch" type="search" autocomplete="off" oninput="filterHistory()"
                       placeholder="Cari nama produk..."
                       class="w-full h-11 pl-10 pr-4 rounded-xl bg-[#1E1E20] border border-[#323236] text-sm font-medium text-white placeholder-[#9A9AA3] focus:outline-none focus:border-deepTeal transition-colors">
            </div>
            <span class="text-[11px] font-semibold text-[#9A9AA3] sm:ml-auto">
                Hanya terlihat oleh akun @<?= htmlspecialchars($reseller_username) ?>
            </span>
        </div>
        <?php endif; ?>

        <?php if ($total_orders === 0): ?>
        <div class="bg-[#1E1E20] border border-[#323236] rounded-2xl p-10 text-center">
            <div class="w-14 h-14 rounded-2xl bg-[#27272A] text-[#9A9AA3] flex items-center justify-center text-xl mx-auto mb-4">
                <i class="fa-solid fa-inbox"></i>
            </div>
            <h2 class="text-base font-extrabold mb-1">Belum ada pesanan selesai</h2>
            <p class="text-xs text-[#A1A1AA] max-w-md mx-auto leading-relaxed mb-5">
                Setiap transaksi yang berhasil diproses otomatis muncul di halaman ini beserta data akunnya.
            </p>
            <a href="index.php" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white text-xs font-bold transition-colors">
                <i class="fa-solid fa-store text-xs"></i>
                Buka Katalog
            </a>
        </div>
        <?php else: ?>

        <?php if ($limited): ?>
        <p class="mb-4 text-[11px] font-semibold text-[#9A9AA3]">
            Menampilkan 200 pesanan terbaru. Hubungi admin kalau butuh data yang lebih lama.
        </p>
        <?php endif; ?>

        <div id="historyList" class="space-y-4">
            <?php foreach ($history as $order): ?>
            <?php
                $accounts = $order['accounts'];
                $searchKey = strtolower($order['label']);
            ?>
            <article class="history-card bg-[#1E1E20] border border-[#323236] rounded-2xl p-4 sm:p-5" data-name="<?= htmlspecialchars($searchKey) ?>">
                <?php
                $multi = count($accounts) > 1;
                $first = $accounts[0] ?? [];
                $first_user = trim((string)($first['username'] ?? ''));
                $first_pass = trim((string)($first['password'] ?? ''));
                $first_raw  = trim((string)($first['raw'] ?? ''));
                $single_copy = $order['label'] . "\n";
                if ($first_user !== '') $single_copy .= 'User: ' . $first_user . "\n";
                if ($first_pass !== '') $single_copy .= 'Pass: ' . $first_pass . "\n";
                if ($first_raw !== '') $single_copy = $order['label'] . "\n" . $first_raw . "\n";
                ?>
                <div class="flex items-start justify-between gap-3 mb-4">
                    <div class="flex items-start gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-xl bg-deepTeal/15 text-deepTeal flex items-center justify-center shrink-0">
                            <i class="fa-solid fa-box-open"></i>
                        </div>
                        <div class="min-w-0">
                            <h2 class="text-sm sm:text-base font-extrabold leading-snug break-words"><?= htmlspecialchars($order['label']) ?></h2>
                            <p class="text-[11px] font-semibold text-[#9A9AA3] mt-0.5">
                                <?= count($accounts) ?> akun &middot; <?= (int)$order['qty'] ?> unit
                            </p>
                        </div>
                    </div>
                    <?php if (!$multi): ?>
                    <button type="button"
                            data-copy="<?= htmlspecialchars($single_copy, ENT_QUOTES) ?>"
                            onclick="copyValue(this)"
                            class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-[#121212] hover:bg-[#27272A] border border-[#323236] hover:border-deepTeal text-[#A1A1AA] hover:text-white text-[10px] font-bold transition-colors shrink-0">
                        <i class="fa-solid fa-copy text-[10px]"></i>
                        <span>Salin</span>
                    </button>
                    <?php endif; ?>
                </div>

                <div class="space-y-3">
                    <?php foreach ($accounts as $index => $acc): ?>
                    <?php
                        $user = trim((string)($acc['username'] ?? ''));
                        $pass = trim((string)($acc['password'] ?? ''));
                        $raw  = trim((string)($acc['raw'] ?? ''));
                        $copyText = $order['label'] . "\n";
                        if ($user !== '') $copyText .= 'User: ' . $user . "\n";
                        if ($pass !== '') $copyText .= 'Pass: ' . $pass . "\n";
                        if ($raw !== '') $copyText = $order['label'] . "\n" . $raw . "\n";
                    ?>
                    <div class="rounded-xl border border-[#323236] bg-[#121212] p-3.5 sm:p-4">
                        <?php if ($multi): ?>
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <span class="text-[11px] font-bold text-white truncate">
                                <?= htmlspecialchars($order['label']) ?>
                                <span class="text-[10px] font-semibold text-[#9A9AA3]">&middot; <?= (int)$index + 1 ?>/<?= count($accounts) ?></span>
                            </span>
                            <button type="button"
                                    data-copy="<?= htmlspecialchars($copyText, ENT_QUOTES) ?>"
                                    onclick="copyValue(this)"
                                    class="ml-auto inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-deepTeal text-[#A1A1AA] hover:text-white text-[10px] font-bold transition-colors shrink-0">
                                <i class="fa-solid fa-copy text-[10px]"></i>
                                <span>Salin</span>
                            </button>
                        </div>
                        <?php endif; ?>

                        <?php if ($raw !== ''): ?>
                        <div>
                            <p class="text-[10px] font-bold tracking-wide text-[#9A9AA3] mb-1">DATA AKUN</p>
                            <pre class="font-mono text-xs sm:text-sm font-semibold whitespace-pre-wrap break-all text-white"><?= htmlspecialchars($raw) ?></pre>
                        </div>
                        <?php else: ?>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div class="min-w-0">
                                <p class="text-[10px] font-bold tracking-wide text-[#9A9AA3] mb-1">USER / EMAIL</p>
                                <div class="flex items-center gap-2 rounded-lg bg-[#1E1E20] border border-[#323236] px-3 py-2">
                                    <span class="flex-1 min-w-0 font-mono text-xs sm:text-sm font-semibold break-all select-all <?= $user === '' ? 'text-[#9A9AA3]' : 'text-white' ?>">
                                        <?= $user === '' ? 'Tidak tersedia' : htmlspecialchars($user) ?>
                                    </span>
                                    <?php if ($user !== ''): ?>
                                    <button type="button" data-copy="<?= htmlspecialchars($user, ENT_QUOTES) ?>" onclick="copyValue(this)"
                                            class="shrink-0 w-8 h-8 rounded-md bg-[#27272A] hover:bg-[#323236] border border-[#323236] hover:border-deepTeal text-[#A1A1AA] hover:text-white transition-colors"
                                            title="Salin user atau email" aria-label="Salin user atau email">
                                        <i class="fa-solid fa-copy text-[10px]"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="min-w-0">
                                <p class="text-[10px] font-bold tracking-wide text-[#9A9AA3] mb-1">PASSWORD</p>
                                <div class="flex items-center gap-2 rounded-lg bg-[#1E1E20] border border-[#323236] px-3 py-2">
                                    <span class="flex-1 min-w-0 font-mono text-xs sm:text-sm font-semibold break-all select-all <?= $pass === '' ? 'text-[#9A9AA3]' : 'text-white' ?>">
                                        <?= $pass === '' ? 'Tidak tersedia' : htmlspecialchars($pass) ?>
                                    </span>
                                    <?php if ($pass !== ''): ?>
                                    <button type="button" data-copy="<?= htmlspecialchars($pass, ENT_QUOTES) ?>" onclick="copyValue(this)"
                                            class="shrink-0 w-8 h-8 rounded-md bg-[#27272A] hover:bg-[#323236] border border-[#323236] hover:border-deepTeal text-[#A1A1AA] hover:text-white transition-colors"
                                            title="Salin password" aria-label="Salin password">
                                        <i class="fa-solid fa-copy text-[10px]"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </article>
            <?php endforeach; ?>
        </div>

        <div id="historyEmpty" class="hidden bg-[#1E1E20] border border-[#323236] rounded-2xl p-8 text-center mt-4">
            <p class="text-xs font-bold">Produk tidak ditemukan</p>
            <p class="text-[11px] text-[#A1A1AA] mt-1">Coba kata kunci lain dari nama produk.</p>
        </div>
        <?php endif; ?>

        <p class="text-[11px] text-[#9A9AA3] mt-8 leading-relaxed">
            Data akun hanya bisa dibuka oleh akun reseller yang melakukan pembelian. Jangan bagikan akses login portal ke pihak lain.
        </p>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script>
        function copyFallback(text) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            let ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(area);
            return ok;
        }

        function toast(message) {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: message,
                showConfirmButton: false,
                timer: 1400,
                timerProgressBar: true
            });
        }

        function copyValue(btn) {
            const text = btn.getAttribute('data-copy') || '';
            if (!text) return;
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () {
                    toast('Data akun disalin');
                }).catch(function () {
                    copyFallback(text) ? toast('Data akun disalin') : toast('Gagal menyalin');
                });
                return;
            }
            copyFallback(text) ? toast('Data akun disalin') : toast('Gagal menyalin');
        }

        function filterHistory() {
            const input = document.getElementById('historySearch');
            if (!input) return;
            const term = input.value.trim().toLowerCase();
            const cards = document.querySelectorAll('.history-card');
            let visible = 0;
            cards.forEach(function (card) {
                const match = !term || (card.getAttribute('data-name') || '').indexOf(term) !== -1;
                card.classList.toggle('hidden', !match);
                if (match) visible++;
            });
            const empty = document.getElementById('historyEmpty');
            if (empty) empty.classList.toggle('hidden', visible !== 0);
        }
    </script>
</body>
</html>
