<?php
/**
 * ====================================================================
 * ArkPrem - HALAMAN INVOICE QRIS SHOPEEPAY
 * ====================================================================
 * Dipanggil dari pay.php setelah transaksi ditemukan. Variabel yang
 * tersedia: $d (baris transactions), $trx, $web_name, $admin_wa_link.
 * ====================================================================
 */

if (!function_exists('shopee_invoice_find') || !isset($trx)) {
    header('Location: index.php');
    exit;
}

$shopee_inv = shopee_invoice_find($trx);
if (!$shopee_inv) {
    header('Location: index.php');
    exit;
}

$sp_status = (string)$shopee_inv['status'];
$sp_paid = $sp_status === 'paid';
$sp_dead = in_array($sp_status, ['expired', 'cancelled'], true);
$sp_amount = (int)$shopee_inv['amount'];
$sp_base = (int)$shopee_inv['base_amount'];
$sp_fee = (int)$shopee_inv['fee'];
$sp_expired = (string)($shopee_inv['expired_at'] ?? '');
$sp_desc = (string)$shopee_inv['description'];
$sp_qr = trim((string)$shopee_inv['qr_string']);
$trx_status = (string)$d['status'];
$completed = $trx_status === 'COMPLETED';
$failed = $trx_status === 'FAILED';
$account = trim((string)($d['account_data'] ?? ''));
$product = (string)($d['product_name'] ?? 'Produk digital');

$expired_ts = $sp_expired !== '' ? strtotime($sp_expired) : 0;
$deadline_ms = $expired_ts > 0 ? $expired_ts * 1000 : 0;
$status_label = [
    'pending' => 'Menunggu pembayaran',
    'paid' => 'Pembayaran diterima',
    'expired' => 'Tagihan kedaluwarsa',
    'cancelled' => 'Pesanan dibatalkan',
][$sp_status] ?? strtoupper($sp_status);

$pill_class = $sp_paid || $completed ? 'pill-ok' : ($sp_dead || $failed ? 'pill-bad' : 'pill-wait');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice #<?= htmlspecialchars($trx) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <style>
    .qr-wrap { display: grid; place-items: center; padding: 16px; background: #fff; border-radius: 16px; width: max-content; margin: 0 auto; }
    .qr-wrap img, .qr-wrap canvas { display: block; width: 240px; height: 240px; image-rendering: pixelated; }
    .inv-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 16px; }
    .inv-actions .btn { min-height: 44px; }
    @media (max-width: 560px) { .inv-actions { grid-template-columns: 1fr; } .qr-wrap img, .qr-wrap canvas { width: 220px; height: 220px; } }
    .ux-count { font-variant-numeric: tabular-nums; font-weight: 800; }
    .ux-note { font-size: 11.5px; color: #FDBA74; line-height: 1.55; margin: 10px 0 0; }
    .ux-amount { font-size: 26px; font-weight: 800; letter-spacing: -.01em; }
    .ux-acc { white-space: pre-wrap; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; line-height: 1.6; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="wrap topbar-in">
        <a class="brand" href="index.php" aria-label="<?= htmlspecialchars($web_name) ?>">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36">
        </a>
        <nav class="nav" aria-label="Navigasi utama"><a href="topup.php">Top Up</a></nav>
    </div>
</header>

<main class="wrap page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Invoice</span></nav>

    <div class="page-head" style="align-items:center">
        <div>
            <p class="eyebrow">Invoice QRIS</p>
            <h1 class="mono" style="font-size:22px"><?= htmlspecialchars($trx) ?></h1>
        </div>
        <span class="pill <?= $pill_class ?>" id="statusPill"><span id="statusLabel"><?= htmlspecialchars($status_label) ?></span></span>
    </div>

    <div class="detail">
        <section class="detail-main">
            <div class="row-between">
                <div style="min-width:0">
                    <p class="detail-kicker">Produk</p>
                    <p style="margin:2px 0 0;font-size:14px;font-weight:800"><?= htmlspecialchars($product) ?></p>
                    <?php if ($sp_desc !== ''): ?>
                    <p style="margin:5px 0 0;font-size:11.5px;color:var(--text-3)"><?= htmlspecialchars($sp_desc) ?></p>
                    <?php endif; ?>
                </div>
                <div style="text-align:right;flex:0 0 auto">
                    <p class="detail-kicker">Wajib dibayar</p>
                    <p class="ux-amount">Rp <?= number_format($sp_amount, 0, ',', '.') ?></p>
                    <?php if ($sp_fee > 0): ?>
                    <p style="margin:2px 0 0;font-size:10.5px;color:var(--text-3)">Termasuk fee QRIS Rp <?= number_format($sp_fee, 0, ',', '.') ?><?= $sp_base > 0 ? ' · dasar Rp ' . number_format($sp_base, 0, ',', '.') : '' ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($sp_paid || $completed): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(14,149,148,.45);background:rgba(14,149,148,.10)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4.5 12.5 9.7 17.7 19.5 7.5"/></svg>
                <div>
                    <b>Pembayaran diterima</b>
                    <span>Pesanan diproses otomatis. Halaman ini memperbarui status sendiri.</span>
                </div>
            </div>
            <?php elseif ($sp_dead || $failed): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(248,113,113,.4);background:rgba(248,113,113,.08)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.6v5.6M12 16.6h.01"/></svg>
                <div>
                    <b><?= $sp_status === 'cancelled' ? 'Pesanan dibatalkan' : 'Tagihan kedaluwarsa' ?></b>
                    <span>Silakan buat pesanan baru dari halaman layanan.</span>
                </div>
            </div>
            <?php else: ?>
            <div style="margin-top:16px">
                <?php if ($sp_qr !== ''): ?>
                <div class="qr-wrap"><div id="qrTarget" aria-label="Kode QRIS ShopeePay"></div></div>
                <p class="ux-note">
                    Scan dengan aplikasi apa pun yang mendukung QRIS. Bayar <b>tepat Rp <?= number_format($sp_amount, 0, ',', '.') ?></b>.
                    Nominal berbeda (kurang atau lebih) membuat pembayaran tidak terdeteksi otomatis.
                </p>
                <?php else: ?>
                <p class="ux-note">Kode QRIS tidak terbaca dari PG. Hubungi admin dengan nomor invoice ini.</p>
                <?php endif; ?>
                <p class="ux-note" id="countdown" data-deadline="<?= (int)$deadline_ms ?>">Masa berlaku 15 menit sejak tagihan dibuat.</p>
            </div>
            <?php endif; ?>

            <?php if ($completed && $account !== ''): ?>
            <div class="pay" style="margin-top:16px">
                <div style="min-width:0">
                    <b>Data pesanan</b>
                    <p class="ux-acc" style="margin:6px 0 0;color:var(--text-2)"><?= htmlspecialchars($account) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <div class="inv-actions">
                <button type="button" class="btn btn-primary" id="btnCheck">Cek Status Pembayaran</button>
                <?php if (!$sp_paid && !$sp_dead && !$completed && !$failed): ?>
                <button type="button" class="btn btn-ghost" id="btnCancel">Batalkan Pesanan</button>
                <?php endif; ?>
            </div>
            <p class="field-help" id="checkNote" role="status" aria-live="polite" style="margin-top:10px"></p>

            <div class="rule-divider rule-divider--gap" role="presentation" aria-hidden="true"></div>
            <p style="font-size:11.5px;color:var(--text-3);line-height:1.6">
                Pembayaran diverifikasi lewat webhook resmi PG ShopeePay. Kalau status belum berubah padahal sudah bayar, tekan
                Cek Status Pembayaran beberapa saat lagi atau hubungi admin dengan nomor invoice di atas.
            </p>
        </section>

        <aside class="detail-side">
            <h2>Ringkasan</h2>
            <div class="steps" style="gap:8px">
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Invoice</span><b class="mono" style="font-size:11.5px"><?= htmlspecialchars($trx) ?></b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Metode</span><b style="font-size:11.5px">QRIS ShopeePay</b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Nominal</span><b style="font-size:11.5px">Rp <?= number_format($sp_amount, 0, ',', '.') ?></b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Status</span><b style="font-size:11.5px"><?= htmlspecialchars($status_label) ?></b></div>
            </div>
            <a href="cek_pesanan.php" class="btn btn-ghost btn-block" style="margin-top:16px">Cek pesanan lain</a>
        </aside>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
(function () {
    var trx = <?= json_encode($trx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var qr = <?= json_encode($sp_qr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    var deadline = parseInt(document.getElementById('countdown') ? document.getElementById('countdown').getAttribute('data-deadline') : '0', 10);
    var note = document.getElementById('checkNote');
    var btnCheck = document.getElementById('btnCheck');
    var btnCancel = document.getElementById('btnCancel');
    var polling = true;

    function renderQr() {
        var target = document.getElementById('qrTarget');
        if (!target || !qr) return;
        if (typeof QRCode === 'undefined') {
            target.textContent = 'QR gagal dimuat. Muat ulang halaman.';
            return;
        }
        new QRCode(target, { text: qr, width: 240, height: 240, correctLevel: QRCode.CorrectLevel.M, colorDark: '#000000', colorLight: '#FFFFFF' });
    }

    function setLabel(text, tone) {
        var l = document.getElementById('statusLabel');
        if (l) l.textContent = text;
        var pill = document.getElementById('statusPill');
        if (pill) pill.className = 'pill ' + (tone || 'pill-wait');
    }

    function tick() {
        var el = document.getElementById('countdown');
        if (!el || !deadline) return;
        var left = deadline - Date.now();
        if (left <= 0) { el.textContent = 'Masa berlaku tagihan sudah habis.'; return; }
        var m = Math.floor(left / 60000), s = Math.floor((left % 60000) / 1000);
        el.textContent = 'Sisa waktu bayar ' + m + ' menit ' + (s < 10 ? '0' : '') + s + ' detik.';
    }

    function check(silent) {
        if (btnCheck) btnCheck.disabled = true;
        if (note && !silent) note.textContent = 'Memeriksa status ke PG...';
        fetch('pay.php?ajax=shopee_status&trx=' + encodeURIComponent(trx), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || !j.ok) throw new Error('gagal');
                if (j.status === 'paid' || j.trx_status === 'PAID' || j.trx_status === 'PROCESSING' || j.trx_status === 'COMPLETED') {
                    setLabel('Pembayaran diterima', 'pill-ok');
                    if (note) note.textContent = 'Pembayaran terdeteksi. Memuat ulang invoice...';
                    polling = false;
                    setTimeout(function () { location.reload(); }, 900);
                    return;
                }
                if (j.status === 'expired' || j.status === 'cancelled') {
                    setLabel(j.status === 'expired' ? 'Tagihan kedaluwarsa' : 'Pesanan dibatalkan', 'pill-bad');
                    polling = false;
                    if (note) note.textContent = 'Tagihan tidak bisa dibayar lagi.';
                    return;
                }
                if (note && !silent) note.textContent = 'Pembayaran belum masuk. Kalau sudah bayar, tunggu beberapa detik lalu cek lagi.';
            })
            .catch(function () { if (note && !silent) note.textContent = 'Gagal memeriksa status. Coba lagi.'; })
            .finally(function () { if (btnCheck) btnCheck.disabled = false; });
    }

    if (btnCheck) btnCheck.addEventListener('click', function () { check(false); });

    if (btnCancel) {
        btnCancel.addEventListener('click', function () {
            if (!confirm('Batalkan pesanan ini? Kode QRIS akan tidak berlaku.')) return;
            btnCancel.disabled = true;
            var body = new URLSearchParams({ action: 'shopee_cancel', trx: trx });
            fetch('pay.php', { method: 'POST', body: body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (j && j.ok) { polling = false; location.reload(); return; }
                    if (note) note.textContent = (j && j.error) ? j.error : 'Gagal membatalkan pesanan.';
                    btnCancel.disabled = false;
                })
                .catch(function () { if (note) note.textContent = 'Gagal membatalkan pesanan.'; btnCancel.disabled = false; });
        });
    }

    renderQr();
    tick();
    setInterval(tick, 1000);

    // Polling ringan supaya status berubah sendiri tanpa menekan tombol.
    setInterval(function () {
        if (!polling) return;
        if (document.hidden) return;
        check(true);
    }, 12000);
})();
</script>
</body>
</html>
