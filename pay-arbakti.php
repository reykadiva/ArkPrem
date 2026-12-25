<?php
/**
 * ====================================================================
 * ArkPrem - INVOICE ARBAKTI (TOP UP & SOSMED)
 * ====================================================================
 * Dipanggil dari pay.php untuk transaksi dengan arb_source.
 * Variabel tersedia: $d (baris transactions), $trx, $web_name, $admin_wa_link.
 * ====================================================================
 */

if (!function_exists('shopee_invoice_find') || !isset($trx)) {
    header('Location: index.php');
    exit;
}

$is_wallet_pay = ((string)($d['payment_method'] ?? '') === 'wallet');
$shopee_inv = shopee_invoice_find($trx);
if (!$shopee_inv && !$is_wallet_pay) {
    header('Location: index.php');
    exit;
}
if (!$shopee_inv) {
    $shopee_inv = [
        'status' => ((string)($d['status'] ?? '') === 'WAITING') ? 'pending' : 'paid',
        'amount' => (int)($d['amount_pay'] ?? 0),
        'fee' => 0,
        'expired_at' => '',
        'qr_string' => '',
    ];
}

// Parse metadata Arbakti dari account_data
function arb_parse_meta($accountData) {
    $text = trim((string)$accountData);
    if ($text === '') return ['meta' => null, 'text' => ''];
    if (strpos($text, 'ARB_META:') === 0) {
        $end = strpos($text, "\n");
        if ($end === false) $end = strlen($text);
        $jsonStr = substr($text, 9, $end - 9);
        $meta = json_decode($jsonStr, true);
        $remaining = $end < strlen($text) ? trim(substr($text, $end + 1)) : '';
        return ['meta' => is_array($meta) ? $meta : null, 'text' => $remaining];
    }
    return ['meta' => null, 'text' => $text];
}

$sp_status = (string)$shopee_inv['status'];
$sp_paid = $sp_status === 'paid';
$sp_dead = in_array($sp_status, ['expired', 'cancelled'], true);
$sp_amount = (int)$shopee_inv['amount'];
$sp_expired = (string)($shopee_inv['expired_at'] ?? '');
$sp_qr = trim((string)$shopee_inv['qr_string']);

$trx_status = (string)$d['status'];
$completed = $trx_status === 'COMPLETED';
$failed = $trx_status === 'FAILED';
$processing = $trx_status === 'PROCESSING';

$arb_source = (string)($d['arb_source'] ?? '');
$arb_target = (string)($d['arb_target'] ?? '');
$product = (string)($d['product_name'] ?? 'Produk digital');
$qty = max(1, (int)($d['qty'] ?? 1));
$totalPayment = (int)($d['amount_pay'] ?? 0);

// Hitung breakdown: Harga Produk vs Biaya Layanan dari invoice ShopeePay
$basePrice = $totalPayment;
$serviceFee = 0;
if ($totalPayment > 0 && $shopee_inv) {
    $invoiceAmount = (int)($shopee_inv['amount'] ?? $totalPayment);
    $invoiceFee = max(0, (int)($shopee_inv['fee'] ?? 0));
    // Kalkulasi mundur: basePrice adalah dana net yang diterima merchant
    $netReceived = max(0, $invoiceAmount - $invoiceFee);
    if ($netReceived > 0 && $netReceived < $totalPayment) {
        $basePrice = $netReceived;
        $serviceFee = $totalPayment - $basePrice;
    }
}

$parsed = arb_parse_meta((string)($d['account_data'] ?? ''));
$meta = $parsed['meta'];
$textData = $parsed['text'];

$is_topup = $arb_source === 'topup';
$is_sosmed = $arb_source === 'sosmed';

// Reseller ownership check: hanya pemilik yang lihat data sensitif
$is_admin = !empty($_SESSION['admin_logged']);
$current_reseller = (!$is_admin && function_exists('ark_reseller')) ? ark_reseller() : null;
$is_owner = $is_admin || !$current_reseller || (int)($d['reseller_id'] ?? 0) === (int)($current_reseller['id'] ?? 0);

$expired_ts = $sp_expired !== '' ? strtotime($sp_expired) : 0;
$deadline_ms = $expired_ts > 0 ? $expired_ts * 1000 : 0;

$status_label = [
    'pending' => 'Menunggu pembayaran',
    'paid' => 'Pembayaran diterima',
    'expired' => 'Tagihan kedaluwarsa',
    'cancelled' => 'Pesanan dibatalkan',
][$sp_status] ?? strtoupper($sp_status);

$trx_label = [
    'WAITING' => 'Menunggu pembayaran',
    'PAID' => 'Pembayaran diterima',
    'PROCESSING' => 'Sedang diproses',
    'COMPLETED' => 'Selesai',
    'FAILED' => 'Gagal',
][$trx_status] ?? $trx_status;

$pill_class = $completed ? 'pill-ok' : ($failed ? 'pill-bad' : 'pill-wait');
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
    .inv-data { background: rgba(14,149,148,.08); border: 1px solid rgba(14,149,148,.25); border-radius: 12px; padding: 16px; margin-top: 16px; }
    .inv-data-row { display: flex; justify-content: space-between; align-items: start; gap: 16px; padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,.06); }
    .inv-data-row:last-child { border-bottom: none; padding-bottom: 0; }
    .inv-data-label { font-size: 11.5px; color: var(--text-3); flex-shrink: 0; }
    .inv-data-value { font-size: 13px; font-weight: 700; text-align: right; word-break: break-word; }
    .inv-copy { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; background: rgba(14,149,148,.15); border: 1px solid rgba(14,149,148,.3); border-radius: 8px; font-size: 12px; font-weight: 600; color: #0E9594; cursor: pointer; transition: all 0.15s; }
    .inv-copy:hover { background: rgba(14,149,148,.25); }
    .inv-copy:active { transform: scale(0.97); }
    .inv-sn { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; background: rgba(14,149,148,.12); padding: 10px 12px; border-radius: 8px; word-break: break-all; line-height: 1.5; }
    .inv-progress { margin-top: 12px; }
    .inv-progress-bar { height: 8px; background: rgba(255,255,255,.08); border-radius: 4px; overflow: hidden; }
    .inv-progress-fill { height: 100%; background: linear-gradient(90deg, #0E9594, #14B8A6); transition: width 0.3s; }
    .inv-progress-text { font-size: 11px; color: var(--text-3); margin-top: 6px; text-align: center; }
    @media (max-width: 560px) { 
        .inv-actions { grid-template-columns: 1fr; } 
        .qr-wrap img, .qr-wrap canvas { width: 220px; height: 220px; }
        .inv-data-row { flex-direction: column; gap: 4px; }
        .inv-data-value { text-align: left; }
    }
    .ux-note { font-size: 11.5px; color: #FDBA74; line-height: 1.55; margin: 10px 0 0; }
    .ux-amount { font-size: 26px; font-weight: 800; letter-spacing: -.01em; }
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
            <p class="eyebrow">Invoice <?= $is_topup ? 'Top Up' : ($is_sosmed ? 'Social Media' : 'Digital') ?></p>
            <h1 class="mono" style="font-size:22px"><?= htmlspecialchars($trx) ?></h1>
        </div>
        <span class="pill <?= $pill_class ?>" id="statusPill"><span id="statusLabel"><?= htmlspecialchars($trx_label) ?></span></span>
    </div>

    <div class="detail">
        <section class="detail-main">
            <div class="row-between">
                <div style="min-width:0">
                    <p class="detail-kicker">Produk</p>
                    <p style="margin:2px 0 0;font-size:14px;font-weight:800"><?= htmlspecialchars($product) ?></p>
                    <?php if ($qty > 1): ?>
                    <p style="margin:3px 0 0;font-size:11.5px;color:var(--text-3)">Jumlah: <?= $qty ?></p>
                    <?php endif; ?>
                </div>
                <div style="text-align:right;flex:0 0 auto">
                    <p class="detail-kicker">Total bayar</p>
                    <p class="ux-amount">Rp <?= number_format($totalPayment, 0, ',', '.') ?></p>
                    <?php if ($serviceFee > 0): ?>
                    <div style="margin-top:12px;padding-top:12px;border-top:1px dashed rgba(255,255,255,.12);font-size:11.5px;color:var(--text-3);line-height:1.6">
                        <div style="display:flex;justify-content:space-between;margin-bottom:4px">
                            <span>Harga Produk</span>
                            <span style="font-weight:600">Rp <?= number_format($basePrice, 0, ',', '.') ?></span>
                        </div>
                        <div style="display:flex;justify-content:space-between">
                            <span>Biaya Layanan</span>
                            <span style="font-weight:600">Rp <?= number_format($serviceFee, 0, ',', '.') ?></span>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($failed || $sp_dead): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(248,113,113,.4);background:rgba(248,113,113,.08)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.6v5.6M12 16.6h.01"/></svg>
                <div>
                    <b><?= $is_wallet_pay && $failed ? 'Pesanan gagal' : ($sp_status === 'cancelled' ? 'Pesanan dibatalkan' : ($failed ? 'Pesanan gagal' : 'Tagihan kedaluwarsa')) ?></b>
                    <span><?= $failed && $textData !== '' ? htmlspecialchars($textData) : 'Silakan buat pesanan baru dari halaman layanan.' ?></span>
                </div>
            </div>
            <?php elseif ($is_wallet_pay && $trx_status === 'WAITING'): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(251,191,36,.4);background:rgba(251,191,36,.08)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4l3 2"/></svg>
                <div>
                    <b>Menunggu konfirmasi saldo</b>
                    <span>Status pesanan belum final. Muat ulang halaman atau hubungi admin ArkPrem.</span>
                </div>
            </div>
            <?php elseif ($sp_paid || $completed): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(14,149,148,.45);background:rgba(14,149,148,.10)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4.5 12.5 9.7 17.7 19.5 7.5"/></svg>
                <div>
                    <b><?= $is_wallet_pay ? 'Pembayaran dengan Saldo Deposit diterima' : 'Pembayaran diterima' ?></b>
                    <span>Pesanan diproses oleh sistem ArkPrem. Status diperbarui otomatis.</span>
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

            <?php if ($completed && $is_owner): ?>
            <div class="inv-data">
                <div style="margin-bottom:12px">
                    <b style="font-size:13px">Detail Pesanan</b>
                </div>

                <?php if ($arb_target !== ''): ?>
                <div class="inv-data-row">
                    <span class="inv-data-label">Target</span>
                    <span class="inv-data-value"><?= htmlspecialchars($arb_target) ?></span>
                </div>
                <?php endif; ?>

                <?php if ($is_sosmed && $meta): ?>
                    <?php if (isset($meta['start_count'])): ?>
                    <div class="inv-data-row">
                        <span class="inv-data-label">Jumlah awal</span>
                        <span class="inv-data-value"><?= number_format((int)$meta['start_count'], 0, ',', '.') ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (isset($meta['remains'])): ?>
                    <div class="inv-data-row">
                        <span class="inv-data-label">Sisa</span>
                        <span class="inv-data-value"><?= number_format((int)$meta['remains'], 0, ',', '.') ?></span>
                    </div>
                    <?php 
                    $startCount = (int)($meta['start_count'] ?? 0);
                    $remains = (int)($meta['remains'] ?? 0);
                    if ($startCount > 0 && $remains >= 0) {
                        $delivered = $startCount - $remains;
                        $percent = $startCount > 0 ? round(($delivered / $startCount) * 100) : 0;
                    ?>
                    <div class="inv-progress">
                        <div class="inv-progress-bar">
                            <div class="inv-progress-fill" style="width:<?= $percent ?>%"></div>
                        </div>
                        <div class="inv-progress-text"><?= $delivered ?> dari <?= $startCount ?> terkirim (<?= $percent ?>%)</div>
                    </div>
                    <?php } ?>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($is_topup && $meta && isset($meta['sn']) && $meta['sn'] !== ''): ?>
                <div class="inv-data-row">
                    <span class="inv-data-label">Serial Number</span>
                    <div>
                        <div class="inv-sn" id="snData"><?= htmlspecialchars($meta['sn']) ?></div>
                        <button type="button" class="inv-copy" onclick="copySN()" style="margin-top:8px">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
                            <span>Salin SN</span>
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($textData !== ''): ?>
                <div class="inv-data-row">
                    <span class="inv-data-label">Keterangan</span>
                    <span class="inv-data-value" style="white-space:pre-wrap"><?= htmlspecialchars($textData) ?></span>
                </div>
                <?php endif; ?>
            </div>
            <?php elseif ($completed && !$is_owner): ?>
            <div class="pay" style="margin-top:16px;border-color:rgba(161,161,170,.3);background:rgba(161,161,170,.08)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <div>
                    <b>Detail pesanan tidak tersedia</b>
                    <span>Hanya pemilik pesanan yang dapat melihat detail lengkap.</span>
                </div>
            </div>
            <?php endif; ?>

            <div class="inv-actions">
                <button type="button" class="btn btn-primary" id="btnCheck"><?= $is_wallet_pay ? 'Cek Status Pesanan' : 'Cek Status Pembayaran' ?></button>
                <?php if (!$sp_paid && !$sp_dead && !$completed && !$failed && !$is_wallet_pay): ?>
                <button type="button" class="btn btn-ghost" id="btnCancel">Batalkan Pesanan</button>
                <?php endif; ?>
            </div>
            <p class="field-help" id="checkNote" role="status" aria-live="polite" style="margin-top:10px"></p>

            <div class="rule-divider rule-divider--gap" role="presentation" aria-hidden="true"></div>
            <p style="font-size:11.5px;color:var(--text-3);line-height:1.6">
                <?php if ($is_wallet_pay): ?>
                Pembayaran memakai Saldo Deposit. Status pesanan diperbarui otomatis dari sistem; tekan
                Cek Status Pesanan beberapa saat lagi atau hubungi admin dengan nomor invoice di atas.
                <?php else: ?>
                Pembayaran diverifikasi lewat webhook resmi PG ShopeePay. Kalau status belum berubah padahal sudah bayar, tekan
                Cek Status Pembayaran beberapa saat lagi atau hubungi admin dengan nomor invoice di atas.
                <?php endif; ?>
            </p>
        </section>

        <aside class="detail-side">
            <h2>Ringkasan</h2>
            <div class="steps" style="gap:8px">
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Invoice</span><b class="mono" style="font-size:11.5px"><?= htmlspecialchars($trx) ?></b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Metode</span><b style="font-size:11.5px"><?= $is_wallet_pay ? 'Saldo Deposit' : 'QRIS ShopeePay' ?></b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Nominal</span><b style="font-size:11.5px">Rp <?= number_format($totalPayment, 0, ',', '.') ?></b></div>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Status</span><b style="font-size:11.5px"><?= htmlspecialchars($trx_label) ?></b></div>
                <?php if ($arb_target !== '' && $is_owner): ?>
                <div class="row-between"><span style="font-size:11.5px;color:var(--text-3)">Target</span><b style="font-size:11.5px;word-break:break-all"><?= htmlspecialchars(substr($arb_target, 0, 20)) ?><?= strlen($arb_target) > 20 ? '…' : '' ?></b></div>
                <?php endif; ?>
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
    var walletPay = <?= $is_wallet_pay ? 'true' : 'false' ?>;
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
        if (walletPay) {
            if (note && !silent) note.textContent = 'Memeriksa status pesanan...';
            fetch('pay.php?action=status_check&trx=' + encodeURIComponent(trx), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || j.status === 'NOT_FOUND') throw new Error('gagal');
                    if (j.status === 'COMPLETED') {
                        setLabel('Selesai', 'pill-ok');
                        if (note) note.textContent = 'Pesanan selesai. Memuat ulang invoice...';
                        polling = false;
                        setTimeout(function () { location.reload(); }, 900);
                        return;
                    }
                    if (j.status === 'FAILED') {
                        setLabel('Gagal', 'pill-bad');
                        if (note) note.textContent = 'Pesanan gagal diproses. Memuat ulang invoice...';
                        polling = false;
                        setTimeout(function () { location.reload(); }, 900);
                        return;
                    }
                    if (note && !silent) note.textContent = 'Pesanan masih diproses. Status akan diperbarui otomatis.';
                })
                .catch(function () { if (note && !silent) note.textContent = 'Gagal memeriksa status. Coba lagi.'; })
                .finally(function () { if (btnCheck) btnCheck.disabled = false; });
            return;
        }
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

    window.copySN = function() {
        var sn = document.getElementById('snData');
        if (!sn) return;
        var text = sn.textContent;
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function() {
                if (note) {
                    note.textContent = 'Serial number berhasil disalin.';
                    setTimeout(function() { note.textContent = ''; }, 2000);
                }
            });
        } else {
            var temp = document.createElement('textarea');
            temp.value = text;
            document.body.appendChild(temp);
            temp.select();
            document.execCommand('copy');
            document.body.removeChild(temp);
            if (note) {
                note.textContent = 'Serial number berhasil disalin.';
                setTimeout(function() { note.textContent = ''; }, 2000);
            }
        }
    };

    renderQr();
    tick();
    setInterval(tick, 1000);

    setInterval(function () {
        if (!polling) return;
        if (document.hidden) return;
        check(true);
    }, 12000);
})();
</script>
</body>
</html>
