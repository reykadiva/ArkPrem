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
?>
<!DOCTYPE html>
<html lang="id" class="dark">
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
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <style>
        :root { color-scheme: dark; }
        body { background: #121212; color: #fff; font-family: 'Plus Jakarta Sans', system-ui, sans-serif; }
        .card { background: #1E1E20; border: 1px solid #323236; border-radius: 16px; }
        .money { font-variant-numeric: tabular-nums; letter-spacing: -.01em; }
        .mono { font-family: 'JetBrains Mono', ui-monospace, monospace; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; }
        .pill-wait { background: rgba(250, 204, 21, .12); color: #FDE68A; border: 1px solid rgba(250, 204, 21, .3); }
        .pill-ok { background: rgba(16, 185, 129, .14); color: #6EE7B7; border: 1px solid rgba(16, 185, 129, .35); }
        .pill-bad { background: rgba(237, 85, 53, .14); color: #FFB1A0; border: 1px solid rgba(237, 85, 53, .35); }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 0 18px; border-radius: 11px; font-size: 13px; font-weight: 800; border: 1px solid transparent; cursor: pointer; }
        .btn-primary { background: #0B7B7A; color: #fff; }
        .btn-primary:hover { background: #096A69; }
        .btn-ghost { background: #232326; color: #E4E4E7; border-color: #34343A; }
        .btn-ghost:hover { background: #2C2C30; }
        .qrbox { background: #fff; border-radius: 14px; padding: 12px; display: inline-flex; }
        .qrbox img, .qrbox canvas { display: block; width: 200px; height: 200px; }
        .copybox { background: #151517; border: 1px dashed #3F3F46; border-radius: 12px; padding: 12px 14px; }
        .steps li { padding-left: 1.6rem; position: relative; }
        .steps li::before { content: attr(data-n); position: absolute; left: 0; top: 0; width: 1.1rem; height: 1.1rem; border-radius: 999px; background: rgba(14,149,148,.16); border: 1px solid rgba(14,149,148,.4); color: #5EEAD4; font-size: 9.5px; font-weight: 800; display: flex; align-items: center; justify-content: center; }
        @media (max-width: 767px) {
            .qrbox img, .qrbox canvas { width: 176px; height: 176px; }
        }
    </style>
</head>
<body class="min-h-screen flex flex-col">

<header class="border-b border-[#323236]">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-2">
        <a href="index.php" class="flex items-center gap-2 shrink-0">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" width="112" height="36" class="h-7 w-auto object-contain">
        </a>
        <a href="topup.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] text-white text-xs font-semibold">
            <i class="fa-solid fa-gamepad text-xs"></i> Top Up
        </a>
    </div>
</header>

<main class="flex-1 max-w-4xl w-full mx-auto px-4 sm:px-6 py-6 sm:py-8">

    <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
        <div>
            <p class="text-[11.5px] font-bold text-[#9A9AA3]">Invoice</p>
            <h1 class="mono text-lg sm:text-xl font-bold tracking-tight"><?= htmlspecialchars($arb_trx) ?></h1>
        </div>
        <span id="statusPill" class="pill <?= $status_tone === 'ok' ? 'pill-ok' : ($status_tone === 'bad' ? 'pill-bad' : 'pill-wait') ?>">
            <i class="fa-solid <?= $status_tone === 'ok' ? 'fa-circle-check' : ($status_tone === 'bad' ? 'fa-circle-xmark' : 'fa-clock') ?> text-[10px]"></i>
            <span id="statusLabel"><?= htmlspecialchars($status_label) ?></span>
        </span>
    </div>

    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px] items-start">
        <!-- KIRI: detail pesanan + pembayaran -->
        <div class="space-y-4">
            <section class="card p-5">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3]">Produk</p>
                        <p class="text-[14px] font-bold leading-tight mt-0.5"><?= htmlspecialchars($arb_product) ?></p>
                        <?php if ($arb_target !== ''): ?>
                        <p class="text-[11.5px] text-[#8B8B93] mt-1">Tujuan: <span class="mono text-[#C7C7CE]"><?= htmlspecialchars($arb_target) ?></span></p>
                        <?php endif; ?>
                    </div>
                    <div class="text-right shrink-0">
                        <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3]">Total</p>
                        <p class="money text-lg font-extrabold">Rp <?= number_format($arb_amount, 0, ',', '.') ?></p>
                        <p class="text-[11px] text-[#8B8B93]"><?= $arb_qty ?> unit</p>
                    </div>
                </div>
            </section>

            <?php if ($arb_waiting): ?>
            <section class="card p-5" id="paySection">
                <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3]">Pembayaran</p>

                <?php if ($arb_channel === 'QRIS' && !empty($arb_action['qr_string'])): ?>
                <div class="mt-3 flex flex-col sm:flex-row gap-4 items-start">
                    <div class="qrbox">
                        <div id="qrTarget" aria-label="Kode QRIS"></div>
                    </div>
                    <div class="flex-1 min-w-0 space-y-2.5">
                        <p class="text-[13px] font-bold">Scan QRIS</p>
                        <p class="text-[12px] text-[#A1A1AA] leading-relaxed">Buka aplikasi m-banking atau e-wallet apa pun, pilih bayar QRIS, lalu scan kode di samping.</p>
                        <div class="copybox">
                            <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93] mb-1">Kode QRIS</p>
                            <p id="qrString" class="mono text-[10.5px] text-[#C7C7CE] break-all leading-relaxed"><?= htmlspecialchars((string)$arb_action['qr_string']) ?></p>
                            <button type="button" class="btn btn-ghost mt-2 w-full" onclick="copyText('qrString', this)">
                                <i class="fa-regular fa-copy text-[11px]"></i> Salin kode QR
                            </button>
                        </div>
                    </div>
                </div>
                <?php elseif ($arb_channel === 'VIRTUAL_ACCOUNT' && !empty($arb_action['account_number'])): ?>
                <div class="mt-3 space-y-3">
                    <p class="text-[13px] font-bold">Virtual Account <?= htmlspecialchars((string)($arb_action['bank_code'] ?? '')) ?></p>
                    <p class="text-[12px] text-[#A1A1AA] leading-relaxed">Buka m-banking, pilih transfer ke virtual account, lalu masukkan nomor di bawah.</p>
                    <div class="copybox">
                        <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93] mb-1">Nomor VA</p>
                        <p id="vaNumber" class="mono text-xl font-bold tracking-wider"><?= htmlspecialchars((string)$arb_action['account_number']) ?></p>
                        <button type="button" class="btn btn-ghost mt-2 w-full" onclick="copyText('vaNumber', this)">
                            <i class="fa-regular fa-copy text-[11px]"></i> Salin nomor
                        </button>
                    </div>
                </div>
                <?php elseif (!empty($arb_action['redirect_url'])): ?>
                <div class="mt-3 space-y-3">
                    <p class="text-[13px] font-bold">Lanjutkan di aplikasi pembayaran</p>
                    <a href="<?= htmlspecialchars((string)$arb_action['redirect_url']) ?>" target="_blank" rel="noopener" class="btn btn-primary w-full">Buka halaman pembayaran</a>
                </div>
                <?php elseif (!empty($arb_action['payment_code'])): ?>
                <div class="mt-3 space-y-3">
                    <p class="text-[13px] font-bold">Kode bayar <?= htmlspecialchars((string)($arb_action['retail_outlet'] ?? '')) ?></p>
                    <div class="copybox">
                        <p id="payCode" class="mono text-xl font-bold tracking-wider"><?= htmlspecialchars((string)$arb_action['payment_code']) ?></p>
                        <button type="button" class="btn btn-ghost mt-2 w-full" onclick="copyText('payCode', this)">
                            <i class="fa-regular fa-copy text-[11px]"></i> Salin kode
                        </button>
                    </div>
                </div>
                <?php else: ?>
                <p class="text-[12.5px] text-[#A1A1AA] mt-2 leading-relaxed">Instruksi pembayaran belum tersedia. Tekan cek status atau hubungi admin.</p>
                <?php endif; ?>

                <?php if ($arb_expires !== ''): ?>
                <p class="text-[11.5px] text-[#8B8B93] mt-4">Bayar sebelum <span class="text-[#C7C7CE] font-semibold" id="expiryLabel"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($arb_expires))) ?></span> WIB<span id="countdownWrap"> · sisa <span id="countdown" class="text-[#FDE68A] font-semibold">—</span></span></p>
                <?php endif; ?>

                <div class="flex flex-wrap gap-2 mt-4">
                    <button type="button" class="btn btn-ghost" onclick="pollOnce(true)" id="checkBtn">
                        <i class="fa-solid fa-rotate-right text-[11px]"></i> Cek status
                    </button>
                    <?php if ($arb_wa_link !== ''): ?>
                    <a href="<?= htmlspecialchars($arb_wa_link) ?>" target="_blank" rel="noopener" class="btn btn-ghost">
                        <i class="fa-brands fa-whatsapp text-[11px]"></i> Hubungi admin
                    </a>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

            <!-- HASIL -->
            <section class="card p-5 <?= ($arb_completed || $arb_failed) ? '' : 'hidden' ?>" id="resultCard">
                <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3]">Hasil pesanan</p>
                <pre id="resultText" class="mt-2 whitespace-pre-wrap break-words mono text-[12.5px] leading-relaxed <?= $arb_completed ? 'text-emerald-200' : 'text-[#FFB1A0]' ?>"><?= htmlspecialchars((string)($d['account_data'] ?? '')) ?></pre>
            </section>

            <?php if ($arb_completed): ?>
            <div class="flex flex-wrap gap-2">
                <a href="topup.php" class="btn btn-primary">Top up lagi</a>
                <a href="riwayat.php" class="btn btn-ghost">Riwayat pesanan</a>
            </div>
            <?php endif; ?>
        </div>

        <!-- KANAN: ringkasan -->
        <aside class="card p-5 space-y-3">
            <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3]">Ringkasan</p>
            <dl class="space-y-2 text-[12.5px]">
                <div class="flex justify-between gap-3"><dt class="text-[#8B8B93]">Status</dt><dd id="summaryStatus" class="font-semibold"><?= htmlspecialchars($status_label) ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="text-[#8B8B93]">Channel</dt><dd class="font-semibold"><?= htmlspecialchars($arb_channel !== '' ? $arb_channel : 'QRIS') ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="text-[#8B8B93]">Tipe harga</dt><dd class="font-semibold"><?= $arb_is_reseller ? 'Reseller' : 'Buyer' ?></dd></div>
                <div class="flex justify-between gap-3"><dt class="text-[#8B8B93]">Dibuat</dt><dd class="font-semibold"><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)$d['created_at']))) ?></dd></div>
            </dl>
            <div class="pt-3 border-t border-[#323236]">
                <p class="text-[10.5px] font-bold uppercase tracking-widest text-[#9A9AA3] mb-2">Alur</p>
                <ol class="steps space-y-2 text-[11.5px] text-[#A1A1AA] leading-relaxed">
                    <li data-n="1">Bayar sesuai nominal, jangan dibulatkan.</li>
                    <li data-n="2">Sistem memverifikasi lewat webhook resmi.</li>
                    <li data-n="3">Pesanan diteruskan ke supplier otomatis.</li>
                    <li data-n="4">Hasil muncul di halaman ini.</li>
                </ol>
            </div>
        </aside>
    </div>

    <p class="text-[11px] text-[#6B6B73] mt-6">Halaman ini memperbarui status otomatis. Jangan tutup bila ingin melihat hasil lebih cepat.</p>
</main>

<footer class="border-t border-[#323236] mt-auto">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 py-5 text-[11.5px] text-[#8B8B93] flex flex-wrap items-center justify-between gap-2">
        <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
        <a href="index.php" class="hover:text-white">Kembali ke beranda</a>
    </div>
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
        btn.innerHTML = '<i class="fa-solid fa-check text-[11px]"></i> Tersalin';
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
    if (paySection && status !== 'WAITING') paySection.classList.add('hidden');

    const resultCard = document.getElementById('resultCard');
    const resultText = document.getElementById('resultText');
    if (data.account_data && resultCard && resultText) {
        resultText.textContent = data.account_data;
        resultCard.classList.remove('hidden');
        resultCard.classList.toggle('hidden', false);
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
        box.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#232326;border:1px solid #3F3F46;color:#fff;padding:10px 16px;border-radius:12px;font-size:12.5px;font-weight:600;z-index:60;max-width:92vw;text-align:center;box-shadow:0 8px 30px rgba(0,0,0,.4)';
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
</body>
</html>
