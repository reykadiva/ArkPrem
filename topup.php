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
arb_migrate();

$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = ark_reseller();

$brand = trim((string)($_GET['brand'] ?? ''));
$sku = trim((string)($_GET['sku'] ?? ''));
$region = strtoupper(trim((string)($_GET['region'] ?? '')));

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
        if ($note === '' || $note === '-' || $note === '—') return '';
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
        if ($region !== '' && !isset($regions[$region])) $region = '';
        $region_active = $region;
        if ($region_active !== '') $brand_rows = arb_region_filter($brand_rows, $region_active);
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
    <link href="assets/css/app.css" rel="stylesheet">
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
        $needZone = arb_idgame_enabled() ? arb_idgame_needs_zone((string)$detail['ext_id'], (string)$detail['brand'], (string)$detail['name']) : false;
        $detailRegion = arb_region_from_name((string)$detail['name'], (string)$detail['brand']);
        $detailNote = arb_note_text($detail['note'], $detail['name']);
        $brandBack = 'topup.php?brand=' . urlencode($brand) . ($region !== '' ? '&region=' . urlencode($region) : '');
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
                    <p class="detail-kicker"><?= htmlspecialchars($detail['brand']) ?><?php if ($detailRegion !== 'UMUM'): ?> · <?= htmlspecialchars(arb_region_label($detailRegion)) ?><?php endif; ?></p>
                    <h1><?= htmlspecialchars($detail['name']) ?></h1>
                </div>
            </div>

            <?php if ($detailNote !== ''): ?>
            <p class="detail-note">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                <span><?= htmlspecialchars($detailNote) ?></span>
            </p>
            <?php endif; ?>

            <form method="post" action="topup-order.php">
                <input type="hidden" name="sku" value="<?= htmlspecialchars($detail['ext_id']) ?>">
                <input type="hidden" name="brand" value="<?= htmlspecialchars($brand) ?>">
                <input type="hidden" name="region" value="<?= htmlspecialchars($region) ?>">

                <?php if (!empty($_GET['err'])): ?>
                <p class="alert" style="margin:0 0 16px"><?= htmlspecialchars((string)$_GET['err']) ?></p>
                <?php endif; ?>

                <div class="form-row">
                    <label class="field-label" for="target">Tujuan / ID akun game</label>
                    <input id="target" name="target" class="field" required minlength="3" maxlength="40" inputmode="numeric"
                           placeholder="<?= $needZone ? 'Contoh: 12345678 1234' : 'Contoh: 12345678' ?>"
                           value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    <p class="field-help"><?= $needZone ? 'Game ini memakai Zone ID. Tulis ID lalu Zone dipisah spasi, contoh 12345678 1234.' : 'Masukkan ID game sesuai petunjuk produk. Salah ID bukan tanggung jawab toko.' ?></p>
                </div>

                <div class="form-row">
                    <div class="total">
                        <div>
                            <p>Total bayar</p>
                            <div class="price">Rp <?= number_format($price, 0, ',', '.') ?></div>
                        </div>
                        <span class="tag"><?= $is_reseller ? 'Harga reseller' : 'Harga buyer' ?></span>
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

                <button type="submit" class="btn btn-primary">Lanjut ke pembayaran</button>
            </form>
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
    <?php $brandBack = 'topup.php?brand=' . urlencode($brand); ?>
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <a href="topup.php">Top Up Game</a><em>/</em>
        <span><?= htmlspecialchars($brand) ?><?= $region_active !== '' ? ' · ' . htmlspecialchars($region_label_active) : '' ?></span>
    </nav>

    <section class="game-hero">
        <div class="game-hero-art">
            <?php if ($cover !== ''): ?>
            <img src="<?= htmlspecialchars($cover) ?>" alt="Artwork <?= htmlspecialchars($brand) ?>" width="520" height="736" fetchpriority="high" decoding="async">
            <?php endif; ?>
        </div>
        <div>
            <p class="eyebrow">Top up game</p>
            <h1>Top Up <?= htmlspecialchars($brand) ?></h1>
            <div class="stats">
                <span class="stat"><b><?= (int)$brand_total ?></b> paket</span>
                <span class="stat">mulai <b>Rp <?= number_format($brand_min, 0, ',', '.') ?></b></span>
            </div>
            <p class="lead"><?= $region_active !== ''
                ? 'Paket ' . htmlspecialchars($region_label_active) . ' untuk ' . htmlspecialchars($brand) . '. Isi ID akun, bayar QRIS, pesanan diproses otomatis.'
                : 'Pilih paket, isi ID akun, lalu bayar QRIS. Pesanan diproses otomatis setelah dana masuk.' ?></p>
            <div class="game-actions">
                <a href="#paket" class="btn btn-primary">Lihat paket</a>
                <a href="topup.php" class="btn btn-ghost">Ganti game</a>
            </div>
        </div>
        <aside class="game-side">
            <p>Order dalam 3 langkah</p>
            <ol>
                <li><b>Isi ID</b>Pakai ID dan zone bila game meminta</li>
                <li><b>Bayar QRIS</b>Semua bank dan e-wallet</li>
                <li><b>Otomatis</b>Status berubah sendiri di invoice</li>
            </ol>
        </aside>
    </section>

    <section id="paket" aria-labelledby="paketTitle">
        <div class="toolbar">
            <label class="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
                <input id="q" type="search" placeholder="Cari paket, misal 86 diamond" aria-label="Cari paket" autocomplete="off">
            </label>
            <p class="count" id="count" aria-live="polite"><?= (int)$brand_total ?> paket</p>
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
                $pRegion = arb_region_from_name((string)$p['name'], (string)$p['brand']);
                $pNote = arb_note_text($p['note'], $p['name']);
                $skuUrl = $brandBack . '&sku=' . urlencode((string)$p['ext_id']) . ($region_active !== '' ? '&region=' . urlencode($region_active) : '');
            ?>
            <article class="pack" data-name="<?= htmlspecialchars(mb_strtolower((string)$p['name'])) ?>">
                <div>
                    <div class="pack-top">
                        <h3 class="pack-name"><?= htmlspecialchars((string)$p['name']) ?></h3>
                        <?php if ($region_active === '' && $pRegion !== 'UMUM'): ?>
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
        if (!input) return;
        input.addEventListener('input', function () {
            const q = input.value.trim().toLowerCase();
            let shown = 0;
            packs.forEach(function (el) {
                const hit = !q || el.getAttribute('data-name').indexOf(q) !== -1;
                el.hidden = !hit;
                if (hit) shown++;
            });
            if (count) count.textContent = shown + ' paket' + (q ? ' cocok' : '');
            if (empty) empty.hidden = shown !== 0;
        });
    })();
    </script>

<?php else: ?>
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Layanan</a><em>/</em><span>Top Up Game</span></nav>

    <div class="page-head">
        <div>
            <h1>Top Up Game</h1>
            <p class="lede"><?= count($games) ?> game · <?= (int)$product_count ?> paket · diproses otomatis</p>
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
                <div class="gcard-art">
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
                    code.textContent = r.code;
                    const text = document.createElement('span');
                    text.className = 'region-text';
                    const name = document.createElement('span');
                    name.className = 'region-name';
                    name.textContent = r.label;
                    const meta = document.createElement('span');
                    meta.className = 'region-meta';
                    meta.textContent = r.count + ' paket' + (r.min > 0 ? ' · mulai Rp ' + rupiah.format(r.min) : '');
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

<footer class="wrap foot">
    <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?></span>
    <nav aria-label="Tautan kaki">
        <a href="index.php">Layanan</a>
        <a href="topup.php">Top Up Game</a>
        <a href="appspremium.php">Apps Premium</a>
        <a href="botwa.php">Bot WA</a>
    </nav>
</footer>

</body>
</html>
