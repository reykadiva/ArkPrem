<?php
/**
 * ====================================================================
 * ArkPrem - INVOICE ARBAKTI (dipanggil dari pay.php)
 * ====================================================================
 * Variabel yang tersedia: $d (baris transaksi), $status, $web_name.
 * ====================================================================
 */

require_once __DIR__ . '/includes/arbakti/init.php';

if (!isset($d) || !is_array($d)) {
    header('Location: index.php');
    exit;
}

$arb_trx = (string)$d['trx_local'];
$arb_bill = arb_payment_find($arb_trx);
$arb_action = [];
if (!empty($arb_bill['action'])) {
    $decoded = json_decode((string)$arb_bill['action'], true);
    if (is_array($decoded)) $arb_action = $decoded;
}

$arb_status = strtoupper((string)$d['status']);
$arb_completed = $arb_status === 'COMPLETED';
$arb_failed = $arb_status === 'FAILED';
$arb_waiting = $arb_status === 'WAITING';
$arb_channel = strtoupper((string)($arb_bill['channel'] ?? ''));
$arb_expires = (string)($arb_bill['expires_at'] ?? '');
$arb_amount = (int)round((float)$d['amount_pay']);
$arb_target = (string)($d['arb_target'] ?? ($d['target_wa'] ?? ''));
$arb_product = (string)($d['product_name'] ?? 'Produk digital');
$arb_qty = (int)($d['qty'] ?? 1);
$arb_admin_wa = ark_admin_wa();
$arb_wa_link = $arb_admin_wa !== '' ? 'https://wa.me/' . $arb_admin_wa . '?text=' . rawurlencode('Halo admin ' . $web_name . ', saya butuh bantuan untuk pesanan ' . $arb_trx) : '';
$arb_is_reseller = ($d['role_type'] ?? 'buyer') === 'reseller';

$status_label = [
    'WAITING' => 'Menunggu pembayaran',
    'PAID' => 'Pembayaran diterima',
    'PROCESSING' => 'Sedang diproses',
    'COMPLETED' => 'Selesai',
    'FAILED' => 'Gagal',
][$arb_status] ?? $arb_status;

$status_tone = $arb_completed ? 'ok' : ($arb_failed ? 'bad' : 'wait');
$pill_class = $status_tone === 'ok' ? 'pill-ok' : ($status_tone === 'bad' ? 'pill-bad' : 'pill-wait');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice #<?= htmlspecialchars($arb_trx) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
</head>
<body>

<header class="topbar">
    <div class="wrap topbar-in">
        <a class="brand" href="index.php" aria-label="<?= htmlspecialchars($web_name) ?>">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36">
        </a>
        <nav class="nav" aria-label="Navigasi utama">
            <a href="topup.php">Top Up</a>
            <?php if (ark_role() === 'reseller'): ?>
            <div class="top-actions">
                <?= ark_head_badge('css') ?>
                <?= ark_head_riwayat('css') ?>
            </div>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="wrap page">
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em><span>Invoice</span>
    </nav>

    <div class="page-head" style="align-items:center">
        <div>
            <p class="eyebrow">Invoice</p>
            <h1 class="mono" style="font-size:22px"><?= htmlspecialchars($arb_trx) ?></h1>
        </div>
        <span id="statusPill" class="pill <?= $pill_class ?>">
            <span id="statusLabel"><?= htmlspecialchars($status_label) ?></span>
        </span>
    </div>

    <div class="detail">
        <div class="stack">
            <section class="detail-main">
                <div class="row-between">
                    <div style="min-width:0">
                        <p class="detail-kicker">Produk</p>
                        <p style="margin:2px 0 0;font-size:14px;font-weight:800"><?= htmlspecialchars($arb_product) ?></p>
                        <?php if ($arb_target !== ''): ?>
                        <p style="margin:5px 0 0;font-size:11.5px;color:var(--text-3)">Tujuan: <span class="mono" style="color:var(--text-2)"><?= htmlspecialchars($arb_target) ?></span></p>
                        <?php endif; ?>
                    </div>
                    <div style="text-align:right;flex:0 0 auto">
                        <p class="detail-kicker">Total</p>
                        <p class="price" style="margin-top:2px">Rp <?= number_format($arb_amount, 0, ',', '.') ?></p>
                        <p style="margin:2px 0 0;font-size:11px;color:var(--text-3)"><?= $arb_qty ?> unit</p>
                    </div>
                </div>
            </section>

            <?php if ($arb_waiting): ?>
            <section class="detail-main" id="paySection">
                <p class="detail-kicker">Pembayaran</p>

                <?php if ($arb_channel === 'QRIS' && !empty($arb_action['qr_string'])): ?>
                <div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;margin-top:12px">
                    <div class="qr"><div id="qrTarget" aria-label="Kode QRIS"></div></div>
                    <div style="flex:1 1 260px;min-width:0">
                        <p style="margin:0;font-size:13px;font-weight:800">Scan QRIS</p>
                        <p style="margin:6px 0 0;font-size:12px;color:var(--text-2);line-height:1.55">Buka aplikasi m-banking atau e-wallet apa pun, pilih bayar QRIS, lalu scan kode di samping.</p>
                        <div class="copybox" style="margin-top:10px">
                            <p class="detail-kicker" style="margin-bottom:4px">Kode QRIS</p>
                            <p id="qrString" class="mono" style="margin:0;font-size:10.5px;color:var(--text-2);word-break:break-all;line-height:1.6"><?= htmlspecialchars((string)$arb_action['qr_string']) ?></p>
                            <button type="button" class="btn btn-ghost btn-sm" style="margin-top:8px;width:100%" onclick="copyText('qrString', this)">Salin kode QR</button>
                        </div>
                    </div>
                </div>
                <?php elseif ($arb_channel === 'VIRTUAL_ACCOUNT' && !empty($arb_action['account_number'])): ?>
                <div style="margin-top:12px">
                    <p style="margin:0;font-size:13px;font-weight:800">Virtual Account <?= htmlspecialchars((string)($arb_action['bank_code'] ?? '')) ?></p>
                    <p style="margin:6px 0 0;font-size:12px;color:var(--text-2);line-height:1.55">Buka m-banking, pilih transfer ke virtual account, lalu masukkan nomor di bawah.</p>
                    <div class="copybox" style="margin-top:10px">
                        <p class="detail-kicker" style="margin-bottom:4px">Nomor VA</p>
                        <p id="vaNumber" class="mono" style="margin:0;font-size:20px;font-weight:800;letter-spacing:.06em"><?= htmlspecialchars((string)$arb_action['account_number']) ?></p>
                        <button type="button" class="btn btn-ghost btn-sm" style="margin-top:8px;width:100%" onclick="copyText('vaNumber', this)">Salin nomor</button>
                    </div>
                </div>
                <?php elseif (!empty($arb_action['redirect_url'])): ?>
                <div style="margin-top:12px">
                    <p style="margin:0;font-size:13px;font-weight:800">Lanjutkan di aplikasi pembayaran</p>
                    <a href="<?= htmlspecialchars((string)$arb_action['redirect_url']) ?>" target="_blank" rel="noopener" class="btn btn-primary" style="margin-top:10px">Buka halaman pembayaran</a>
                </div>
                <?php elseif (!empty($arb_action['payment_code'])): ?>
                <div style="margin-top:12px">
                    <p style="margin:0;font-size:13px;font-weight:800">Kode bayar <?= htmlspecialchars((string)($arb_action['retail_outlet'] ?? '')) ?></p>
                    <div class="copybox" style="margin-top:10px">
                        <p id="payCode" class="mono" style="margin:0;font-size:20px;font-weight:800;letter-spacing:.06em"><?= htmlspecialchars((string)$arb_action['payment_code']) ?></p>
                        <button type="button" class="btn btn-ghost btn-sm" style="margin-top:8px;width:100%" onclick="copyText('payCode', this)">Salin kode</button>
                    </div>
                </div>
                <?php else: ?>
                <p style="margin:10px 0 0;font-size:12.5px;color:var(--text-2);line-height:1.55">Instruksi pembayaran belum tersedia. Tekan cek status atau hubungi admin.</p>
                <?php endif; ?>

                <?php if ($arb_expires !== ''): ?>
                <p style="margin:14px 0 0;font-size:11.5px;color:var(--text-3)">Bayar sebelum <span style="color:var(--text-2);font-weight:700"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($arb_expires))) ?></span> WIB<span id="countdownWrap"> Â· sisa <span id="countdown" style="color:#FDE68A;font-weight:700">-</span></span></p>
                <?php endif; ?>

                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:14px">
                    <button type="button" class="btn btn-ghost btn-sm" onclick="pollOnce(true)" id="checkBtn">Cek status</button>
                    <?php if ($arb_wa_link !== ''): ?>
                    <a href="<?= htmlspecialchars($arb_wa_link) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Hubungi admin</a>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

            <section class="detail-main" id="resultCard" <?= ($arb_completed || $arb_failed) ? '' : 'hidden' ?>>
                <p class="detail-kicker">Hasil pesanan</p>
                <pre id="resultText" class="mono" style="margin:8px 0 0;font-size:12.5px;line-height:1.6;white-space:pre-wrap;word-break:break-word;color:<?= $arb_completed ? '#6EE7B7' : '#FCA5A5' ?>"><?= htmlspecialchars((string)($d['account_data'] ?? '')) ?></pre>
            </section>

            <?php if ($arb_completed): ?>
            <div style="display:flex;flex-wrap:wrap;gap:8px">
                <a href="topup.php" class="btn btn-primary">Top up lagi</a>
                <a href="riwayat.php" class="btn btn-ghost">Riwayat pesanan</a>
            </div>
            <?php endif; ?>
        </div>

        <aside class="detail-side">
            <h2>Ringkasan</h2>
            <dl class="dl">
                <div><dt>Status</dt><dd id="summaryStatus"><?= htmlspecialchars($status_label) ?></dd></div>
                <div><dt>Channel</dt><dd><?= htmlspecialchars($arb_channel !== '' ? $arb_channel : 'QRIS') ?></dd></div>
                <div><dt>Tipe harga</dt><dd><?= $arb_is_reseller ? 'Reseller' : 'Buyer' ?></dd></div>
                <div><dt>Dibuat</dt><dd><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)$d['created_at']))) ?></dd></div>
            </dl>
            <h2 style="margin-top:18px">Alur</h2>
            <ol class="steps">
                <li>Bayar sesuai nominal, jangan dibulatkan.</li>
                <li>Sistem memverifikasi lewat webhook resmi.</li>
                <li>Pesanan diteruskan ke supplier otomatis.</li>
                <li>Hasil muncul di halaman ini.</li>
            </ol>
        </aside>
    </div>

    <p style="margin:20px 0 0;font-size:11px;color:var(--text-3)">Halaman ini memperbarui status otomatis. Jangan tutup bila ingin melihat hasil lebih cepat.</p>
</main>

<footer class="wrap foot">
    <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?></span>
    <nav aria-label="Tautan kaki"><a href="index.php">Kembali ke beranda</a></nav>
</footer>

<script>
const ARB_TRX = <?= json_encode($arb_trx) ?>;
const ARB_EXPIRES = <?= json_encode($arb_expires !== '' ? strtotime($arb_expires) : 0) ?>;

function copyText(id, btn) {
    const el = document.getElementById(id);
    if (!el) return;
    const text = el.textContent.trim();
    const done = () => {
        if (!btn) return;
        const old = btn.innerHTML;
        btn.innerHTML = 'Tersalin';
        setTimeout(() => { btn.innerHTML = old; }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done).catch(() => { fallbackCopy(text); done(); });
    } else {
        fallbackCopy(text); done();
    }
}

function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
}

(function renderQr() {
    const target = document.getElementById('qrTarget');
    const src = document.getElementById('qrString');
    if (!target || !src) return;
    const value = src.textContent.trim();
    if (!value) return;
    if (typeof QRCode === 'undefined') {
        target.textContent = 'QR tidak dapat dimuat, salin kode di samping.';
        target.style.fontSize = '11px';
        return;
    }
    new QRCode(target, { text: value, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
})();

function tickCountdown() {
    const el = document.getElementById('countdown');
    if (!el || !ARB_EXPIRES) return;
    const left = ARB_EXPIRES - Math.floor(Date.now() / 1000);
    if (left <= 0) { el.textContent = 'kedaluwarsa'; return; }
    const h = Math.floor(left / 3600);
    const m = Math.floor((left % 3600) / 60);
    const s = left % 60;
    el.textContent = (h > 0 ? h + ' jam ' : '') + m + ' menit ' + s + ' detik';
}
tickCountdown();
setInterval(tickCountdown, 1000);

const LABELS = {
    WAITING: 'Menunggu pembayaran',
    PAID: 'Pembayaran diterima',
    PROCESSING: 'Sedang diproses',
    COMPLETED: 'Selesai',
    FAILED: 'Gagal'
};

let polling = null;
let lastStatus = <?= json_encode($arb_status) ?>;

async function pollOnce(showToast) {
    const btn = document.getElementById('checkBtn');
    if (btn && showToast) btn.disabled = true;
    try {
        const res = await fetch('pay.php?trx=' + encodeURIComponent(ARB_TRX) + '&ajax=arb_status', { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (!data || !data.ok) return;
        updateUi(data, showToast);
    } catch (e) {
        if (showToast) toast('Gagal cek status. Coba lagi.');
    } finally {
        if (btn) btn.disabled = false;
    }
}

function updateUi(data, showToast) {
    const status = String(data.status || '');
    const label = LABELS[status] || status;
    const pill = document.getElementById('statusPill');
    const labelEl = document.getElementById('statusLabel');
    const summary = document.getElementById('summaryStatus');

    if (labelEl) labelEl.textContent = label;
    if (summary) summary.textContent = label;
    if (pill) {
        pill.className = 'pill ' + (status === 'COMPLETED' ? 'pill-ok' : (status === 'FAILED' ? 'pill-bad' : 'pill-wait'));
    }

    const paySection = document.getElementById('paySection');
    if (paySection && status !== 'WAITING') paySection.hidden = true;

    const resultCard = document.getElementById('resultCard');
    const resultText = document.getElementById('resultText');
    if (data.account_data && resultCard && resultText) {
        resultText.textContent = data.account_data;
        resultCard.hidden = false;
    }

    if (status === 'COMPLETED' && lastStatus !== 'COMPLETED') {
        toast('Pembayaran masuk, pesanan selesai diproses.');
        if (polling) clearInterval(polling);
    }
    if (status === 'FAILED' && lastStatus !== 'FAILED') {
        toast('Pesanan gagal atau tagihan kedaluwarsa.');
        if (polling) clearInterval(polling);
    }
    if (status !== 'WAITING' && status !== 'PAID' && status !== 'PROCESSING' && polling) {
        clearInterval(polling);
    }
    lastStatus = status;
    if (showToast && status === 'WAITING') toast('Belum ada pembayaran masuk.');
}

function toast(message) {
    let box = document.getElementById('arbToast');
    if (!box) {
        box = document.createElement('div');
        box.id = 'arbToast';
        box.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:var(--raise);border:1px solid var(--border-strong);color:#fff;padding:10px 16px;border-radius:12px;font-size:12.5px;font-weight:600;z-index:60;max-width:92vw;text-align:center;box-shadow:0 8px 30px rgba(0,0,0,.4)';
        document.body.appendChild(box);
    }
    box.textContent = message;
    box.style.display = 'block';
    clearTimeout(box._t);
    box._t = setTimeout(() => { box.style.display = 'none'; }, 2600);
}

polling = setInterval(() => pollOnce(false), 6000);
pollOnce(false);
</script>
<script>
(function () {
    try {
        var trx = <?= json_encode((string)$arb_trx) ?>;
        var wa = <?= json_encode((string)($d['target_wa'] ?? '')) ?>;
        var key = 'arkprem.orders';
        var list = JSON.parse(window.localStorage.getItem(key) || '[]');
        if (!Array.isArray(list)) list = [];
        list = list.filter(function (x) { return x && x.trx !== trx; });
        list.unshift({ trx: trx, wa: wa, at: Date.now() });
        window.localStorage.setItem(key, JSON.stringify(list.slice(0, 20)));
    } catch (e) {}
})();
</script>
</body>
</html>
