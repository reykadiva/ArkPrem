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
 * Tampilan memakai sistem visual di assets/css/app.css.
 */
require 'config.php';
require 'core.php';
require __DIR__ . '/includes/arbakti/init.php';

// Halaman publik hanya membaca sesi. Kunci sesi dilepas lebih awal supaya
// permintaan bersamaan tidak saling menunggu dan worker tidak menumpuk.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();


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
// Poster dipakai sebagai scene hero, potongan subjek dipakai di kartu.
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
        'name' => 'Bot WA & Telegram',
        'desc' => 'Bot pesan otomatis untuk jualan, CS, dan notifikasi order di WhatsApp atau Telegram.',
        'art'  => 'assets/services/bot-wa.webp',
        'live' => true,
        'href' => 'botwa.php',
        'cta'  => 'Lihat produk',
    ],
    [
        'code' => '04',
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

$slides = [];
foreach (['slides1.webp', 'slides2.webp', 'slide3.webp', 'slide4.webp'] as $slideFile) {
    $slidePath = 'assets/main_page_slides/' . $slideFile;
    if (!is_file(__DIR__ . '/' . $slidePath)) continue;
    $dim = @getimagesize(__DIR__ . '/' . $slidePath);
    $slides[] = ['file' => $slidePath, 'w' => $dim ? $dim[0] : 1600, 'h' => $dim ? $dim[1] : 900];
}

// ============================================================
// ETALASE BERGULIR
// Isinya produk satuan per game, bukan kartu kategori layanan.
// ============================================================
$shelf_games = [
    // nama di database, label kartu, berkas gambar
    ['MOBILE LEGENDS',        'Mobile Legends',        'mobile-legends'],
    ['FREE FIRE',             'Free Fire',             'free-fire'],
    ['PUBG MOBILE',           'PUBG Mobile',           'pubg-mobile'],
    ['Valorant',              'Valorant',              'valorant'],
    ['Honor of Kings',        'Honor of Kings',        'honor-of-kings'],
    ['Genshin Impact',        'Genshin Impact',        'genshin-impact'],
    ['Call of Duty MOBILE',   'Call of Duty Mobile',   'call-of-duty-mobile'],
    ['Arena Breakout',        'Arena Breakout',        'arena-breakout'],
    ['Blood Strike',          'Blood Strike',          'blood-strike'],
    ['Wuthering Waves',       'Wuthering Waves',       'wuthering-waves'],
    ['Zenless Zone Zero',     'Zenless Zone Zero',     'zenless-zone-zero'],
    ['Honkai Star Rail',      'Honkai Star Rail',      'honkai-star-rail'],
    ['Magic Chess',           'Magic Chess',           'magic-chess'],
    ['Sausage Man',           'Sausage Man',           'sausage-man'],
    ['Super Sus',             'Super Sus',             'super-sus'],
    ['Growtopia',             'Growtopia',             'growtopia'],
    ['Zepeto',                'Zepeto',                'zepeto'],
    ['Aniimo',                'Aniimo',                'aniimo'],
    ['Where Winds Meet',      'Where Winds Meet',      'where-winds-meet'],
    ['Metal Slug Awakening',  'Metal Slug Awakening',  'metal-slug-awakening'],
    ['Tom and Jerry : Chase', 'Tom and Jerry Chase',   'tom-and-jerry-chase'],
];

$shelf = [];
foreach ($shelf_games as $g) {
    $file = 'assets/games/' . $g[2] . '.webp';
    if (!is_file(__DIR__ . '/' . $file)) continue;
    $shelf[] = [
        'name' => $g[1],
        'img'  => $file,
        'href' => 'topup.php?brand=' . urlencode($g[0]),
    ];
}

// Satu putaran jalur: jumlah kartu x (175 + 16) px, sekitar 62 px per detik.
$shelf_dur = max(30, (int)round(count($shelf) * 191 / 62));

// ============================================================
// INDEKS PENCARIAN CEPAT
// Gabungan katalog Top Up, Sosmed, Akun Premium, dan Bot WA.
// ============================================================
$search_items = [];
$seen = [];

$add = function ($label, $cat, $href, $icon = '') use (&$search_items, &$seen) {
    $label = trim((string)$label);
    if ($label === '') return;
    $key = mb_strtolower($label) . '|' . $cat;
    if (isset($seen[$key])) return;
    $seen[$key] = true;
    $search_items[] = ['l' => $label, 'c' => $cat, 'h' => $href, 'i' => $icon];
};

foreach ($shelf_games as $g) {
    $file = 'assets/games/' . $g[2] . '.webp';
    $add($g[1], 'Top Up Game', 'topup.php?brand=' . urlencode($g[0]), is_file(__DIR__ . '/' . $file) ? $file : '');
}
foreach (arb_sosmed_platform_list() as $canon => $info) {
    $asset = arb_sosmed_asset($canon);
    $add($canon, 'Sosmed Booster', 'sosmed.php?p=' . urlencode($canon), $asset);
}
if ($conn) {
    $q_prem = mysqli_query($conn, "SELECT name FROM services WHERE order_type='automatic' AND name<>'' ORDER BY id ASC LIMIT 80");
    if ($q_prem) while ($r = mysqli_fetch_assoc($q_prem)) {
        $add((string)$r['name'], 'Akun Premium', 'appspremium.php');
    }
}
foreach (ark_manual_catalog() as $mp) {
    $add((string)($mp['name'] ?? ''), 'Bot WA', 'botwa.php');
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ArkPrem - Layanan Digital Otomatis</title>

    <meta name="description" content="ArkPrem: akun premium, top up game, sosmed booster, dan bot WhatsApp/Telegram. Pembayaran QRIS otomatis 24 jam.">
    <meta name="robots" content="index, follow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/cats.css') ?>" rel="stylesheet">
    <style>
    /* pencarian navbar */
    .nav-search { position: relative; flex: 1 1 auto; max-width: 420px; margin: 0 16px; }
    .ns-box { display: flex; align-items: center; gap: 8px; height: 38px; padding: 0 12px;
        border-radius: 10px; border: 1px solid var(--border); background: var(--raise); color: var(--text-3); }
    .ns-box:focus-within { border-color: var(--accent-line); color: var(--text-2); }
    .ns-box input { flex: 1 1 auto; min-width: 0; height: 100%; border: 0; outline: none; background: transparent;
        color: var(--text); font-family: inherit; font-size: 12.5px; }
    .ns-box input::placeholder { color: #7C7F88; }
    .ns-list { position: absolute; left: 0; right: 0; top: calc(100% + 8px); z-index: 60;
        max-height: 340px; overflow-y: auto; padding: 6px;
        border-radius: 12px; border: 1px solid var(--border-strong); background: #16171A;
        box-shadow: 0 24px 44px -24px rgba(0, 0, 0, .95); }
    .ns-row { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 8px;
        color: var(--text); cursor: pointer; }
    .ns-row[aria-selected="true"], .ns-row:hover { background: rgba(14, 149, 148, .12); }
    .ns-art { flex: 0 0 auto; width: 26px; height: 26px; border-radius: 6px; overflow: hidden;
        display: grid; place-items: center; background: var(--panel); border: 1px solid var(--border);
        font-size: 11px; font-weight: 800; color: var(--text-2); }
    .ns-art img { width: 100%; height: 100%; object-fit: cover; }
    .ns-label { flex: 1 1 auto; min-width: 0; font-size: 12.5px; font-weight: 700;
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ns-cat { flex: 0 0 auto; font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase;
        color: var(--text-3); border: 1px solid var(--border); border-radius: 6px; padding: 2px 6px; }
    .ns-empty { padding: 12px 10px; font-size: 12px; color: var(--text-3); }
    .top-buyer { display: flex; align-items: center; gap: 8px; flex: 0 0 auto; }
    .top-buyer .btn { min-height: 38px; padding: 0 12px; font-size: 12px; }
    @media (max-width: 900px) {
        .nav-search { display: none; }
        .top-buyer .btn span { display: none; }
    }
    /* edge fade panggung sorotan */
    .hero-slider::before, .hero-slider::after {
        content: ""; position: absolute; top: 0; bottom: 0; width: 96px; z-index: 6; pointer-events: none;
    }
    .hero-slider::before { left: 0; background: linear-gradient(90deg, #121212 12%, rgba(18, 18, 18, 0)); }
    .hero-slider::after { right: 0; background: linear-gradient(270deg, #121212 12%, rgba(18, 18, 18, 0)); }
    @media (max-width: 767px) {
        .hero-slider::before, .hero-slider::after { width: 44px; }
    }
    </style>
</head>
<body>

<header class="topbar">
    <div class="wrap topbar-in">
        <a class="brand" href="index.php" aria-label="<?= htmlspecialchars($web_name) ?>">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36" data-no-media>
        </a>

        <div class="nav-search" id="navSearch">
            <div class="ns-box">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
                <input id="navQ" type="search" role="combobox" aria-expanded="false" aria-controls="nsList" aria-autocomplete="list"
                       autocomplete="off" placeholder="Cari game atau layanan..." aria-label="Cari game atau layanan">
            </div>
            <div class="ns-list" id="nsList" role="listbox" aria-label="Saran pencarian" hidden></div>
        </div>

        <?php if ($is_reseller): ?>
        <div class="top-actions">
            <?= ark_head_badge('css', $current_reseller) ?>
            <?= ark_head_riwayat('css') ?>
            <form method="post" action="logout.php" style="display:contents">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(ark_logout_csrf()) ?>">
                <button type="submit" class="top-exit" title="Keluar akun reseller" aria-label="Logout akun reseller">
                    <svg viewBox="0 0 512 512" fill="currentColor" aria-hidden="true"><path d="M502.6 278.6c12.5-12.5 12.5-32.8 0-45.3l-128-128c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L402.7 224 192 224c-17.7 0-32 14.3-32 32s14.3 32 32 32l210.7 0-73.4 73.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0l128-128zM160 96c17.7 0 32-14.3 32-32s-14.3-32-32-32L96 32C43 32 0 75 0 128L0 384c0 53 43 96 96 96l64 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l-64 0c-17.7 0-32-14.3-32-32l0-256c0-17.7 14.3-32 32-32l64 0z"/></svg>
                    <span class="top-label">Logout</span>
                </button>
            </form>
        </div>
        <?php else: ?>
        <div class="top-buyer">
            <a href="cek_pesanan.php" class="btn btn-ghost btn-sm">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 11l2 2 4-4"/><path d="M4 5h16v14H4z"/></svg>
                Cek Pesanan
            </a>
            <a href="login.php" class="btn btn-cta btn-sm">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg>
                Login Reseller
            </a>
        </div>
        <?php endif; ?>
    </div>
</header>

<main class="wrap page">
    <h1 class="sr-only">ArkPrem</h1>

    <script>
    (function () {
        var items = <?= json_encode($search_items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
        var wrap = document.getElementById('navSearch');
        var input = document.getElementById('navQ');
        var list = document.getElementById('nsList');
        if (!wrap || !input || !list || !items || !items.length) return;
        var active = -1;
        var current = [];
        var MAX = 8;

        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            active = -1;
        }

        function score(label, q) {
            var l = label.toLowerCase();
            if (l === q) return 0;
            if (l.indexOf(q) === 0) return 1;
            var words = l.split(/\s+/);
            for (var i = 0; i < words.length; i++) if (words[i].indexOf(q) === 0) return 2;
            return l.indexOf(q) !== -1 ? 3 : -1;
        }

        function render(q) {
            var ql = q.trim().toLowerCase();
            if (!ql) { close(); return; }
            var hits = [];
            items.forEach(function (it, idx) {
                var s = score(it.l, ql);
                if (s >= 0) hits.push({ it: it, s: s, i: idx });
            });
            hits.sort(function (a, b) { return a.s - b.s || a.i - b.i; });
            current = hits.slice(0, MAX).map(function (h) { return h.it; });
            list.replaceChildren();
            if (!current.length) {
                var p = document.createElement('p');
                p.className = 'ns-empty';
                p.textContent = 'Tidak ada hasil untuk "' + q.trim() + '".';
                list.appendChild(p);
            } else {
                current.forEach(function (it, i) {
                    var a = document.createElement('a');
                    a.className = 'ns-row';
                    a.href = it.h;
                    a.setAttribute('role', 'option');
                    a.setAttribute('aria-selected', 'false');
                    a.dataset.i = i;
                    var art = document.createElement('span');
                    art.className = 'ns-art';
                    art.textContent = it.l.charAt(0).toUpperCase();
                    if (it.i) {
                        var img = document.createElement('img');
                        img.alt = '';
                        img.addEventListener('load', function () { art.textContent = ''; art.appendChild(img); });
                        img.addEventListener('error', function () { img.remove(); });
                        img.src = it.i;
                    }
                    var label = document.createElement('span');
                    label.className = 'ns-label';
                    label.textContent = it.l;
                    var cat = document.createElement('span');
                    cat.className = 'ns-cat';
                    cat.textContent = it.c;
                    a.appendChild(art); a.appendChild(label); a.appendChild(cat);
                    a.addEventListener('mouseenter', function () { setActive(i); });
                    list.appendChild(a);
                });
            }
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            active = -1;
        }

        function setActive(i) {
            active = i;
            Array.prototype.forEach.call(list.querySelectorAll('.ns-row'), function (row, idx) {
                row.setAttribute('aria-selected', idx === i ? 'true' : 'false');
            });
        }

        function open() {
            var row = list.querySelector('.ns-row[aria-selected="true"]');
            if (row) { window.location.href = row.getAttribute('href'); return; }
            if (current.length) window.location.href = current[0].h;
        }

        input.addEventListener('input', function () { render(input.value); });
        input.addEventListener('focus', function () { if (input.value.trim()) render(input.value); });
        input.addEventListener('keydown', function (e) {
            var rows = list.querySelectorAll('.ns-row');
            if (e.key === 'ArrowDown' && rows.length) { e.preventDefault(); setActive((active + 1) % rows.length); }
            else if (e.key === 'ArrowUp' && rows.length) { e.preventDefault(); setActive((active - 1 + rows.length) % rows.length); }
            else if (e.key === 'Enter') { e.preventDefault(); open(); }
            else if (e.key === 'Escape') { close(); }
        });
        document.addEventListener('click', function (e) {
            if (!wrap.contains(e.target)) close();
        });
        document.addEventListener('focusin', function (e) {
            if (!wrap.contains(e.target)) close();
        });
    })();
    </script>

    <?php if (!empty($slides)): ?>
    <section class="hero-slider" aria-roledescription="carousel" aria-label="Sorotan ArkPrem">
        <div class="ark-cat ark-cat-hero-wave">
            <img src="assets/cats/kucing_10_lambai.png" alt="" width="88" height="82" loading="eager" decoding="async" aria-hidden="true" draggable="false">
        </div>
        <div class="slide-stage" id="slideStage" tabindex="0">
            <div class="slide-track" id="slideTrack">
                <?php foreach ($slides as $i => $slide): ?>
                <div class="slide<?= $i === 0 ? ' is-active' : '' ?>" data-i="<?= $i ?>">
                    <img src="<?= htmlspecialchars($slide['file']) ?>" alt="Sorotan ArkPrem <?= $i + 1 ?>" width="<?= (int)$slide['w'] ?>" height="<?= (int)$slide['h'] ?>" <?= $i === 0 ? 'fetchpriority="high" ' : '' ?>decoding="async">
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="button" class="slide-nav prev" id="slidePrev" aria-label="Sorotan sebelumnya">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg>
        </button>
        <button type="button" class="slide-nav next" id="slideNext" aria-label="Sorotan berikutnya">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
        </button>
        <div class="slide-dots" id="slideDots" role="tablist" aria-label="Pilih slide">
            <?php foreach ($slides as $i => $slide): ?>
            <button type="button" class="dot" role="tab" aria-label="Slide <?= $i + 1 ?>" aria-current="<?= $i === 0 ? 'true' : 'false' ?>" data-i="<?= $i ?>"></button>
            <?php endforeach; ?>
        </div>
    </section>
    <script>
    (function () {
        var stage = document.getElementById('slideStage');
        var track = document.getElementById('slideTrack');
        var slider = stage ? stage.closest('.hero-slider') : null;
        if (!stage || !track) return;
        var real = Array.prototype.slice.call(track.children);
        var total = real.length;
        if (total < 2) return;

        // Dua clone di tiap ujung supaya pratinjau kiri dan kanan selalu terisi,
        // termasuk saat berada di slide pertama atau terakhir.
        var CLONES = Math.min(2, total);
        var head = real.slice(total - CLONES).map(function (s) { return s.cloneNode(true); });
        var tail = real.slice(0, CLONES).map(function (s) { return s.cloneNode(true); });
        head.concat(tail).forEach(function (c) {
            c.setAttribute('aria-hidden', 'true');
            c.removeAttribute('data-i');
        });
        head.reverse().forEach(function (c) { track.insertBefore(c, track.firstChild); });
        tail.forEach(function (c) { track.appendChild(c); });

        var slides = Array.prototype.slice.call(track.children);
        var FIRST = CLONES;
        var LAST = CLONES + total - 1;
        var pos = FIRST;
        var dots = Array.prototype.slice.call(document.querySelectorAll('#slideDots .dot'));
        var prevBtn = document.getElementById('slidePrev');
        var nextBtn = document.getElementById('slideNext');
        var timer = null;
        var lock = 0;
        var lockFallback = 0;
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var DURATION = 450;
        var HOLD = 5000;
        var layout = { slide: 0, gap: 0, step: 0 };

        function measure() {
            var S = stage.clientWidth || 1;
            var narrow = S < 768;
            var pct = narrow ? 0.82 : 0.58;
            var maxW = narrow ? S : 740;
            var W = Math.min(S * pct, maxW);
            var gap = narrow ? 8 : 18;
            layout = { stage: S, slide: W, gap: gap, step: W + gap };
            stage.style.setProperty('--slide-w', W.toFixed(1) + 'px');
            stage.style.setProperty('--slide-gap', gap + 'px');
            stage.style.height = (W * 9 / 16 + 14).toFixed(1) + 'px';
            if (prevBtn) {
                prevBtn.style.left = ((S - W) / 2 + 10).toFixed(1) + 'px';
                prevBtn.style.top = (W * 9 / 16 / 2).toFixed(1) + 'px';
            }
            if (nextBtn) {
                nextBtn.style.right = ((S - W) / 2 + 10).toFixed(1) + 'px';
                nextBtn.style.top = (W * 9 / 16 / 2).toFixed(1) + 'px';
            }
            return layout;
        }

        function offsetFor(p) {
            return (layout.stage - layout.slide) / 2 - p * layout.step;
        }

        function realIndex() {
            return ((pos - FIRST) % total + total) % total;
        }

        function paint(instant) {
            var now = instant === false || reduce;
            if (now) track.classList.add('no-anim');
            track.style.transform = 'translateY(-50%) translateX(' + offsetFor(pos).toFixed(2) + 'px)';
            slides.forEach(function (el, i) {
                var d = i - pos;
                var near = Math.abs(d) === 1;
                el.className = 'slide' + (d === 0 ? ' is-active' : (near ? ' is-near' : ''));
            });
            var r = realIndex();
            dots.forEach(function (d, i) { d.setAttribute('aria-current', i === r ? 'true' : 'false'); });
            if (now) {
                void track.offsetWidth;
                window.requestAnimationFrame(function () { track.classList.remove('no-anim'); });
            }
        }

        function unlock() {
            window.clearTimeout(lockFallback);
            lock = 0;
        }

        function settle() {
            if (pos < FIRST) { pos += total; paint(false); }
            else if (pos > LAST) { pos -= total; paint(false); }
        }

        track.addEventListener('transitionend', function (e) {
            if (e.target !== track || e.propertyName !== 'transform') return;
            settle();
            unlock();
        });

        function step(delta) {
            if (lock) return;
            lock = 1;
            window.clearTimeout(lockFallback);
            lockFallback = window.setTimeout(function () { settle(); unlock(); }, DURATION + 260);
            pos += delta;
            paint();
        }

        function jump(target) {
            if (lock) return;
            var from = pos;
            var direct = target - from;
            // Ujung terdekat memakai clone supaya putaran tidak melompat jauh.
            if (target === FIRST && from === LAST) { step(1); return; }
            if (target === LAST && from === FIRST) { step(-1); return; }
            lock = 1;
            window.clearTimeout(lockFallback);
            lockFallback = window.setTimeout(function () { settle(); unlock(); }, DURATION + 420);
            pos = direct === 0 ? from : target;
            paint();
        }

        function restart() {
            if (reduce) return;
            window.clearInterval(timer);
            timer = window.setInterval(function () { step(1); }, HOLD);
        }
        function pause() { window.clearInterval(timer); timer = null; }

        dots.forEach(function (d, i) {
            d.addEventListener('click', function () { jump(FIRST + i); restart(); });
        });
        slides.forEach(function (el, i) {
            el.addEventListener('click', function () {
                if (i === pos) return;
                var d = i - pos;
                if (Math.abs(d) > CLONES) return;
                step(d);
                restart();
            });
        });
        if (prevBtn) prevBtn.addEventListener('click', function () { step(-1); restart(); });
        if (nextBtn) nextBtn.addEventListener('click', function () { step(1); restart(); });
        stage.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowRight') { e.preventDefault(); step(1); restart(); }
            if (e.key === 'ArrowLeft') { e.preventDefault(); step(-1); restart(); }
        });
        stage.addEventListener('mouseenter', pause);
        stage.addEventListener('mouseleave', restart);
        stage.addEventListener('focusin', pause);
        stage.addEventListener('focusout', restart);
        stage.addEventListener('pointerdown', pause);
        window.addEventListener('pageshow', function () { measure(); pause(); paint(false); restart(); });
        window.addEventListener('resize', function () {
            window.clearTimeout(lockFallback);
            lock = 0;
            measure();
            paint(false);
        });

        measure();
        paint(false);
        requestAnimationFrame(function () { paint(); });
        restart();
    })();
    </script>
    <?php endif; ?>

    <!-- Kategori layanan -->
    <section id="layanan" aria-labelledby="layananTitle">
        <div class="section-head">
            <h2 id="layananTitle">Kategori layanan</h2>
            <p class="hint"><?= (int)$active_services ?> dari <?= (int)$total_services ?> tersedia</p>
        </div>

        <div class="svc-strip">
            <?php foreach ($services as $svc): ?>
            <?php $subject = preg_replace('/\.webp$/', '-subject.webp', (string)$svc['art']); ?>
            <?php $hasArt = $subject !== '' && is_file(__DIR__ . '/' . $subject); ?>
            <?php if (!empty($svc['live'])): ?>
            <a class="svc-tile" href="<?= htmlspecialchars($svc['href']) ?>">
            <?php else: ?>
            <div class="svc-tile">
            <?php endif; ?>
                <?php if ($svc['code'] === '02'): ?>
                <div class="ark-cat ark-cat-svc-peek">
                    <img src="assets/cats/kucing_02_ngintip_tepi.png" alt="" width="56" height="52" loading="lazy" decoding="async" aria-hidden="true" draggable="false">
                </div>
                <?php elseif ($svc['code'] === '03'): ?>
                <div class="ark-cat ark-cat-svc-sleep">
                    <img src="assets/cats/kucing_04_tidur_meringkuk.png" alt="" width="62" height="48" loading="lazy" decoding="async" aria-hidden="true" draggable="false">
                </div>
                <?php endif; ?>
                <?php if ($hasArt): ?>
                <img class="svc-tile-art" src="<?= htmlspecialchars($subject) ?>" alt="" width="112" height="168" decoding="async" fetchpriority="low" data-no-media>
                <?php endif; ?>
                <div>
                    <b><?= htmlspecialchars($svc['name']) ?></b>
                    <span><?= htmlspecialchars($svc['cta']) ?></span>
                </div>
            <?php if (!empty($svc['live'])): ?>
            </a>
            <?php else: ?>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </section>
</main>

<?php /* Pemisah antar bagian: garis oranye ke teal dengan emblem wajik di tengah. */ ?>
<div class="rule-divider wrap" role="presentation" aria-hidden="true">
    <span class="rule-line rule-line-left"></span>
    <span class="rule-mark">
        <span class="rule-core"></span>
    </span>
    <span class="rule-line rule-line-right"></span>
</div>

<?php if (!empty($shelf)): ?>
<section class="shelf" aria-label="Etalase layanan ArkPrem" style="--shelf-dur: <?= (int)$shelf_dur ?>s">
    <div class="shelf-mask">
        <div class="shelf-track">
            <?php for ($copy = 0; $copy < 2; $copy++): ?>
            <div class="shelf-set"<?= $copy === 1 ? ' aria-hidden="true"' : '' ?>>
                <?php foreach ($shelf as $item): ?>
                <a class="shelf-card" href="<?= htmlspecialchars($item['href']) ?>"<?= $copy === 1 ? ' tabindex="-1"' : '' ?>>
                    <img src="<?= htmlspecialchars($item['img']) ?>" alt="" width="175" height="235" loading="lazy" decoding="async">
                    <b><?= htmlspecialchars($item['name']) ?></b>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endfor; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<div class="rule-divider rule-divider--gap wrap" role="presentation" aria-hidden="true">
    <span class="rule-line rule-line-left"></span>
    <span class="rule-mark"><span class="rule-core"></span></span>
    <span class="rule-line rule-line-right"></span>
</div>

<section class="testi wrap" aria-labelledby="testiTitle">
    <div class="testi-head">
        <span class="testi-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="19" height="19" fill="currentColor"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5l-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg>
        </span>
        <h2 id="testiTitle">Testimoni Pembeli</h2>
        <p class="testi-sub">
            <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5l-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg>
            Rating 4.9/5 dari 1.200+ transaksi sukses
        </p>
    </div>

    <div class="testi-grid">
        <article class="testi-card">
            <div class="ark-cat ark-cat-testi-love">
                <img src="assets/cats/kucing_19_jatuh_cinta.png" alt="" width="60" height="58" loading="lazy" decoding="async" aria-hidden="true" draggable="false">
            </div>
            <div class="testi-stars" aria-label="5 dari 5 bintang">
                <?php for ($i = 0; $i < 5; $i++): ?><svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5l-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg><?php endfor; ?>
            </div>
            <p class="testi-text">Udah join reseller di sini lumayan lama, harga modal buat top up game sama sosmed booster-nya beneran bersaing buat dijual lagi. Pernah sekali orderan buyerku nyangkut, adminnya langsung tanggung jawab bantu follow up sampai tuntas dan aman.</p>
            <div class="testi-foot">
                <span class="testi-name">Dzahara P.
                    <svg class="testi-check" viewBox="0 0 24 24" width="13" height="13" fill="currentColor" role="img" aria-label="Terverifikasi"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4.7 7.6-5.4 5.4a1 1 0 0 1-1.4 0L7.3 12.4l1.4-1.4 1.9 1.9 4.7-4.7z"/></svg>
                </span>
                <span class="testi-badge testi-badge-gold">Reseller Terverifikasi</span>
            </div>
        </article>

        <article class="testi-card">
            <div class="testi-stars" aria-label="5 dari 5 bintang">
                <?php for ($i = 0; $i < 5; $i++): ?><svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5l-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg><?php endfor; ?>
            </div>
            <p class="testi-text">Awalnya cuma coba langganan Akun Premium, eh malah keterusan pakai Bot WA-nya juga karena praktis banget. Pas akun sempat minta verifikasi ulang, adminnya gercep banget garansian gapernah kurang dari 1x24 jam.</p>
            <div class="testi-foot">
                <span class="testi-name">Jannah H.
                    <svg class="testi-check" viewBox="0 0 24 24" width="13" height="13" fill="currentColor" role="img" aria-label="Terverifikasi"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4.7 7.6-5.4 5.4a1 1 0 0 1-1.4 0L7.3 12.4l1.4-1.4 1.9 1.9 4.7-4.7z"/></svg>
                </span>
                <span class="testi-badge">Buyer &bull; Akun Premium &amp; Bot WA</span>
            </div>
        </article>

        <article class="testi-card">
            <div class="testi-stars" aria-label="5 dari 5 bintang">
                <?php for ($i = 0; $i < 5; $i++): ?><svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5l-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg><?php endfor; ?>
            </div>
            <p class="testi-text">Top up game tengah malam pakai QRIS langsung masuk hitungan detik, layanan sosmed-nya juga stabil. Kalaupun ada kendala teknis, adminnya langsung bertanggung jawab penuh beresin sampai kelar kalau memang lagi standby.</p>
            <div class="testi-foot">
                <span class="testi-name">Axel J.
                    <svg class="testi-check" viewBox="0 0 24 24" width="13" height="13" fill="currentColor" role="img" aria-label="Terverifikasi"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4.7 7.6-5.4 5.4a1 1 0 0 1-1.4 0L7.3 12.4l1.4-1.4 1.9 1.9 4.7-4.7z"/></svg>
                </span>
                <span class="testi-badge">Buyer &bull; Top Up Game &amp; Sosmed</span>
            </div>
        </article>
    </div>
</section>

<?php
$faq = [
    [
        'q' => 'Bagaimana jika saya memiliki masalah transaksi?',
        'a' => 'Kamu dapat langsung menghubungi Admin melalui WhatsApp yang tercantum pada website ini untuk mendapatkan bantuan penanganan secara langsung.',
    ],
    [
        'q' => 'Kenapa pesanan belum masuk dan status transaksi "Refund"?',
        'a' => 'Status Refund berarti pesanan gagal diproses dan dana dikembalikan. Silakan cek kembali data tujuan lalu ulangi pemesanan. Jika dana refund belum masuk, silakan hubungi Admin secara langsung.',
    ],
    [
        'q' => 'Apakah pesanan yang sudah dibayar bisa dibatalkan?',
        'a' => 'Pesanan yang sudah dibayar dan masuk antrean sistem tidak dapat dibatalkan karena langsung diproses secara otomatis.',
    ],
    [
        'q' => 'Bagaimana jika status transaksi saya "Proses"?',
        'a' => 'Status Proses berarti pesanan sedang diproses oleh sistem. Umumnya selesai dalam hitungan detik hingga beberapa menit, mohon tunggu sebentar.',
    ],
    [
        'q' => 'Bagaimana jika ada pertanyaan selain yang di atas?',
        'a' => 'Hubungi Admin kami lewat WhatsApp yang tercantum di website, kami siap membantu kendala dan pertanyaan kamu.',
    ],
    [
        'q' => 'Bagaimana cara mengecek invoice dan status pemesanan?',
        'a' => 'Untuk Reseller, silakan buka menu Riwayat yang ada di pojok kanan atas website. Sementara untuk Buyer, silakan hubungi Admin secara langsung untuk pengecekan invoice dan status pesanan.',
    ],
];
?>

<section class="faq wrap" aria-labelledby="faqTitle">
    <div class="faq-head">
        <span class="faq-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.2 9a3 3 0 1 1 4.4 2.7c-.9.5-1.6 1.2-1.6 2.3v.5"/><path d="M12 18.4h.01"/></svg>
        </span>
        <h2 id="faqTitle">FAQ</h2>
    </div>

    <div class="faq-list">
        <?php foreach ($faq as $i => $row): $n = $i + 1; ?>
        <div class="faq-item">
            <h3>
                <button type="button" class="faq-q" id="faq-q<?= $n ?>" aria-expanded="false" aria-controls="faq-a<?= $n ?>">
                    <span class="faq-num" aria-hidden="true"><?= $n ?></span>
                    <span class="faq-text"><?= htmlspecialchars($row['q']) ?></span>
                    <span class="faq-sign" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                    </span>
                </button>
            </h3>
            <div class="faq-a" id="faq-a<?= $n ?>" role="region" aria-labelledby="faq-q<?= $n ?>">
                <div class="faq-a-in">
                    <p><?= htmlspecialchars($row['a']) ?></p>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<script>
(function () {
    var items = Array.prototype.slice.call(document.querySelectorAll('.faq-item'));
    if (!items.length) return;
    function setOpen(item, open) {
        item.classList.toggle('is-open', open);
        var btn = item.querySelector('.faq-q');
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    items.forEach(function (item) {
        var btn = item.querySelector('.faq-q');
        if (!btn) return;
        btn.addEventListener('click', function () {
            var open = !item.classList.contains('is-open');
            items.forEach(function (other) { if (other !== item) setOpen(other, false); });
            setOpen(item, open);
        });
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>


<?php if (!$is_reseller && empty($_COOKIE[ARK_MODE_COOKIE])): ?>
<div id="roleGate" class="gate" role="dialog" aria-modal="true" aria-labelledby="roleGateTitle">
    <div class="gate-backdrop" data-gate-close="buyer"></div>
    <div class="gate-card">
        <div class="ark-cat ark-cat-modal-peek">
            <img src="assets/cats/kucing_02_ngintip_tepi.png" alt="" width="68" height="64" loading="eager" decoding="async" aria-hidden="true" draggable="false">
        </div>
        <div class="gate-head">
            <div>
                <h2 id="roleGateTitle">Mau masuk sebagai apa?</h2>
                <p>Harga dan tampilan katalog menyesuaikan pilihanmu. Bisa diganti kapan saja.</p>
            </div>
            <button type="button" class="gate-close" onclick="dismissRoleGate()" aria-label="Tutup pilihan role">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>
        <div class="gate-grid">
            <button type="button" class="gate-opt" data-buyer onclick="dismissRoleGate()">
                <div class="ark-cat ark-cat-modal-buyer">
                    <img src="assets/cats/kucing_16_kedip_melet.png" alt="" width="46" height="52" loading="eager" decoding="async" aria-hidden="true" draggable="false">
                </div>
                <span class="gate-ico"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M7 8V6.5a5 5 0 0 1 10 0V8h2.5a1 1 0 0 1 1 1.08l-1.1 10A2 2 0 0 1 17.42 21H6.58a2 2 0 0 1-1.99-1.84l-1.1-10A1 1 0 0 1 4.5 8H7Zm2 0h6V6.5a3 3 0 0 0-6 0V8Z"/></svg></span>
                <b>Masuk sebagai Buyer</b>
                <span>Belanja tanpa login. Harga Buyer tampil di katalog.</span>
                <span class="go">Jelajahi layanan <svg viewBox="0 0 24 24" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
            </button>
            <a href="login.php" class="gate-opt reseller">
                <div class="ark-cat ark-cat-modal-reseller">
                    <img src="assets/cats/kucing_18_smug.png" alt="" width="46" height="52" loading="eager" decoding="async" aria-hidden="true" draggable="false">
                </div>
                <span class="gate-ico"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M4.6 4.8 3 9.2V10a3 3 0 0 0 3 3v6.5a1 1 0 0 0 1 1h4v-5h2v5h4a1 1 0 0 0 1-1V13a3 3 0 0 0 3-3v-.8l-1.6-4.4a2 2 0 0 0-1.9-1.3h-11a2 2 0 0 0-1.9 1.3Z"/></svg></span>
                <b>Masuk sebagai Reseller</b>
                <span>Login pakai username dan password untuk harga modal.</span>
                <span class="go">Buka login <svg viewBox="0 0 24 24" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
            </a>
        </div>
        <p class="gate-foot">Belum punya akun reseller? <a href="join.php">Daftar lewat admin</a>.</p>
    </div>
</div>
<?php endif; ?>

<script>
function dismissRoleGate() {
    var g = document.getElementById('roleGate');
    if (!g) return;
    g.remove();
    document.body.style.overflow = '';
    try { document.cookie = '<?= ARK_MODE_COOKIE ?>=buyer; path=/; max-age=31536000; SameSite=Lax'; } catch (e) {}
}
(function () {
    var g = document.getElementById('roleGate');
    if (!g) return;
    document.body.style.overflow = 'hidden';
    var b = g.querySelector('[data-buyer]');
    if (b) setTimeout(function () { b.focus(); }, 80);
    g.addEventListener('click', function (e) { if (e.target.closest('[data-gate-close]')) dismissRoleGate(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') dismissRoleGate(); });
})();
</script>
    <script src="<?= ark_asset('assets/js/media.js') ?>" defer></script>
</body>
</html>
