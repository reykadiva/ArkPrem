<?php
/**
 * ====================================================================
 * ArkPrem - TOP UP GAME (katalog Arbakti)
 * ====================================================================
 * Tampilan memakai sistem visual di assets/css/app.css.
 * Produk cek username tidak dijual di katalog, jadi tidak ikut dihitung.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
require_once __DIR__ . '/includes/manual_products.php';

arb_migrate();

// Halaman publik hanya membaca sesi. Kunci sesi dilepas lebih awal supaya
// permintaan bersamaan tidak saling menunggu dan worker tidak menumpuk.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();


$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();

$brand = trim((string)($_GET['brand'] ?? ''));
$sku = trim((string)($_GET['sku'] ?? ''));
$region = arb_region_parse((string)($_GET['region'] ?? ''));

function arb_price_col($role) {
    return $role === 'reseller' ? 'price_reseller' : 'price_buyer';
}

function arb_sku_row($sku, $onlyActive = true) {
    global $conn;
    $s = mysqli_real_escape_string($conn, (string)$sku);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND ext_id='$s'" . ($onlyActive ? " AND status=1" : '') . " LIMIT 1");
    return $q ? mysqli_fetch_assoc($q) : null;
}

function arb_row_price($row, $price_col) {
    $p = (float)($row[$price_col] ?? 0);
    if ($p <= 0) $p = (float)($row['price_buyer'] ?? 0);
    return $p;
}

if (!function_exists('arb_note_text')) {
    /** Catatan kosong atau yang hanya mengulang nama produk tidak ditampilkan. */
    function arb_note_text($note, $name = '') {
        $note = trim((string)$note);
        if ($note === '' || $note === '-' || $note === 'â€”') return '';
        $name = trim((string)$name);
        if ($name !== '' && mb_strtolower($note) === mb_strtolower($name)) return '';
        return $note;
    }
}

if (!function_exists('arb_sell_rows')) {
    /** Buang produk cek username dari daftar jual. */
    function arb_sell_rows(array $rows) {
        $out = [];
        foreach ($rows as $r) {
            if (arb_region_is_checker((string)($r['name'] ?? ''))) continue;
            $out[] = $r;
        }
        return $out;
    }
}

if (!function_exists('arb_initial')) {
    function arb_initial($name) {
        return mb_strtoupper(mb_substr(trim((string)$name), 0, 1));
    }
}

$web_name = ark_setting('web_name', 'ArkPrem');
$price_col = arb_price_col($role);

$detail = null;
if ($sku !== '' && $ready) {
    $detail = arb_sku_row($sku);
    if ($detail && arb_region_is_checker((string)$detail['name'])) $detail = null;
    if ($detail) {
        $brand = (string)$detail['brand'];
    } else {
        $sku = '';
    }
}

// ------------------------------------------------------------
// Satu brand: daftar paket dan region
// ------------------------------------------------------------
$brand_rows = [];
$regions = [];
$region_active = '';
$brand_all_count = 0;
if (!$detail && $brand !== '' && $ready) {
    $b = mysqli_real_escape_string($conn, $brand);
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='topup' AND status=1 AND brand='$b' ORDER BY price_modal ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $brand_rows[] = $r;
    $brand_rows = arb_sell_rows($brand_rows);
    if (empty($brand_rows)) {
        $brand = '';
    } else {
        $brand_all_count = count($brand_rows);
        $regions = arb_region_list($brand_rows, $price_col);
        // Indonesia sudah digabung di arb_region_list dan selalu di urutan atas.
        // Semua paket dirender; region dipilih lewat pill dan difilter di klien.
        $region_active = arb_region_resolve($region, $regions);
        if ($region_active === '' && !empty($regions)) {
            $region_active = (string)array_key_first($regions);
        }
        // Kode kanonik dipakai lagi untuk URL balik dan isian checkout.
        $region = $region_active;
    }
}
$brand_total = count($brand_rows);
$brand_min = 0.0;
foreach ($brand_rows as $p) {
    $pr = arb_row_price($p, $price_col);
    if ($pr > 0 && ($brand_min <= 0 || $pr < $brand_min)) $brand_min = $pr;
}

// ------------------------------------------------------------
// Daftar game
// ------------------------------------------------------------
$games = [];
$product_count = 0;
if (!$detail && $brand === '' && $ready) {
    $rows_by_brand = [];
    $q = mysqli_query($conn, "SELECT brand, name, price_buyer, price_reseller FROM arbakti_products
                              WHERE source='topup' AND status=1 AND brand<>'' ORDER BY brand ASC, price_modal ASC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) $rows_by_brand[(string)$r['brand']][] = $r;
    }
    foreach ($rows_by_brand as $gb => $rows) {
        $rows = arb_sell_rows($rows);
        if (empty($rows)) continue;
        $game_regions = arb_region_list($rows, $price_col);
        $min = 0.0;
        foreach ($rows as $r) {
            $pr = arb_row_price($r, $price_col);
            if ($pr > 0 && ($min <= 0 || $pr < $min)) $min = $pr;
        }
        $picker = null;
        if (count($game_regions) > 1) {            $list = [];
            foreach ($game_regions as $code => $info) {
                $list[] = [
                    'code'  => $code,
                    'label' => $info['label'],
                    'flag'  => arb_region_flag($code),
                    'count' => (int)$info['count'],
                    'min'   => (int)round((float)$info['min']),
                    'href'  => 'topup.php?brand=' . urlencode($gb) . '&region=' . urlencode($code),
                ];
            }
            $picker = ['brand' => $gb, 'regions' => $list];
        }
        $games[] = [
            'brand'   => $gb,
            'jumlah'  => count($rows),
            'min'     => $min,
            'regions' => $game_regions,
            'picker'  => $picker,
        ];
        $product_count += count($rows);
    }
}

$cover = $brand !== '' ? arb_game_cover($brand) : '';
$scene = 'assets/services/topup-game.webp';
if (!is_file(__DIR__ . '/' . $scene)) $scene = '';
$og_image = $cover !== '' ? $cover : $scene;

$page_title = $detail
    ? (string)$detail['name']
    : ($brand !== '' ? 'Top Up ' . $brand . ($region_active !== '' ? ' ' . arb_region_label($region_active) : '') : 'Top Up Game');

$region_label_active = $region_active !== '' ? arb_region_label($region_active) : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($web_name) ?></title>
    <meta name="description" content="Top up game otomatis di <?= htmlspecialchars($web_name) ?>. Pilih paket, isi ID, bayar QRIS, pesanan diproses setelah dana masuk.">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($web_name) ?>">
    <meta property="og:description" content="Top up game otomatis, bayar QRIS, pesanan diproses setelah dana masuk.">
    <?php if ($og_image !== ''): ?>
    <meta property="og:image" content="<?= htmlspecialchars($og_image) ?>">
    <?php endif; ?>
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
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36">
        </a>
        <nav class="nav" aria-label="Navigasi utama">
            <a href="index.php">Layanan</a>
            <?php if ($is_reseller): ?>
            <div class="top-actions">
                <?= ark_head_badge('css') ?>
                <?= ark_head_riwayat('css') ?>
            </div>
            <?php else: ?>
            <a href="login.php">Login</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="wrap page">

<?php if (!$ready): ?>
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Top Up Game</span></nav>
    <div class="detail-main" style="max-width:560px">
        <h1 style="font-size:22px">Top up belum tersambung</h1>
        <p class="lede">Admin belum mengaktifkan supplier Arbakti. Coba lagi nanti atau hubungi admin.</p>
        <a href="index.php" class="btn btn-ghost" style="margin-top:16px">Kembali ke layanan</a>
    </div>

<?php elseif ($detail): ?>
    <?php
        $price = arb_row_price($detail, $price_col);
        $spec = arb_idgame_spec((string)$detail['ext_id'], (string)$detail['brand'], (string)$detail['name']);
        $idCheck = !empty($spec['available']);
        $needZone = $idCheck && !empty($spec['has_zone']);
        $zoneOptions = $needZone ? (array)($spec['zones'] ?? []) : [];
        $useZoneSelect = $idCheck && $needZone && count($zoneOptions) > 0;
        $detailRegion = arb_region_from_name((string)$detail['name'], (string)$detail['brand']);
        $detailNote = arb_note_text($detail['note'], $detail['name']);
        $brandBack = 'topup.php?brand=' . urlencode($brand) . ($region !== '' ? '&region=' . urlencode($region) : '');
        $idValue = (string)($_GET['target'] ?? '');
        $zoneValue = (string)($_GET['zone'] ?? '');
        // Kata sambungan di banner: menyebut Server atau Zone sesuai bentuk kolomnya.
        $warnPart = $needZone ? ($useZoneSelect ? '&amp; Server ' : '&amp; Zone ') : '';
        $warnText = $warnPart === ''
            ? 'Pastikan ID Tujuan sudah benar. Pesanan yang sudah diproses tidak dapat di-refund.'
            : 'Pastikan ID ' . $warnPart . 'tujuan sudah benar. Pesanan yang sudah diproses tidak dapat di-refund.';
        $targetHelp = $idCheck
            ? ($needZone ? 'Nama akun dicek otomatis begitu ID dan server terisi.' : 'Nama akun dicek otomatis begitu ID terisi.')
            : 'Game ini tidak mendukung cek nickname otomatis. Pastikan User ID sudah benar sebelum membayar.';
        $helpManual = 'Cek nickname otomatis sedang tidak tersedia. Pastikan ID '
            . ($needZone ? 'dan server ' : '') . 'sudah benar sebelum membayar.';
    ?>
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <a href="topup.php">Top Up Game</a><em>/</em>
        <span><?= htmlspecialchars($brand) ?></span>
    </nav>

    <div class="detail">
        <section class="detail-main">
            <div class="detail-head">
                <?php if ($cover !== ''): ?>
                <img src="<?= htmlspecialchars($cover) ?>" alt="" width="52" height="72" class="detail-cover">
                <?php endif; ?>
                <div>
                    <p class="detail-kicker"><?= htmlspecialchars($detail['brand']) ?><?php if (!in_array($detailRegion, ['UMUM', 'ID'], true)): ?> Â· <?= htmlspecialchars(arb_region_label($detailRegion)) ?><?php endif; ?></p>
                    <h1><?= htmlspecialchars($detail['name']) ?></h1>
                </div>
            </div>

            <?php if ($detailNote !== ''): ?>
            <p class="detail-note">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                <span><?= htmlspecialchars($detailNote) ?></span>
            </p>
            <?php endif; ?>

            <form method="post" action="topup-order.php" id="orderForm"
                  data-sku="<?= htmlspecialchars((string)$detail['ext_id']) ?>"
                  data-brand="<?= htmlspecialchars((string)$brand) ?>"<?= $idCheck ? ' data-idcheck="1"' : '' ?>>
                <input type="hidden" name="sku" value="<?= htmlspecialchars($detail['ext_id']) ?>">
                <input type="hidden" name="brand" value="<?= htmlspecialchars($brand) ?>">
                <input type="hidden" name="region" value="<?= htmlspecialchars($region) ?>">

                <?php if (!empty($_GET['err'])): ?>
                <p class="alert" style="margin:0 0 16px"><?= htmlspecialchars((string)$_GET['err']) ?></p>
                <?php endif; ?>

                <div class="form-head">
                    <p class="form-head-title">Data akun</p>
                    <span class="form-badge form-badge-auto" id="badgeAuto"<?= $idCheck ? '' : ' hidden' ?>>Auto-Cek Nickname</span>
                    <span class="form-badge form-badge-manual" id="badgeManual"<?= $idCheck ? ' hidden' : '' ?>>Input Manual</span>
                </div>

                <div class="form-row">
                    <?php if ($useZoneSelect): ?>
                    <div class="field-pair">
                        <div>
                            <label class="field-label" for="target">ID akun game</label>
                            <input id="target" name="target" class="field" required minlength="3" maxlength="24"
                                   inputmode="numeric" autocomplete="off" autocapitalize="off" spellcheck="false"
                                   placeholder="Contoh: 12345678" value="<?= htmlspecialchars($idValue) ?>">
                        </div>
                        <div>
                            <label class="field-label" for="zone">Server</label>
                            <select id="zone" name="zone" class="field field-select" required>
                                <option value=""<?= $zoneValue === '' ? ' selected' : '' ?>>Pilih Server</option>
                                <?php foreach ($zoneOptions as $opt): ?>
                                <option value="<?= htmlspecialchars($opt['value']) ?>"<?= $zoneValue === $opt['value'] ? ' selected' : '' ?>><?= htmlspecialchars($opt['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <?php elseif ($needZone): ?>
                    <div class="field-pair">
                        <div>
                            <label class="field-label" for="target">ID akun game</label>
                            <input id="target" name="target" class="field" required minlength="3" maxlength="24"
                                   inputmode="numeric" autocomplete="off" autocapitalize="off" spellcheck="false"
                                   placeholder="Contoh: 12345678" value="<?= htmlspecialchars($idValue) ?>">
                        </div>
                        <div>
                            <label class="field-label" for="zone">Zone / server</label>
                            <input id="zone" name="zone" class="field" required minlength="1" maxlength="8"
                                   inputmode="numeric" autocomplete="off"
                                   placeholder="Contoh: 1234" value="<?= htmlspecialchars($zoneValue) ?>">
                        </div>
                    </div>
                    <?php else: ?>
                    <label class="field-label" for="target">Tujuan / ID akun game</label>
                    <input id="target" name="target" class="field" required minlength="3" maxlength="40"
                           inputmode="numeric" autocomplete="off" spellcheck="false"
                           placeholder="Contoh: 12345678" value="<?= htmlspecialchars($idValue) ?>">
                    <?php endif; ?>

                    <?php if ($idCheck): ?>
                    <div class="id-status" id="idStatus" data-state="idle" role="status" aria-live="polite">
                        <svg class="id-ico id-ico-wait" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M20.5 12a8.5 8.5 0 1 0-8.5 8.5"/></svg>
                        <svg class="id-ico id-ico-ok" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M4.5 12.5 9.7 17.7 19.5 7.5"/></svg>
                        <svg class="id-ico id-ico-bad" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.6v5.6M12 16.6h.01"/></svg>
                        <span class="id-status-text"></span>
                    </div>
                    <?php endif; ?>
                    <p class="field-help" id="targetHelp"
                       data-auto="<?= htmlspecialchars($targetHelp) ?>"
                       data-manual="<?= htmlspecialchars($helpManual) ?>"><?= htmlspecialchars($targetHelp) ?></p>
                </div>

                <div class="id-memo" id="idMemo" hidden>
                    <span class="id-memo-label">Terakhir:</span>
                    <div class="id-memo-list" id="idMemoList"></div>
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
                        <div class="total-head">
                            <p>Total bayar</p>
                            <div class="price">Rp <?= number_format($price, 0, ',', '.') ?></div>
                        </div>
                        <div class="total-tags">
                            <span class="tag">Region <?= htmlspecialchars(arb_region_label($detailRegion)) ?></span>
                            <span class="tag"><?= $is_reseller ? 'Harga reseller' : 'Harga buyer' ?></span>
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="pay">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h3v3h-3zM20 14v2M14 20h2M19 19h1"/></svg>
                        <div>
                            <b>QRIS</b>
                            <span>Semua bank dan e-wallet. Kode bayar muncul di invoice setelah pesanan dibuat.</span>
                        </div>
                    </div>
                </div>

                <?php if (!$idCheck): ?>
                <p class="warn-line">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 4.5 21 19.5H3z"/><path d="M12 10v4.5M12 17.2h.01"/></svg>
                    <span><?= $warnText ?></span>
                </p>
                <?php else: ?>
                <?php /* Muncul otomatis kalau cek nickname dari Arbakti sedang tidak menjawab. */ ?>
                <p class="warn-line" id="manualWarn" hidden>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 4.5 21 19.5H3z"/><path d="M12 10v4.5M12 17.2h.01"/></svg>
                    <span><?= $warnText ?></span>
                </p>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary" id="payBtn">Lanjut ke pembayaran</button>
            </form>

            <?php if ($idCheck): ?>
            <script>
            (function () {
                var form = document.getElementById('orderForm');
                if (!form) return;
                var idEl = document.getElementById('target');
                var zoneEl = document.getElementById('zone');
                var box = document.getElementById('idStatus');
                var text = box ? box.querySelector('.id-status-text') : null;
                var btn = document.getElementById('payBtn');
                if (!idEl || !box || !text || !btn) return;

                var DEBOUNCE = 700;
                var sku = form.getAttribute('data-sku') || '';
                var timer = 0, ctrl = null, seq = 0, guardId = 0;
                var done = { key: '', state: '', text: '' };
                var manualMode = false;

                // Modul cek Arbakti kadang tidak menjawab untuk game tertentu.
                // Form pindah ke mode input manual tanpa pesan gagal, dan kembali
                // sendiri ke auto-cek begitu balasan nickname normal lagi.
                var helpEl = document.getElementById('targetHelp');
                function setManual(on) {
                    manualMode = !!on;
                    if (badgeAuto) badgeAuto.hidden = manualMode;
                    if (badgeManual) badgeManual.hidden = !manualMode;
                    if (manualWarn) manualWarn.hidden = !manualMode;
                    if (helpEl) {
                        var alt = manualMode ? helpEl.getAttribute('data-manual') : helpEl.getAttribute('data-auto');
                        if (alt) helpEl.textContent = alt;
                    }
                    if (manualMode) paint('manual', '', true);
                }

                function pair() {
                    var zone = zoneEl ? zoneEl.value.trim() : '';
                    return { id: idEl.value.trim(), zone: zone };
                }

                function paint(state, message, allowSubmit) {
                    box.setAttribute('data-state', state);
                    text.textContent = message;
                    var bad = state === 'invalid' ? 'true' : 'false';
                    idEl.setAttribute('aria-invalid', bad);
                    if (zoneEl) zoneEl.setAttribute('aria-invalid', bad);
                    btn.disabled = !allowSubmit;
                }

                // Pilih-kata status agar tidak ada teks mentah API yang tampil.
                var MSG = {
                    loading: 'Mengecek ID akun...',
                    valid: 'Akun ditemukan: ',
                    invalid: 'ID tidak ditemukan, periksa lagi datanya.',
                    need: 'Silakan pilih server terlebih dahulu.',
                    busy: 'Pengecekan nickname otomatis sedang sibuk. Pastikan ID dan Zone/Server tujuan sudah benar sebelum membayar.',
                    busySimple: 'Pengecekan nickname otomatis sedang sibuk. Pastikan ID tujuan sudah benar sebelum membayar.',
                    broken: 'Gagal mengecek ID, silakan coba beberapa saat lagi.'
                };

                // Nickname bersih sebelum ditampilkan: buang sisa "null" dan
                // spasi berlebih yang kadang menyusup dari balasan API.
                function cleanNick(raw) {
                    var t = String(raw || '').replace(/\s+/g, ' ').trim();
                    for (var i = 0; i < 3; i++) {
                        t = t.replace(/(^|\s)(null|undefined|n\/?a|none|kosong)(\s|$)/gi, '$1$3').trim();
                        t = t.replace(/^[-\u2013\u2014"'` ]+|[-\u2013\u2014"'` ]+$/g, '').trim();
                    }
                    if (/^(null|undefined|n\/?a|none|kosong)$/i.test(t)) return '';
                    if (/^(null|undefined)(\s|$)/i.test(t)) return cleanNick(t.replace(/^(null|undefined)\s*/i, ''));
                    return t;
                }

                // Tombol dikunci dari sini, bukan dari HTML: tanpa JavaScript
                // form lama tetap bisa dikirim dan pengecekan jalan di halaman order.
                btn.disabled = true;

                function reset() {
                    seq++;
                    if (ctrl) { ctrl.abort(); ctrl = null; }
                    clearTimeout(timer);
                    clearTimeout(guardId);
                    done = { key: '', state: '', text: '' };
                    paint('idle', '', false);
                }

                function check(force) {
                    var p = pair();
                    var key = p.id + '|' + p.zone;
                    if (p.id.length < 3) { reset(); return; }
                    if (zoneEl && p.zone === '') {
                        // Game ber-Zone menunggu pilihan server, bukan memanggil API.
                        done = { key: '', state: '', text: '' };
                        paint('need', MSG.need, false);
                        return;
                    }

                    if (!force && done.key === key && done.state !== '') {
                        paint(done.state, done.text, done.state === 'valid' || done.state === 'skip');
                        return;
                    }

                    var my = ++seq;
                    clearTimeout(timer);
                    if (ctrl) ctrl.abort();
                    ctrl = new AbortController();
                    paint('loading', MSG.loading, false);

                    // Cek yang menggantung tidak boleh mengunci tombol selamanya.
                    var timed = false;
                    window.clearTimeout(guardId);
                    guardId = window.setTimeout(function () {
                        timed = true;
                        try { ctrl.abort(); } catch (e) {}
                    }, 12000);

                    var body = new URLSearchParams();
                    body.set('sku', sku);
                    body.set('target', p.id);
                    if (p.zone !== '') body.set('zone', p.zone);

                    function settle(state, message, allowSubmit) {
                        window.clearTimeout(guardId);
                        done = { key: key, state: state, text: message };
                        paint(state, message, allowSubmit);
                    }

                    fetch('topup-cek.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString(),
                        signal: ctrl.signal
                    }).then(function (r) {
                        return r.json();
                    }).then(function (j) {
                        if (my !== seq) return;
                        if (j.state === 'valid') {
                            var nick = cleanNick(j.name);
                            if (nick === '') { setManual(false); settle('invalid', MSG.invalid, false); return; }
                            setManual(false);
                            settle('valid', MSG.valid + nick, true);
                        } else if (j.state === 'invalid') {
                            setManual(false);
                            settle('invalid', MSG.invalid, false);
                        } else if (j.state === 'need') {
                            setManual(false);
                            paint('need', MSG.need, false);
                        } else if (j.state === 'busy') {
                            // Kuota habis: beri keterangan sibuk, tombol tetap terbuka.
                            // Game tanpa kolom Zone memakai kalimat yang lebih pendek.
                            var busyText = zoneEl ? MSG.busy : MSG.busySimple;
                            settle('busy', busyText, true);
                        } else if (j.state === 'error') {
                            // Modul cek tidak menjawab: pindah halus ke input manual.
                            settle('manual', '', true);
                            setManual(true);
                        } else {
                            // Cek ID tidak tersedia: jangan kunci pembeli.
                            settle('skip', '', true);
                        }
                    }).catch(function (err) {
                        if (my !== seq) return;
                        if (err && err.name === 'AbortError' && !timed) return;
                        settle('manual', '', true);
                        setManual(true);
                    });
                }

                function schedule(delay) {
                    done = { key: '', state: '', text: '' };
                    clearTimeout(timer);
                    timer = window.setTimeout(function () { check(false); }, delay);
                }

                // Spasi di awal/akhir dibuang saat mengetik maupun menempel.
                function trimField(el) {
                    if (!el || el.tagName === 'SELECT') return;
                    var v = el.value;
                    var t = v.replace(/^\s+/, '');
                    if (t !== v) el.value = t;
                }

                // Di akhir (blur atau tempel) spasi akhir juga dibuang.
                function trimBoth(el) {
                    if (!el || el.tagName === 'SELECT') return;
                    var v = el.value, t = v.replace(/^\s+|\s+$/g, '');
                    if (t !== v) el.value = t;
                }

                function watch(el) {
                    if (!el) return;
                    var kind = el.tagName === 'SELECT' ? 'change' : 'input';
                    if (kind === 'input') {
                        el.addEventListener('input', function () { trimField(el); });
                        el.addEventListener('paste', function () { window.setTimeout(function () { trimBoth(el); }, 0); });
                        el.addEventListener('blur', function () { trimBoth(el); }, true);
                    }
                    el.addEventListener(kind, function () {
                        // Kolom dikosongkan: status lama tidak boleh tertinggal.
                        if (el.value.trim() === '') { reset(); return; }
                        schedule(kind === 'change' ? 120 : DEBOUNCE);
                    });
                    if (kind === 'change') {
                        el.addEventListener('input', function () {
                            if (el.value.trim() === '') { reset(); return; }
                            schedule(DEBOUNCE);
                        });
                    }
                    if (kind !== 'change') {
                        el.addEventListener('paste', function () { schedule(60); });
                        el.addEventListener('blur', function () {
                            clearTimeout(timer);
                            check(false);
                        });
                    }
                }
                watch(idEl);
                watch(zoneEl);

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

                form.addEventListener('submit', function (ev) {
                    trimBoth(idEl);
                    if (zoneEl && zoneEl.tagName !== 'SELECT') trimBoth(zoneEl);
                    var p = pair();
                    if (manualMode || done.state === 'busy' || done.state === 'skip' || done.state === 'manual') return;
                    if (done.key === p.id + '|' + p.zone && done.state === 'valid') return;
                    ev.preventDefault();
                    check(true);
                });
            })();
            </script>
            <?php endif; ?>

            <script>
            (function () {
                var form = document.getElementById('orderForm');
                if (!form) return;
                var idEl = document.getElementById('target');
                var zoneEl = document.getElementById('zone');
                var btn = document.getElementById('payBtn');
                var memo = document.getElementById('idMemo');
                var memoList = document.getElementById('idMemoList');
                if (!idEl || !btn) return;
                var auto = form.getAttribute('data-idcheck') === '1';
                var key = 'arkprem.id.' + (form.getAttribute('data-brand') || '').toLowerCase().replace(/[^a-z0-9]+/g, '-');

                // Spasi di awal/akhir dibuang, termasuk dari hasil tempel.
                function trimField(el) {
                    if (!el || el.tagName === 'SELECT') return;
                    var v = el.value, t = v.replace(/^\s+/, '');
                    if (t !== v) el.value = t;
                }

                // Di akhir (blur atau tempel) spasi akhir juga dibuang.
                function trimBoth(el) {
                    if (!el || el.tagName === 'SELECT') return;
                    var v = el.value, t = v.replace(/^\s+|\s+$/g, '');
                    if (t !== v) el.value = t;
                }
                idEl.addEventListener('input', function () { trimField(idEl); });
                idEl.addEventListener('paste', function () { window.setTimeout(function () { trimBoth(idEl); }, 0); });
                idEl.addEventListener('blur', function () { trimBoth(idEl); });
                if (zoneEl && zoneEl.tagName !== 'SELECT') {
                    zoneEl.addEventListener('input', function () { trimField(zoneEl); });
                    zoneEl.addEventListener('paste', function () { window.setTimeout(function () { trimBoth(zoneEl); }, 0); });
                    zoneEl.addEventListener('blur', function () { trimBoth(zoneEl); });
                }

                // Game tanpa cek otomatis: tombol cukup menunggu ID terisi.
                function gateManual() {
                    btn.disabled = idEl.value.trim() === '' || (zoneEl && zoneEl.value.trim() === '');
                }
                if (!auto) {
                    gateManual();
                    idEl.addEventListener('input', gateManual);
                    if (zoneEl) zoneEl.addEventListener('input', gateManual);
                }

                function read() {
                    try {
                        var raw = JSON.parse(window.localStorage.getItem(key) || '[]');
                        return Array.isArray(raw) ? raw : [];
                    } catch (e) { return []; }
                }

                function write(list) {
                    try { window.localStorage.setItem(key, JSON.stringify(list.slice(0, 3))); } catch (e) {}
                }

                function remember() {
                    var id = idEl.value.trim();
                    if (id === '') return;
                    var zone = zoneEl ? zoneEl.value.trim() : '';
                    var list = read().filter(function (r) {
                        return r && (String(r.id) !== id || String(r.zone || '') !== zone);
                    });
                    list.unshift({ id: id, zone: zone });
                    write(list);
                }

                function fill(row) {
                    idEl.value = String(row.id || '');
                    if (zoneEl) zoneEl.value = String(row.zone || '');
                    idEl.dispatchEvent(new Event('input', { bubbles: true }));
                    if (zoneEl) zoneEl.dispatchEvent(new Event('input', { bubbles: true }));
                    idEl.focus();
                }

                function render() {
                    if (!memo || !memoList) return;
                    var list = read();
                    memoList.replaceChildren();
                    if (!list.length) { memo.hidden = true; return; }
                    list.forEach(function (row) {
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.className = 'id-memo-chip';
                        var label = String(row.id || '');
                        if (row.zone) label += ' (' + row.zone + ')';
                        b.textContent = label;
                        b.setAttribute('aria-label', 'Isi ulang ID ' + label);
                        b.addEventListener('click', function () { fill(row); });
                        memoList.appendChild(b);
                    });
                    memo.hidden = false;
                }

                form.addEventListener('submit', function (ev) {
                    if (ev.defaultPrevented) return;
                    remember();
                });

                render();
            })();
            </script>
        </section>

        <aside class="detail-side">
            <h2>Cara order</h2>
            <ol class="steps">
                <li>Isi ID akun game dengan benar.</li>
                <li>Bayar tagihan QRIS di halaman invoice.</li>
                <li>Pesanan diproses otomatis setelah pembayaran masuk.</li>
                <li>Hasil transaksi tampil di halaman invoice.</li>
            </ol>
            <a href="<?= htmlspecialchars($brandBack) ?>" class="btn btn-ghost btn-block" style="margin-top:16px">Paket lain</a>
        </aside>
    </div>

<?php elseif ($brand !== ''): ?>
    <?php
        $brandBack = 'topup.php?brand=' . urlencode($brand)
            . (count($regions) > 1 && $region_active !== '' ? '&region=' . urlencode($region_active) : '');
        // Angka di hero mengikuti region yang sedang aktif, bukan total semua region.
        $hero_count = (int)$brand_all_count;
        $hero_min = (float)$brand_min;
        if ($region_active !== '' && isset($regions[$region_active])) {
            $hero_count = (int)($regions[$region_active]['count'] ?? $hero_count);
            $activeMin = (float)($regions[$region_active]['min'] ?? 0);
            if ($activeMin > 0) $hero_min = $activeMin;
        }
    ?>
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <a href="topup.php">Top Up Game</a><em>/</em>
        <span><?= htmlspecialchars($brand) ?><?= $region_active !== '' ? ' Â· ' . htmlspecialchars($region_label_active) : '' ?></span>
    </nav>

    <section class="brand-hero" aria-labelledby="brandHeroTitle">
        <?php if ($cover !== ''): ?>
        <div class="brand-hero-ambient" style="background-image:url('<?= htmlspecialchars($cover) ?>')" aria-hidden="true"></div>
        <?php endif; ?>
        <div class="brand-hero-in">
            <?php if ($cover !== ''): ?>
            <div class="brand-hero-poster" data-no-media>
                <img src="<?= htmlspecialchars($cover) ?>" alt="Poster <?= htmlspecialchars($brand) ?>" width="110" height="145" fetchpriority="high" decoding="async">
            </div>
            <?php endif; ?>
            <div class="brand-hero-copy">
                <p class="eyebrow">Top up game</p>
                <h1 id="brandHeroTitle">Top Up <?= htmlspecialchars($brand) ?></h1>
                <p class="lead"><b><?= $hero_count ?></b> paket Â· mulai Rp <?= number_format($hero_min, 0, ',', '.') ?><?= $region_active !== '' ? ' Â· ' . htmlspecialchars(arb_region_label($region_active)) : '' ?>. Isi ID akun, bayar QRIS, pesanan diproses otomatis.</p>
                <div class="svc-hero-actions">
                    <a href="#paket" class="btn btn-primary btn-sm">Lihat paket</a>
                    <a href="topup.php" class="btn btn-ghost btn-sm">Ganti game</a>
                </div>
            </div>
        </div>
    </section>

    <section id="paket" aria-labelledby="paketTitle">
        <?php if (count($regions) > 1): ?>
        <div class="region-pills" id="regionPills" role="tablist" aria-label="Pilih region paket">
            <?php foreach ($regions as $rcode => $rinfo): ?>
            <button type="button" class="region-pill<?= $rcode === $region_active ? ' is-active' : '' ?>"
                    role="tab" aria-selected="<?= $rcode === $region_active ? 'true' : 'false' ?>"
                    data-region="<?= htmlspecialchars((string)$rcode) ?>">
                <img class="region-pill-flag" src="<?= htmlspecialchars(arb_region_flag((string)$rcode)) ?>" alt="" width="18" height="18" loading="eager" decoding="async">
                <?= htmlspecialchars(arb_region_label((string)$rcode)) ?>
                <span class="region-pill-count"><?= (int)($rinfo['count'] ?? 0) ?></span>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="toolbar">
            <label class="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
                <input id="q" type="search" placeholder="Cari paket, misal 86 diamond" aria-label="Cari paket" autocomplete="off">
            </label>
            <p class="count" id="count" aria-live="polite"><?= ($region_active !== '' && isset($regions[$region_active]) ? (int)$regions[$region_active]['count'] : (int)$brand_total) ?> paket</p>
        </div>

        <?php if ($brand_total === 0): ?>
        <p class="empty">Belum ada paket untuk region ini.</p>
        <a href="<?= htmlspecialchars($brandBack) ?>" class="btn btn-ghost" style="margin-top:14px">Lihat game ini</a>
        <?php else: ?>
        <h2 id="paketTitle" class="visually-hidden" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">Daftar paket</h2>
        <div class="grid-pack" id="packs">
            <?php foreach ($brand_rows as $p): ?>
            <?php
                $pr = arb_row_price($p, $price_col);
                $pRegion = arb_region_effective(arb_region_from_name((string)$p['name'], (string)$p['brand']), $regions);
                $pNote = arb_note_text($p['note'], $p['name']);
                $skuUrl = $brandBack . '&sku=' . urlencode((string)$p['ext_id']);
            ?>
            <article class="pack" data-name="<?= htmlspecialchars(mb_strtolower((string)$p['name'])) ?>" data-region="<?= htmlspecialchars($pRegion) ?>">
                <div>
                    <div class="pack-top">
                        <h3 class="pack-name"><?= htmlspecialchars((string)$p['name']) ?></h3>
                        <?php if ($pRegion !== 'UMUM'): ?>
                        <span class="tag"><?= htmlspecialchars(arb_region_label($pRegion)) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($pNote !== ''): ?><p class="pack-note"><?= htmlspecialchars($pNote) ?></p><?php endif; ?>
                </div>
                <div class="pack-foot">
                    <div class="price">Rp <?= number_format($pr, 0, ',', '.') ?><span><?= (int)$p['stock'] > 0 ? 'Stok ' . (int)$p['stock'] : 'Siap diproses' ?></span></div>
                    <a href="<?= htmlspecialchars($skuUrl) ?>" class="btn btn-primary btn-sm" aria-label="Beli <?= htmlspecialchars((string)$p['name']) ?>">Beli</a>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <p class="empty" id="empty" hidden>Tidak ada paket yang cocok. Coba kata lain.</p>
        <?php endif; ?>
    </section>

    <script>
    (function () {
        const input = document.getElementById('q');
        const packs = Array.prototype.slice.call(document.querySelectorAll('#packs .pack'));
        const count = document.getElementById('count');
        const empty = document.getElementById('empty');
        const pills = Array.prototype.slice.call(document.querySelectorAll('.region-pill'));
        let activeRegion = pills.length ? (pills.find(p => p.classList.contains('is-active')) || pills[0]).getAttribute('data-region') : '';

        function apply() {
            const q = input ? input.value.trim().toLowerCase() : '';
            let shown = 0;
            packs.forEach(function (el) {
                const inRegion = !activeRegion || el.getAttribute('data-region') === activeRegion;
                const hit = !q || el.getAttribute('data-name').indexOf(q) !== -1;
                const show = inRegion && hit;
                el.hidden = !show;
                if (show) shown++;
            });
            if (count) count.textContent = shown + ' paket' + (q ? ' cocok' : '');
            if (empty) empty.hidden = shown !== 0;
        }

        pills.forEach(function (pill) {
            pill.addEventListener('click', function () {
                activeRegion = pill.getAttribute('data-region');
                pills.forEach(function (p) {
                    const on = p === pill;
                    p.classList.toggle('is-active', on);
                    p.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                apply();
            });
        });
        if (input) input.addEventListener('input', apply);
        apply();
    })();
    </script>

<?php else: ?>
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Top Up Game</span></nav>

    <div class="page-head">
        <div>
            <h1>Top Up Game</h1>
            <p class="lede"><?= count($games) ?> game Â· <?= (int)$product_count ?> paket Â· diproses otomatis</p>
        </div>
    </div>

    <section class="svc">
        <?php if ($scene !== ''): ?>
        <div class="svc-art"><img src="<?= htmlspecialchars($scene) ?>" alt="" width="520" height="693" fetchpriority="high" decoding="async"></div>
        <?php endif; ?>
        <div class="svc-copy">
            <p class="eyebrow">Layanan utama</p>
            <h2>Diamond masuk, tanpa antri</h2>
            <p>Pilih game, isi ID, bayar QRIS. Pesanan diteruskan ke supplier otomatis begitu dana masuk.</p>
            <div class="svc-actions">
                <a href="#game" class="btn btn-primary">Pilih game</a>
                <a href="index.php" class="btn btn-ghost">Semua layanan</a>
            </div>
            <div class="svc-trust">
                <span><b>QRIS</b> semua bank</span>
                <span><b>24 jam</b> otomatis</span>
                <span><b>Status</b> real-time</span>
            </div>
        </div>
    </section>

    <?php if (empty($games)): ?>
    <div class="detail-main" style="max-width:560px">
        <h2>Katalog game belum tersedia</h2>
        <p class="lede">Admin perlu menjalankan sinkron produk dari panel Arbakti.</p>
    </div>
    <?php else: ?>
    <section id="game" aria-labelledby="gameTitle">
        <div class="section-head">
            <h2 id="gameTitle">Pilih game</h2>
            <p class="hint">Klik game ber-region untuk memilih server</p>
        </div>
        <div class="grid-games">
            <?php foreach ($games as $g): ?>
            <?php
                $gCover = arb_game_cover($g['brand']);
                $pickerJson = $g['picker'] ? htmlspecialchars(json_encode($g['picker'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') : '';
            ?>
            <a class="gcard" href="topup.php?brand=<?= urlencode($g['brand']) ?>"
               <?= $g['picker'] ? 'data-region-picker="' . $pickerJson . '"' : '' ?>
               aria-label="Top up <?= htmlspecialchars($g['brand']) ?><?= $g['picker'] ? ', pilih region dulu' : '' ?>">
                <div class="gcard-art" data-media-initial="<?= htmlspecialchars($g['brand']) ?>">
                    <?php if ($gCover !== ''): ?>
                    <img src="<?= htmlspecialchars($gCover) ?>" alt="Artwork <?= htmlspecialchars($g['brand']) ?>" width="520" height="736" loading="lazy" decoding="async">
                    <?php else: ?>
                    <span class="initial" aria-hidden="true"><?= htmlspecialchars(arb_initial($g['brand'])) ?></span>
                    <?php endif; ?>
                    <?php if (count($g['regions']) > 1): ?>
                    <span class="gcard-tag"><i aria-hidden="true"></i><?= count($g['regions']) ?> region</span>
                    <?php endif; ?>
                </div>
                <div class="gcard-body">
                    <h3 title="<?= htmlspecialchars($g['brand']) ?>"><?= htmlspecialchars($g['brand']) ?></h3>
                    <p><?= (int)$g['jumlah'] ?> paket</p>
                    <div class="gcard-price">Rp <?= number_format((float)$g['min'], 0, ',', '.') ?></div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <?php
        $pickers = 0;
        foreach ($games as $g) if ($g['picker'] !== null) $pickers++;
    ?>
    <?php if ($pickers > 0): ?>
    <dialog class="dialog" id="regionPicker" aria-labelledby="regionPickerTitle">
        <div class="dialog-head">
            <div style="min-width:0">
                <p>Pilih region</p>
                <h2 id="regionPickerTitle">Region</h2>
            </div>
            <button type="button" class="dialog-close" id="regionPickerClose" aria-label="Tutup pilihan region">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>
        <div class="dialog-body">
            <nav id="regionPickerList" aria-label="Daftar region"></nav>
        </div>
        <p class="dialog-foot">Pilih region yang sesuai server akun game. Setelah dipilih, hanya paket region itu yang tampil.</p>
    </dialog>
    <script>
    (function () {
        const dlg = document.getElementById('regionPicker');
        if (!dlg || typeof dlg.showModal !== 'function') return;
        const list = document.getElementById('regionPickerList');
        const title = document.getElementById('regionPickerTitle');
        const rupiah = new Intl.NumberFormat('id-ID');

        document.querySelectorAll('[data-region-picker]').forEach(function (card) {
            card.addEventListener('click', function (ev) {
                if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
                let data;
                try { data = JSON.parse(card.getAttribute('data-region-picker')); } catch (e) { return; }
                if (!data || !data.regions) return;
                ev.preventDefault();
                title.textContent = 'Top up ' + data.brand;
                list.replaceChildren();
                data.regions.forEach(function (r) {
                    const a = document.createElement('a');
                    a.className = 'region-row';
                    a.href = r.href;
                    const code = document.createElement('span');
                    code.className = 'region-code';
                    if (r.flag) {
                        const fl = document.createElement('img');
                        fl.className = 'region-flag';
                        fl.src = r.flag;
                        fl.alt = '';
                        fl.width = 18;
                        fl.height = 18;
                        fl.loading = 'eager';
                        code.appendChild(fl);
                    }
                    const text = document.createElement('span');
                    text.className = 'region-text';
                    const name = document.createElement('span');
                    name.className = 'region-name';
                    name.textContent = r.label;
                    const meta = document.createElement('span');
                    meta.className = 'region-meta';
                    meta.textContent = r.count + ' paket' + (r.min > 0 ? ' Â· mulai Rp ' + rupiah.format(r.min) : '');
                    text.appendChild(name);
                    text.appendChild(meta);
                    a.appendChild(code);
                    a.appendChild(text);
                    list.appendChild(a);
                });
                dlg.showModal();
            });
        });

        document.getElementById('regionPickerClose').addEventListener('click', function () { dlg.close(); });
        dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });
    })();
    </script>
    <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

</main>

<?php ark_render_manual_products('topup'); ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script src="<?= ark_asset('assets/js/media.js') ?>" defer></script>
</body>
</html>
