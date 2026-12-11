<?php
/**
 * ====================================================================
 * ArkPrem - SOSMED BOOSTER
 * ====================================================================
 * Hanya platform yang ada di arb_sosmed_platform_list() yang tampil.
 * Harga Arbakti dihitung per 1.000 unit.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

$ready = arb_ready();
$role = ark_role();
$is_reseller = $role === 'reseller';
$web_name = ark_setting('web_name', 'ArkPrem');
$price_col = $is_reseller ? 'price_reseller' : 'price_buyer';

$serviceId = (int)($_GET['service'] ?? 0);
$plat = trim((string)($_GET['p'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 24;

$sellOf = function (array $row) use ($price_col) {
    $sell = (float)($row[$price_col] ?? 0);
    return $sell > 0 ? $sell : (float)($row['price_buyer'] ?? 0);
};

$platforms = [];
$labelsByPlatform = [];
if ($ready) {
    $q = mysqli_query($conn, "SELECT brand, COUNT(*) jumlah, MIN($price_col) min_price
                              FROM arbakti_products WHERE source='sosmed' AND status=1 AND brand<>''
                              GROUP BY brand");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $canon = arb_sosmed_allowed((string)$r['brand']);
            if ($canon === '') continue;
            $labelsByPlatform[$canon][] = (string)$r['brand'];
            if (!isset($platforms[$canon])) $platforms[$canon] = ['jumlah' => 0];
            $platforms[$canon]['jumlah'] += (int)$r['jumlah'];
        }
    }
}

$service = null;
if ($serviceId > 0) {
    $service = arb_sosmed_pick($serviceId);
    if ($service) $plat = arb_sosmed_allowed((string)$service['brand']);
}
if ($plat !== '' && !isset($platforms[$plat])) $plat = '';

$rows = [];
$total = 0;
if ($ready && !$service && $plat !== '') {
    $labels = $labelsByPlatform[$plat] ?? [];
    if (empty($labels)) $labels = [$plat];
    $set = [];
    foreach ($labels as $lb) $set[] = "'" . mysqli_real_escape_string($conn, $lb) . "'";
    $where = ["source='sosmed'", "status=1", "brand IN (" . implode(',', $set) . ")"];
    if ($search !== '') $where[] = "name LIKE '%" . mysqli_real_escape_string($conn, $search) . "%'";
    $w = implode(' AND ', $where);
    $qc = mysqli_query($conn, "SELECT COUNT(*) c FROM arbakti_products WHERE $w");
    if ($qc) $total = (int)(mysqli_fetch_assoc($qc)['c'] ?? 0);
    $offset = ($page - 1) * $per;
    $qr = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE $w ORDER BY price_modal ASC, name ASC LIMIT $offset, $per");
    if ($qr) while ($r = mysqli_fetch_assoc($qr)) $rows[] = $r;
}
$pages = max(1, (int)ceil($total / $per));
$err = trim((string)($_GET['err'] ?? ''));
$page_title = $service ? (string)$service['name'] : ($plat !== '' ? $plat : 'Sosmed Booster');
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
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="index.php">Layanan</a><em>/</em>
        <?php if ($service || $plat !== ''): ?>
        <a href="sosmed.php">Sosmed Booster</a><em>/</em>
        <span><?= htmlspecialchars($service ? (arb_sosmed_allowed((string)$service['brand']) ?: (string)$service['brand']) : $plat) ?></span>
        <?php else: ?>
        <span>Sosmed Booster</span>
        <?php endif; ?>
    </nav>

    <?php if (!$ready): ?>
    <div class="detail-main" style="max-width:560px">
        <h1 style="font-size:22px">Sosmed booster belum tersambung</h1>
        <p class="lede">Admin belum mengaktifkan supplier. Coba lagi nanti.</p>
        <a href="index.php" class="btn btn-ghost" style="margin-top:16px">Kembali ke layanan</a>
    </div>

    <?php elseif ($err !== ''): ?>
    <p class="alert" style="margin:0 0 16px"><?= htmlspecialchars($err) ?></p>
    <?php endif; ?>

    <?php if ($ready && $service): ?>
    <?php
        $sellPer1000 = $sellOf($service);
        $min = max(1, (int)($service['min_qty'] ?? 1));
        $max = max(0, (int)($service['max_qty'] ?? 0));
        $canon = arb_sosmed_allowed((string)$service['brand']);
        $note = trim((string)$service['note']);
    ?>
    <div class="detail">
        <section class="detail-main">
            <div class="detail-head">
                <div>
                    <p class="detail-kicker"><?= htmlspecialchars($canon !== '' ? $canon : 'Sosmed') ?></p>
                    <h1><?= htmlspecialchars($service['name']) ?></h1>
                </div>
            </div>

            <p class="detail-note" style="display:block">
                Harga Rp <?= number_format($sellPer1000, 0, ',', '.') ?> per 1.000 unit.
                <?php if ($min > 1 || $max > 0): ?>Batas pesanan <?= $min ?><?= $max > 0 ? ' sampai ' . $max : '' ?> unit.<?php endif; ?>
            </p>

            <form method="post" action="sosmed-order.php">
                <input type="hidden" name="product_id" value="<?= (int)$service['id'] ?>">

                <div class="form-row">
                    <label class="field-label" for="target">Target</label>
                    <input id="target" name="target" class="field" required maxlength="180" placeholder="Link postingan, username, atau URL profil" value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    <p class="field-help">Pastikan akun tidak dikunci. Pesanan gagal karena akun privat tidak bisa dikembalikan.</p>
                </div>

                <div class="form-row">
                    <label class="field-label" for="qty">Jumlah unit</label>
                    <input id="qty" name="qty" type="number" class="field" required min="<?= $min ?>" <?= $max > 0 ? 'max="' . $max . '"' : '' ?> value="<?= $min ?>" inputmode="numeric">
                </div>

                <div class="form-row">
                    <div class="pay">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h3v3h-3zM20 14v2M14 20h2M19 19h1"/></svg>
                        <div><b>QRIS</b><span>Semua bank dan e-wallet. Kode bayar muncul di invoice.</span></div>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary">Lanjut ke pembayaran</button>
            </form>
        </section>

        <aside class="detail-side">
            <h2>Cara order</h2>
            <ol class="steps">
                <li>Tempel link atau username target.</li>
                <li>Tentukan jumlah sesuai batas layanan.</li>
                <li>Bayar lewat QRIS di halaman invoice.</li>
                <li>Progres pesanan tampil di invoice.</li>
            </ol>
            <a href="sosmed.php?p=<?= urlencode($canon) ?>" class="btn btn-ghost btn-block" style="margin-top:16px">Layanan lain</a>
        </aside>
    </div>

    <?php elseif ($ready && $plat === ''): ?>
    <div class="page-head">
        <div>
            <h1>Sosmed Booster</h1>
            <p class="lede"><?= count($platforms) ?> platform · harga per 1.000 unit · diproses otomatis</p>
        </div>
    </div>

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
            <div class="plat-art">
                <?php if ($img !== ''): ?>
                <img src="<?= htmlspecialchars($img) ?>" alt="<?= htmlspecialchars($canon) ?>" width="300" height="300" loading="lazy" decoding="async">
                <?php endif; ?>
            </div>
            <div class="plat-name"><?= htmlspecialchars($canon) ?></div>
            <div class="plat-meta"><?= (int)$platforms[$canon]['jumlah'] ?> layanan</div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php elseif ($ready): ?>
    <div class="page-head">
        <div>
            <h1><?= htmlspecialchars($plat) ?></h1>
            <p class="lede"><?= (int)$total ?> layanan · harga per 1.000 unit</p>
        </div>
    </div>

    <div class="toolbar">
        <form method="get" action="sosmed.php" class="search" role="search">
            <input type="hidden" name="p" value="<?= htmlspecialchars($plat) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
            <input id="q" name="q" type="search" placeholder="Cari layanan, misal followers" value="<?= htmlspecialchars($search) ?>" aria-label="Cari layanan sosmed">
        </form>
        <p class="count"><?= (int)$total ?> layanan</p>
    </div>

    <?php if (empty($rows)): ?>
    <p class="empty">Belum ada layanan yang cocok. Coba kata kunci lain.</p>
    <a href="sosmed.php?p=<?= urlencode($plat) ?>" class="btn btn-ghost" style="margin-top:14px">Lihat semua layanan <?= htmlspecialchars($plat) ?></a>
    <?php else: ?>
    <div class="grid-pack">
        <?php foreach ($rows as $item): ?>
        <a class="pack" href="sosmed.php?service=<?= (int)$item['id'] ?>">
            <div>
                <div class="pack-top">
                    <h3 class="pack-name"><?= htmlspecialchars($item['name']) ?></h3>
                    <?php if ((int)$item['max_qty'] > 0): ?><span class="tag">maks <?= (int)$item['max_qty'] ?></span><?php endif; ?>
                </div>
                <?php if (trim((string)$item['note']) !== ''): ?><p class="pack-note"><?= htmlspecialchars(mb_substr(trim((string)$item['note']), 0, 120)) ?></p><?php endif; ?>
            </div>
            <div class="pack-foot">
                <div class="price">Rp <?= number_format($sellOf($item), 0, ',', '.') ?><span>per 1.000 · min <?= max(1, (int)$item['min_qty']) ?></span></div>
                <span class="btn btn-ghost btn-sm">Pilih</span>
            </div>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
    <?php
        $base = 'sosmed.php?p=' . urlencode($plat) . ($search !== '' ? '&q=' . urlencode($search) : '') . '&';
    ?>
    <nav class="pager" aria-label="Halaman layanan">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($base) ?>page=<?= $page - 1 ?>">Sebelumnya</a><?php endif; ?>
        <span>Halaman <?= $page ?> / <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($base) ?>page=<?= $page + 1 ?>">Berikutnya</a><?php endif; ?>
    </nav>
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
