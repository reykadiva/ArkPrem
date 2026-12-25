<?php
/**
 * ====================================================================
 * ArkPrem - SOSMED BOOSTER
 * ====================================================================
 * Alur bertingkat: platform, lalu server, lalu kategori, baru layanan.
 * Harga Arbakti dihitung per 1.000 unit.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
require_once __DIR__ . '/includes/manual_products.php';
require_once __DIR__ . '/includes/order_wallet.php';

arb_migrate();

$orderCsrf = ark_order_csrf_token();
$checkoutToken = ark_checkout_token();

// Halaman publik hanya membaca sesi. Kunci sesi dilepas lebih awal supaya
// permintaan bersamaan tidak saling menunggu dan worker tidak menumpuk.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();


$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$current_reseller = $is_reseller ? ark_reseller() : null;
$web_name = ark_setting('web_name', 'ArkPrem');
$price_col = $is_reseller ? 'price_reseller' : 'price_buyer';

$serviceId = (int)($_GET['service'] ?? 0);
$plat = trim((string)($_GET['p'] ?? ''));
$server = trim((string)($_GET['s'] ?? ''));
$category = trim((string)($_GET['c'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 40;

$sellOf = function (array $row) use ($price_col) {
    $sell = (float)($row[$price_col] ?? 0);
    return $sell > 0 ? $sell : (float)($row['price_buyer'] ?? 0);
};

$platforms = [];
if ($ready) {
    $q = mysqli_query($conn, "SELECT brand, COUNT(*) jumlah FROM arbakti_products
                              WHERE source='sosmed' AND status=1 AND brand<>'' GROUP BY brand");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $canon = arb_sosmed_allowed((string)$r['brand']);
            if ($canon === '') continue;
            if (!isset($platforms[$canon])) $platforms[$canon] = ['jumlah' => 0, 'labels' => []];
            $platforms[$canon]['jumlah'] += (int)$r['jumlah'];
            $platforms[$canon]['labels'][] = (string)$r['brand'];
        }
    }
}

$service = null;
if ($serviceId > 0) {
    $service = arb_sosmed_pick($serviceId);
    if ($service) $plat = arb_sosmed_allowed((string)$service['brand']);
}
if ($plat !== '' && !isset($platforms[$plat])) $plat = '';

// Ringkasan server dan kategori untuk platform terpilih.
// Server dan kategori dihitung dengan ekspresi yang sama seperti daftar layanan,
// jadi angka di dropdown selalu sama dengan jumlah kartu yang tampil.
$srvSql = "TRIM(IFNULL(NULLIF(sosmed_server,''),'Utama'))";
$catSql = "TRIM(IFNULL(NULLIF(sosmed_category,''),'Lainnya'))";
$servers = [];
$categories = [];
$brandIn = '';
if ($ready && $plat !== '') {
    $labels = array_unique(array_merge([$plat], $platforms[$plat]['labels'] ?? []));
    $in = [];
    foreach ($labels as $lb) $in[] = "'" . mysqli_real_escape_string($conn, $lb) . "'";
    $brandIn = implode(',', $in);
    $whereBase = "source='sosmed' AND status=1 AND brand IN ($brandIn)";

    $qs = mysqli_query($conn, "SELECT $srvSql AS srv, COUNT(DISTINCT id) jumlah FROM arbakti_products
                               WHERE $whereBase GROUP BY srv ORDER BY srv ASC");
    if ($qs) while ($r = mysqli_fetch_assoc($qs)) {
        $label = arb_sosmed_server_label($r['srv']);
        $servers[$label] = ($servers[$label] ?? 0) + (int)$r['jumlah'];
    }
    if (!$servers) $servers = ['Utama' => 0];
    if ($server === '' || !isset($servers[$server])) $server = (string)array_key_first($servers);

    $srvEsc = mysqli_real_escape_string($conn, $server);
    $whereServer = $whereBase . " AND $srvSql='$srvEsc'";
    $qc = mysqli_query($conn, "SELECT $catSql AS cat, COUNT(DISTINCT id) jumlah FROM arbakti_products
                               WHERE $whereServer GROUP BY cat ORDER BY jumlah DESC");
    if ($qc) while ($r = mysqli_fetch_assoc($qc)) {
        $label = trim((string)$r['cat']) !== '' ? (string)$r['cat'] : 'Lainnya';
        $categories[$label] = ($categories[$label] ?? 0) + (int)$r['jumlah'];
    }
    if ($category === '' || !isset($categories[$category])) {
        ksort($categories);
        $category = $categories ? (string)array_key_first($categories) : '';
    }
}

$rows = [];
$total = 0;
if ($ready && !$service && $plat !== '' && $category !== '') {
    $srvEsc = mysqli_real_escape_string($conn, $server);
    $catEsc = mysqli_real_escape_string($conn, $category);
    $where = ["source='sosmed'", "status=1", "brand IN ($brandIn)",
        "$srvSql='$srvEsc'", "$catSql='$catEsc'"];
    if ($search !== '') $where[] = "name LIKE '%" . mysqli_real_escape_string($conn, $search) . "%'";
    $w = implode(' AND ', $where);
    $qc = mysqli_query($conn, "SELECT COUNT(DISTINCT id) c FROM arbakti_products WHERE $w");
    if ($qc) $total = (int)(mysqli_fetch_assoc($qc)['c'] ?? 0);
    $offset = ($page - 1) * $per;
    $qr = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE $w ORDER BY price_modal ASC, name ASC LIMIT $offset, $per");
    if ($qr) while ($r = mysqli_fetch_assoc($qr)) $rows[] = $r;
}
$pages = max(1, (int)ceil($total / $per));
$err = trim((string)($_GET['err'] ?? ''));
$page_title = $service ? arb_sosmed_clean_name((string)$service['name']) : ($plat !== '' ? $plat . ' · ' . $category : 'Sosmed Booster');

/** URL halaman katalog dengan konteks yang sedang dipakai. */
$catalogUrl = function (array $over = []) use ($plat, $server, $category, $search, $page) {
    $q = array_filter(array_merge([
        'p' => $plat, 's' => $server, 'c' => $category,
        'q' => $search, 'page' => $page > 1 ? $page : '',
    ], $over), static fn ($v) => $v !== '' && $v !== null);
    return 'sosmed.php' . ($q ? '?' . http_build_query($q) : '');
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Sosmed booster otomatis di <?= htmlspecialchars($web_name) ?>. Follower, likes, dan views untuk Instagram, TikTok, Facebook, dan platform lain.">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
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
        <a href="login.php" class="btn btn-cta btn-sm">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg>
            Login Reseller
        </a>
        <?php endif; ?>
    </div>
</header>

<main class="wrap page">

    <?php if ($ready && $err !== ''): ?>
    <p class="alert" style="margin:16px 0 0"><?= htmlspecialchars($err) ?></p>
    <?php endif; ?>

<?php if (!$ready): ?>
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Sosmed Booster</span></nav>
    <div class="detail-main" style="max-width:560px">
        <h1 style="font-size:22px">Sosmed booster belum tersambung</h1>
        <p class="lede">Admin belum mengaktifkan supplier. Coba lagi nanti.</p>
        <a href="index.php" class="btn btn-ghost" style="margin-top:16px">Kembali ke layanan</a>
    </div>

<?php elseif ($service): ?>
    <?php
        $sellPer1000 = $sellOf($service);
        $min = max(1, (int)($service['min_qty'] ?? 1));
        $max = arb_sosmed_max($service['max_qty'] ?? 0);
        $walletReady = $is_reseller && ark_order_wallet_ready($conn);
        $walletBalance = $is_reseller ? ark_order_wallet_balance($conn, (int)($current_reseller['id'] ?? 0)) : null;
        $walletPriceMin = (int)ceil($sellPer1000 * $min / 1000);
        $walletEnough = $walletReady && $walletBalance !== null && ($walletBalance + 0.001) >= $walletPriceMin;
        $canon = arb_sosmed_allowed((string)$service['brand']);
        $svcServer = arb_sosmed_server_label($service['sosmed_server'] ?? '');
        $svcCat = trim((string)($service['sosmed_category'] ?? ''));
        if ($svcCat === '') $svcCat = arb_sosmed_category((string)$service['name']);
        $svcLower = mb_strtolower((string)$service['name']);
        $kind = arb_sosmed_target_kind((string)$service['name']);
        $isComment = $kind === 'comments';
        $noAt = $kind === 'username';
        $targetLabel = $isComment ? 'Link postingan' : 'Target';
        $targetPlaceholder = $isComment
            ? 'Tempel link postingan yang akan dikomentari'
            : ($noAt ? 'Username tanpa @, atau link postingan' : 'Tempel link postingan atau video');
        $stepQty = 1;
        $fixedTarget = (string)($_GET['target'] ?? '');
        $fixedComments = (string)($_GET['comments'] ?? '');
        $qtyPresets = array_values(array_unique(array_filter([100, 300, 500, 1000, 5000, $max > 0 ? $max : 0])));
    ?>
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <a href="sosmed.php">Sosmed Booster</a><em>/</em>
        <a href="sosmed.php?p=<?= urlencode($canon) ?>&amp;s=<?= urlencode($svcServer) ?>&amp;c=<?= urlencode($svcCat) ?>"><?= htmlspecialchars($canon) ?></a><em>/</em>
        <span><?= htmlspecialchars($svcCat) ?></span>
    </nav>

    <div class="detail">
        <section class="detail-main">
            <div class="detail-head">
                <div>
                    <p class="detail-kicker"><?= htmlspecialchars($canon) ?> · <?= htmlspecialchars($svcServer) ?> · <?= htmlspecialchars($svcCat) ?></p>
                    <h1><?= htmlspecialchars(arb_sosmed_clean_name($service['name'])) ?></h1>
                </div>
            </div>

            <p class="detail-note" style="display:block">
                Harga Rp <?= number_format($sellPer1000, 0, ',', '.') ?> per 1.000 unit.
                <?= $max > 0 ? 'Batas ' . number_format($min, 0, ',', '.') . ' sampai ' . number_format($max, 0, ',', '.') : 'Minimal ' . number_format($min, 0, ',', '.') ?> unit.
            </p>

            <form method="post" action="sosmed-order.php" id="smForm"
                  data-per1000="<?= htmlspecialchars((string)$sellPer1000) ?>"
                  data-min="<?= $min ?>" data-max="<?= $max ?>"
                  data-wallet-ready="<?= $walletReady ? '1' : '0' ?>"
                  data-wallet-balance="<?= $walletBalance !== null ? htmlspecialchars((string)$walletBalance, ENT_QUOTES, 'UTF-8') : '' ?>"
                  data-noat="<?= $noAt ? '1' : '' ?>"<?= $isComment ? ' data-comments="1"' : '' ?>>
                <input type="hidden" name="product_id" value="<?= (int)$service['id'] ?>">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($orderCsrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="checkout_token" value="<?= htmlspecialchars($checkoutToken, ENT_QUOTES, 'UTF-8') ?>">
                <?php if (!$is_reseller): ?><input type="hidden" name="payment_method" value="qris"><?php endif; ?>

                <div class="form-row">
                    <label class="field-label" for="target"><?= htmlspecialchars($targetLabel) ?></label>
                    <input id="target" name="target" class="field" required maxlength="180"
                           autocomplete="off" spellcheck="false" autocapitalize="off"
                           placeholder="<?= htmlspecialchars($targetPlaceholder) ?>" value="<?= htmlspecialchars($fixedTarget) ?>">
                    <p class="field-help" id="targetHelp"><?= $isComment ? 'Link postingan yang dikomentari.' : ($noAt ? 'Tulis username tanpa tanda @. Akun tidak boleh dikunci.' : 'Tempel link postingan atau video. Akun tidak boleh dikunci.') ?></p>
                </div>

                <?php if ($isComment): ?>
                <div class="form-row">
                    <label class="field-label" for="comments">Komentar (satu per baris)</label>
                    <textarea id="comments" name="comments" class="field field-area" required rows="4" maxlength="900"
                              placeholder="Tulis komentar, satu komentar per baris"><?= htmlspecialchars($fixedComments) ?></textarea>
                    <p class="field-help">Jumlah baris sebaiknya sama dengan jumlah unit.</p>
                </div>
                <?php endif; ?>

                <div class="form-row">
                    <label class="field-label" for="qty">Jumlah unit</label>
                    <input id="qty" name="qty" type="number" class="field" required min="<?= $min ?>"
                           <?= $max > 0 ? 'max="' . $max . '"' : '' ?> step="1" value="<?= $min ?>" inputmode="numeric">
                    <div class="qty-pills" id="qtyPills">
                        <?php foreach ($qtyPresets as $preset): ?>
                        <button type="button" class="qty-pill" data-qty="<?= (int)$preset ?>"><?= $preset === $max ? 'Max' : number_format($preset, 0, ',', '.') ?></button>
                        <?php endforeach; ?>
                    </div>
                    <p class="field-help" id="qtyHelp" hidden></p>
                </div>

                <div class="form-row">
                    <label class="field-label" for="wa">Nomor WhatsApp</label>
                    <div class="wa-input">
                        <span class="wa-prefix">+62</span>
                        <input id="wa" name="wa" class="field" type="tel" required inputmode="numeric"
                               maxlength="16" autocomplete="tel" placeholder="81234567890">
                    </div>
                    <p class="field-help">Masukkan nomor tanpa angka 0 atau 62 di awal (contoh: 81234567890)</p>
                </div>

                <div class="form-row">
                    <div class="total">
                        <div>
                            <p>Total bayar</p>
                            <div class="price" id="smPrice">Rp <?= number_format((int)ceil($sellPer1000 * $min / 1000), 0, ',', '.') ?></div>
                        </div>
                        <span class="tag"><?= $is_reseller ? 'Harga reseller' : 'Harga buyer' ?></span>
                    </div>
                </div>

                <div class="form-row">
                    <?php if ($is_reseller): ?>
                    <p class="field-label">Metode Pembayaran</p>
                    <div class="pay-methods" role="radiogroup" aria-label="Metode pembayaran">
                        <label class="pay pay-choice">
                            <input type="radio" name="payment_method" value="qris" id="smPayQris" checked>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h3v3h-3zM20 14v2M14 20h2M19 19h1"/></svg>
                            <div><b>QRIS</b><span>Semua bank dan e-wallet. Kode bayar muncul di invoice.</span></div>
                        </label>
                        <label class="pay pay-choice<?= $walletEnough ? '' : ' is-disabled' ?>" id="smWalletChoice">
                            <input type="radio" name="payment_method" value="wallet" id="smPayWallet"<?= $walletEnough ? '' : ' disabled' ?>>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 7.5h18v11H3z"/><path d="M3 10.5h18M16.5 14.5h2"/><path d="M6 7.5V5.5h11l1 2"/></svg>
                            <div>
                                <b>Saldo Deposit</b>
                                <span>Saldo Anda: Rp <?= number_format((float)($walletBalance ?? 0), 0, ',', '.') ?></span>
                                <small id="smWalletNote"><?php if (!$walletReady): ?>Saldo Deposit belum tersedia untuk checkout ini.<?php elseif ($walletBalance === null): ?>Saldo belum dapat dibaca. Silakan coba beberapa saat lagi.<?php elseif (!$walletEnough): ?>Saldo kurang Rp <?= number_format(max(0, $walletPriceMin - (float)$walletBalance), 0, ',', '.') ?>.<?php else: ?>Potong saldo sesuai harga reseller, tanpa biaya layanan QRIS.<?php endif; ?></small>
                            </div>
                        </label>
                    </div>
                    <?php else: ?>
                    <div class="pay">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h3v3h-3zM20 14v2M14 20h2M19 19h1"/></svg>
                        <div><b>QRIS</b><span>Semua bank dan e-wallet. Kode bayar muncul di invoice.</span></div>
                    </div>
                    <?php endif; ?>
                </div>

                <button type="submit" class="btn btn-primary" id="smBtn">Lanjut ke pembayaran</button>
            </form>

            <script>
            (function () {
                var form = document.getElementById('smForm');
                if (!form) return;
                var qtyEl = document.getElementById('qty');
                var priceEl = document.getElementById('smPrice');
                var helpEl = document.getElementById('qtyHelp');
                var btn = document.getElementById('smBtn');
                var target = document.getElementById('target');
                var commentsEl = document.getElementById('comments');
                var pills = Array.prototype.slice.call(document.querySelectorAll('.qty-pill'));
                var walletRadio = document.getElementById('smPayWallet');
                var qrisRadio = document.getElementById('smPayQris');
                var walletChoice = document.getElementById('smWalletChoice');
                var walletNote = document.getElementById('smWalletNote');
                var per1000 = parseFloat(form.getAttribute('data-per1000')) || 0;
                var min = parseInt(form.getAttribute('data-min'), 10) || 1;
                var max = parseInt(form.getAttribute('data-max'), 10) || 0;
                var noAt = form.getAttribute('data-noat') === '1';
                var walletReady = form.getAttribute('data-wallet-ready') === '1';
                var walletBalance = parseFloat(form.getAttribute('data-wallet-balance'));
                var fmt = new Intl.NumberFormat('id-ID');

                function total(qty) { return Math.ceil(per1000 * qty / 1000); }

                function paint() {
                    var qty = parseInt(qtyEl.value, 10) || 0;
                    var bad = qty < min || (max > 0 && qty > max) || qty < 1;
                    qtyEl.setAttribute('aria-invalid', bad ? 'true' : 'false');
                    btn.disabled = bad;
                    if (priceEl) priceEl.textContent = 'Rp ' + fmt.format(total(Math.max(qty, min)));
                    if (helpEl) {
                        helpEl.hidden = !bad;
                        helpEl.textContent = 'Jumlah harus antara ' + fmt.format(min)
                            + (max > 0 ? ' dan ' + fmt.format(max) : ' ke atas') + ' unit.';
                    }
                    if (walletRadio) {
                        var totalNow = total(Math.max(qty, min));
                        var hasBalance = isFinite(walletBalance);
                        var enough = walletReady && hasBalance && (walletBalance + 0.001 >= totalNow);
                        walletRadio.disabled = bad || !enough;
                        if (walletChoice) walletChoice.classList.toggle('is-disabled', !enough);
                        if (!enough && walletRadio.checked && qrisRadio) qrisRadio.checked = true;
                        if (walletNote) {
                            if (!walletReady) walletNote.textContent = 'Saldo Deposit belum tersedia untuk checkout ini.';
                            else if (!hasBalance) walletNote.textContent = 'Saldo belum dapat dibaca. Silakan coba beberapa saat lagi.';
                            else if (!enough) walletNote.textContent = 'Saldo kurang Rp ' + fmt.format(Math.max(0, totalNow - walletBalance)) + '.';
                            else walletNote.textContent = 'Potong saldo sebesar Rp ' + fmt.format(totalNow) + ' tanpa biaya layanan QRIS.';
                        }
                    }
                    pills.forEach(function (p) {
                        var v = parseInt(p.getAttribute('data-qty'), 10) || 0;
                        p.setAttribute('aria-pressed', v === qty ? 'true' : 'false');
                    });
                }

                // Username cukup dibersihkan dari @ di awal, link dibiarkan apa adanya.
                function tidyTarget() {
                    if (!target || !noAt) return;
                    var v = target.value.replace(/^\s+/, '');
                    if (v.charAt(0) === '@') v = v.replace(/^@+/, '');
                    if (v !== target.value) target.value = v;
                }

                qtyEl.addEventListener('input', paint);
                qtyEl.addEventListener('change', paint);
                pills.forEach(function (p) {
                    p.addEventListener('click', function () {
                        qtyEl.value = p.getAttribute('data-qty');
                        paint();
                        qtyEl.focus();
                    });
                });
                if (target) {
                    target.addEventListener('blur', tidyTarget);
                    target.addEventListener('paste', function () { window.setTimeout(tidyTarget, 0); });
                }
                if (commentsEl) {
                    commentsEl.addEventListener('input', function () {
                        commentsEl.setAttribute('aria-invalid', commentsEl.value.trim() === '' ? 'true' : 'false');
                    });
                }

                form.addEventListener('submit', function (ev) {
                    tidyTarget();
                    var qty = parseInt(qtyEl.value, 10) || 0;
                    var ok = qty >= min && (max <= 0 || qty <= max);
                    var filled = target && target.value.trim() !== '';
                    if (!ok || !filled || (commentsEl && commentsEl.value.trim() === '')) {
                        ev.preventDefault();
                        paint();
                    }
                });

                // Nomor WhatsApp: bersihkan awalan 0/62 dan simpan untuk order berikutnya.
                var waEl = document.getElementById('wa');
                if (waEl) {
                    var waDigits = function (v) {
                        var d = String(v || '').replace(/\D+/g, '');
                        while (d.indexOf('62') === 0) d = d.slice(2);
                        while (d.charAt(0) === '0') d = d.slice(1);
                        return d;
                    };
                    try {
                        var saved = window.localStorage.getItem('arkprem.wa');
                        if (saved && waEl.value === '') waEl.value = waDigits(saved);
                    } catch (e) {}
                    waEl.addEventListener('input', function () {
                        var d = waDigits(waEl.value);
                        if (waEl.value !== d) waEl.value = d;
                        waEl.setAttribute('aria-invalid', d.length >= 8 && d.length <= 14 ? 'false' : 'true');
                    });
                    waEl.addEventListener('paste', function () {
                        window.setTimeout(function () { waEl.value = waDigits(waEl.value); }, 0);
                    });
                    form.addEventListener('submit', function (ev) {
                        var d = waDigits(waEl.value);
                        waEl.value = d;
                        try { window.localStorage.setItem('arkprem.wa', d); } catch (e) {}
                        if (d.length < 8 || d.length > 14) {
                            ev.preventDefault();
                            waEl.setAttribute('aria-invalid', 'true');
                            waEl.focus();
                        }
                    });
                }

                // Hitung ulang saat halaman dibuka dan saat kembali lewat tombol Back.
                paint();
                window.addEventListener('DOMContentLoaded', paint);
                window.addEventListener('pageshow', function () { paint(); });
            })();
            </script>
        </section>
    </div>

<?php elseif ($ready && $plat !== ''): ?>
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <a href="sosmed.php">Sosmed Booster</a><em>/</em>
        <span><?= htmlspecialchars($plat) ?></span>
    </nav>

    <section class="svc-hero" aria-labelledby="sosmedHeroTitle">
        <div class="svc-hero-art" data-no-media><img src="assets/services/sosmed-booster.webp" alt="" width="520" height="693" fetchpriority="high" decoding="async"></div>
        <div class="svc-hero-copy">
            <p class="eyebrow">Sosmed booster</p>
            <h1 id="sosmedHeroTitle">Sosmed Booster · <?= htmlspecialchars($plat) ?></h1>
            <p class="lead"><?= (int)($platforms[$plat]['jumlah'] ?? 0) ?> layanan siap diproses otomatis. Pilih server dan kategori, lalu bayar QRIS.</p>
            <div class="svc-hero-actions">
                <a href="#sosmedList" class="btn btn-primary btn-sm">Lihat layanan</a>
                <a href="sosmed.php" class="btn btn-ghost btn-sm">Ganti platform</a>
            </div>
        </div>
    </section>

    <form method="get" action="sosmed.php" class="sosmed-pick" id="sosmedPick">
        <input type="hidden" name="p" value="<?= htmlspecialchars($plat) ?>">
        <div>
            <label class="field-label" for="s">Server</label>
            <select id="s" name="s" class="field field-select">
                <?php foreach ($servers as $label => $count): ?>
                <option value="<?= htmlspecialchars((string)$label) ?>"<?= $label === $server ? ' selected' : '' ?>><?= htmlspecialchars($label) ?> (<?= (int)$count ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="field-label" for="c">Kategori</label>
            <select id="c" name="c" class="field field-select">
                <?php foreach ($categories as $label => $count): ?>
                <option value="<?= htmlspecialchars((string)$label) ?>"<?= $label === $category ? ' selected' : '' ?>><?= htmlspecialchars($label) ?> (<?= (int)$count ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="field-label" for="q">Cari</label>
            <input id="q" name="q" type="search" class="field" placeholder="Nama layanan" value="<?= htmlspecialchars($search) ?>" aria-label="Cari layanan">
        </div>
        <button type="submit" class="btn btn-primary" id="pickSubmit">Tampilkan</button>
    </form>

    <script>
    (function () {
        var form = document.getElementById('sosmedPick');
        if (!form) return;
        var srv = document.getElementById('s');
        var cat = document.getElementById('c');
        var btn = document.getElementById('pickSubmit');
        // Tanpa tombol: ubah server atau kategori langsung memuat daftar baru.
        if (btn) btn.hidden = true;
        function go(resetCat) {
            if (resetCat && cat && cat.options.length) cat.selectedIndex = 0;
            form.submit();
        }
        if (srv) srv.addEventListener('change', function () { go(true); });
        if (cat) cat.addEventListener('change', function () { go(false); });
    })();
    </script>

    <div class="toolbar" id="sosmedList" style="margin-top:18px">
        <p class="count"><?= (int)$total ?> layanan<?= $search !== '' ? ' cocok' : '' ?> · <?= htmlspecialchars($server) ?> · <?= htmlspecialchars($category) ?></p>
        <a class="btn btn-ghost btn-sm" href="sosmed.php">Ganti platform</a>
    </div>

    <?php if (empty($rows)): ?>
    <p class="empty">Belum ada layanan di kategori ini. Coba kategori atau server lain.</p>
    <?php else: ?>
    <div class="grid-pack">
        <?php foreach ($rows as $item): ?>
        <?php
            $itKind = arb_sosmed_target_kind((string)$item['name']);
            $itTag = $itKind === 'username' ? 'Username' : ($itKind === 'comments' ? 'Link + komentar' : 'Link');
        ?>
        <a class="pack" href="sosmed.php?service=<?= (int)$item['id'] ?>">
            <div>
                <div class="pack-top">
                    <h3 class="pack-name"><?= htmlspecialchars(arb_sosmed_clean_name((string)$item['name'])) ?></h3>
                    <span class="tag"><?= $itTag ?></span>
                </div>
                <?php $noteTxt = arb_sosmed_note((string)$item['note']); if ($noteTxt !== ''): ?><p class="pack-note"><?= htmlspecialchars(mb_substr($noteTxt, 0, 120)) ?></p><?php endif; ?>
            </div>
            <div class="pack-foot">
                <div class="price">Rp <?= number_format($sellOf($item), 0, ',', '.') ?><span>per 1.000 · min <?= number_format(max(1, (int)$item['min_qty']), 0, ',', '.') ?></span></div>
                <span class="btn btn-ghost btn-sm">Pilih</span>
            </div>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Halaman layanan">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($catalogUrl(['page' => $page - 1])) ?>">Sebelumnya</a><?php endif; ?>
        <span>Halaman <?= $page ?> / <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($catalogUrl(['page' => $page + 1])) ?>">Berikutnya</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>

<?php elseif ($ready): ?>
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Sosmed Booster</span></nav>
    <section class="svc-hero" aria-labelledby="sosmedHeroTitle">
        <div class="svc-hero-art" data-no-media><img src="assets/services/sosmed-booster.webp" alt="" width="520" height="693" fetchpriority="high" decoding="async"></div>
        <div class="svc-hero-copy">
            <p class="eyebrow">Sosmed booster</p>
            <h1 id="sosmedHeroTitle">Sosmed Booster</h1>
            <p class="lead"><?= count($platforms) ?> platform · followers, likes, views, dan komentar. Harga per 1.000 unit, diproses otomatis.</p>
            <div class="svc-hero-actions">
                <a href="#sosmedList" class="btn btn-primary btn-sm">Lihat layanan</a>
                <a href="sosmed.php" class="btn btn-ghost btn-sm">Ganti platform</a>
            </div>
        </div>
    </section>

    <?php if (empty($platforms)): ?>
    <div class="detail-main" style="max-width:560px">
        <h2>Katalog sosmed belum tersedia</h2>
        <p class="lede">Admin perlu menjalankan sinkron katalog dari panel Arbakti.</p>
    </div>
    <?php else: ?>
    <div class="grid-plat">
        <?php foreach (arb_sosmed_platform_list() as $canon => $info): if (!isset($platforms[$canon])) continue; ?>
        <?php $img = arb_sosmed_asset($canon); ?>
        <a class="plat" href="sosmed.php?p=<?= urlencode($canon) ?>">
            <div class="plat-art" data-media-initial="<?= htmlspecialchars($canon) ?>">
                <?php if ($img !== ''): ?>
                <img src="<?= htmlspecialchars($img) ?>" alt="<?= htmlspecialchars($canon) ?>" width="300" height="300" decoding="async">
                <?php endif; ?>
            </div>
            <div class="plat-name"><?= htmlspecialchars($canon) ?></div>
            <div class="plat-meta"><?= (int)$platforms[$canon]['jumlah'] ?> layanan</div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>
</main>

<?php ark_render_manual_products('sosmed'); ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script src="<?= ark_asset('assets/js/media.js') ?>" defer></script>
</body>
</html>
