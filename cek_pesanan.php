<?php
/**
 * ====================================================================
 * ArkPrem - CEK PESANAN (tanpa login)
 * ====================================================================
 * Dua jalur: riwayat dari perangkat ini (localStorage) dan pencarian manual
 * memakai nomor WhatsApp atau kode invoice. Semua hasil disensor sebagian.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';

// Halaman publik hanya membaca sesi. Kunci sesi dilepas lebih awal supaya
// permintaan bersamaan tidak saling menunggu dan worker tidak menumpuk.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();


$role = ark_role();
$is_reseller = $role === 'reseller';
$current_reseller = $is_reseller ? ark_reseller() : null;
$web_name = ark_setting('web_name', 'ArkPrem');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cek Pesanan - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Cek status pesanan ArkPrem dengan nomor WhatsApp atau kode invoice, tanpa perlu login.">
    <meta name="robots" content="noindex, follow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
    <style>
    .cp-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    .cp-card { padding: 20px; background: var(--panel); border: 1px solid var(--border); border-radius: var(--r-lg); }
    .cp-card h2 { font-size: 13px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: var(--text-3); margin-bottom: 12px; }
    .cp-rows { display: flex; flex-direction: column; gap: 10px; margin-top: 16px; }
    .cp-row { padding: 14px; border: 1px solid var(--border); border-radius: var(--r-md); background: var(--raise); display: grid; gap: 8px; }
    .cp-row-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .cp-code { font-size: 12px; font-weight: 800; letter-spacing: .02em; }
    .cp-prod { font-size: 12.5px; color: var(--text-2); font-weight: 600; }
    .cp-meta { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 11.5px; color: var(--text-3); }
    .cp-meta b { color: var(--text-2); font-weight: 700; }
    .cp-tag { font-size: 10.5px; font-weight: 800; padding: 3px 8px; border-radius: 999px; border: 1px solid; }
    .cp-tag.ok { color: #5EEAD4; border-color: rgba(14, 149, 148, .4); background: rgba(14, 149, 148, .12); }
    .cp-tag.warn { color: #FCD34D; border-color: rgba(245, 158, 11, .34); background: rgba(245, 158, 11, .1); }
    .cp-tag.bad { color: #FCA5A5; border-color: rgba(248, 113, 113, .34); background: rgba(248, 113, 113, .1); }
    .cp-empty { font-size: 12.5px; color: var(--text-3); padding: 12px 0; }
    .cp-note { font-size: 11.5px; color: var(--text-3); margin-top: 10px; line-height: 1.55; }
    @media (max-width: 860px) { .cp-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="wrap topbar-in">
        <a class="brand" href="index.php" aria-label="<?= htmlspecialchars($web_name) ?>">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36" data-no-media>
        </a>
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
        <div class="top-buyer" style="display:flex;align-items:center;gap:8px">
            <a href="login.php" class="btn btn-cta btn-sm">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg>
                Login Reseller
            </a>
        </div>
        <?php endif; ?>
    </div>
</header>

<main class="wrap page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Cek Pesanan</span></nav>

    <div class="page-head">
        <div>
            <h1>Cek Pesanan</h1>
            <p class="lede">Lacak status pesanan tanpa login. Riwayat di perangkat ini tampil otomatis.</p>
        </div>
    </div>

    <div class="cp-grid">
        <section class="cp-card" aria-labelledby="cpDevice">
            <h2 id="cpDevice">Riwayat di perangkat ini</h2>
            <p class="cp-note" style="margin-top:0">Pesanan yang dibuat dari browser ini muncul otomatis. Data disimpan lokal di perangkat, bukan di server.</p>
            <div class="cp-rows" id="cpLocal"><p class="cp-empty">Belum ada pesanan tersimpan di perangkat ini.</p></div>
        </section>

        <section class="cp-card" aria-labelledby="cpManual">
            <h2 id="cpManual">Cari dari perangkat lain</h2>
            <form id="cpForm" novalidate>
                <div class="form-row">
                    <label class="field-label" for="cpWa">Nomor WhatsApp</label>
                    <div class="wa-input">
                        <span class="wa-prefix">+62</span>
                        <input id="cpWa" name="wa" class="field" type="tel" inputmode="numeric" maxlength="16"
                               autocomplete="tel" placeholder="81234567890">
                    </div>
                    <p class="field-help">Masukkan nomor tanpa angka 0 atau 62 di awal (contoh: 81234567890)</p>
                </div>
                <div class="form-row">
                    <label class="field-label" for="cpInvoice">atau Kode Invoice</label>
                    <input id="cpInvoice" name="invoice" class="field" maxlength="40" autocomplete="off"
                           placeholder="TRX-XXXXXXX-XXXXXXXX">
                </div>
                <button type="submit" class="btn btn-primary" id="cpBtn">Cari pesanan</button>
                <p class="field-help" id="cpMsg" role="status" aria-live="polite"></p>
            </form>
            <div class="cp-rows" id="cpResult"></div>
            <p class="cp-note">Detail tujuan dan nomor disensor sebagian untuk menjaga privasi pembeli.</p>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
(function () {
    var API = 'cek-pesanan-api.php';
    var fmt = new Intl.NumberFormat('id-ID');
    var localBox = document.getElementById('cpLocal');
    var resultBox = document.getElementById('cpResult');
    var form = document.getElementById('cpForm');
    var waEl = document.getElementById('cpWa');
    var invEl = document.getElementById('cpInvoice');
    var msg = document.getElementById('cpMsg');
    var btn = document.getElementById('cpBtn');

    function digits(v) {
        var d = String(v || '').replace(/\D+/g, '');
        while (d.indexOf('62') === 0) d = d.slice(2);
        while (d.charAt(0) === '0') d = d.slice(1);
        return d;
    }

    function rowHtml(r) {
        return '<div class="cp-row">' +
            '<div class="cp-row-head"><span class="cp-code">' + esc(r.trx) + '</span>' +
            '<span class="cp-tag ' + esc(r.pay_tone) + '">' + esc(r.pay) + '</span></div>' +
            '<div class="cp-prod">' + esc(r.product) + '</div>' +
            '<div class="cp-meta">' +
            '<span>Proses: <b>' + esc(r.process) + '</b></span>' +
            '<span>Total: <b>Rp ' + fmt.format(r.amount) + '</b></span>' +
            (r.target ? '<span>Tujuan: <b>' + esc(r.target) + '</b></span>' : '') +
            (r.wa ? '<span>WA: <b>' + esc(r.wa) + '</b></span>' : '') +
            (r.created ? '<span>' + esc(r.created) + '</span>' : '') +
            '</div>' +
            '<div><a class="btn btn-ghost btn-sm" href="' + esc(r.link) + '">Buka invoice</a></div>' +
            '</div>';
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function paint(box, rows, empty) {
        if (!rows || !rows.length) {
            box.innerHTML = '<p class="cp-empty">' + empty + '</p>';
            return;
        }
        box.innerHTML = rows.map(rowHtml).join('');
    }

    // 1. Riwayat perangkat
    var saved = [];
    try { saved = JSON.parse(window.localStorage.getItem('arkprem.orders') || '[]'); } catch (e) { saved = []; }
    saved = Array.isArray(saved) ? saved.filter(function (x) { return x && x.trx; }) : [];
    if (saved.length) {
        var body = new URLSearchParams();
        body.set('action', 'local');
        body.set('trx', saved.slice(0, 20).map(function (x) { return x.trx; }).join(','));
        fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() })
            .then(function (r) { return r.json(); })
            .then(function (j) { paint(localBox, j.rows, 'Belum ada pesanan tersimpan di perangkat ini.'); })
            .catch(function () { paint(localBox, [], 'Riwayat perangkat gagal dimuat.'); });
    }

    // 2. Pencarian manual
    waEl.addEventListener('input', function () {
        var d = digits(waEl.value);
        if (waEl.value !== d) waEl.value = d;
    });
    waEl.addEventListener('paste', function () { window.setTimeout(function () { waEl.value = digits(waEl.value); }, 0); });
    try {
        var lastWa = window.localStorage.getItem('arkprem.wa');
        if (lastWa && !waEl.value) waEl.value = digits(lastWa);
    } catch (e) {}

    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var wa = digits(waEl.value);
        var inv = invEl.value.trim();
        if (!wa && !inv) {
            msg.textContent = 'Isi nomor WhatsApp atau kode invoice lebih dulu.';
            return;
        }
        btn.disabled = true;
        msg.textContent = 'Mencari pesanan...';
        var body = new URLSearchParams();
        body.set('action', 'search');
        if (inv) body.set('invoice', inv); else body.set('wa', wa);
        fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.ok) { msg.textContent = j.message || 'Pencarian gagal.'; resultBox.innerHTML = ''; return; }
                msg.textContent = j.rows && j.rows.length ? 'Ditemukan ' + j.rows.length + ' pesanan.' : '';
                paint(resultBox, j.rows, 'Pesanan tidak ditemukan. Periksa nomor atau kode invoice.');
            })
            .catch(function () { msg.textContent = 'Gagal menghubungi server. Coba lagi sebentar.'; })
            .then(function () { btn.disabled = false; });
    });
})();
</script>

    <script src="<?= ark_asset('assets/js/media.js') ?>" defer></script>
</body>
</html>
