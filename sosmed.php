<?php
/**
 * ====================================================================
 * ArkPrem - SOSMED BOOSTER - katalog Arbakti
 * ====================================================================
 * Katalog dibaca dari tabel arbakti_products supaya halaman tetap
 * ringan meski supplier mengirim puluhan ribu layanan.
 * Harga Arbakti dihitung per 1000 unit.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
require __DIR__ . '/includes/layout.php';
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

$platforms = [];
$total = 0;
$rows = [];
$service = null;
$platformInfo = null;

if ($ready) {
    $q = mysqli_query($conn, "SELECT brand, COUNT(*) jumlah, MIN($price_col) min_price
                              FROM arbakti_products WHERE source='sosmed' AND status=1 AND brand<>''
                              GROUP BY brand ORDER BY jumlah DESC, brand ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $platforms[] = $r;

    if ($serviceId > 0) {
        $service = arb_sosmed_pick($serviceId);
    } else {
        $where = ["source='sosmed'", "status=1"];
        if ($plat !== '') $where[] = "brand='" . mysqli_real_escape_string($conn, $plat) . "'";
        if ($search !== '') $where[] = "name LIKE '%" . mysqli_real_escape_string($conn, $search) . "%'";
        $w = implode(' AND ', $where);
        $qc = mysqli_query($conn, "SELECT COUNT(*) c FROM arbakti_products WHERE $w");
        if ($qc) $total = (int)(mysqli_fetch_assoc($qc)['c'] ?? 0);
        $offset = ($page - 1) * $per;
        $qr = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE $w ORDER BY price_modal ASC, name ASC LIMIT $offset, $per");
        if ($qr) while ($r = mysqli_fetch_assoc($qr)) $rows[] = $r;
        if ($plat !== '') {
            foreach ($platforms as $pf) { if ($pf['brand'] === $plat) $platformInfo = $pf; }
        }
    }
}

$sellOf = function (array $row) use ($price_col) {
    $sell = (float)($row[$price_col] ?? 0);
    return $sell > 0 ? $sell : (float)($row['price_buyer'] ?? 0);
};
$pages = max(1, (int)ceil($total / $per));
$err = trim((string)($_GET['err'] ?? ''));
$page_title = $service ? (string)$service['name'] : ($platformInfo ? (string)$platformInfo['brand'] : 'Sosmed Booster');

echo ark_page_head($page_title, 'Jasa suntik sosmed otomatis di ' . $web_name . ': follower, likes, dan views diproses setelah pembayaran.', $web_name);
?>

<main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10">

    <nav class="text-[11.5px] font-bold text-[#9A9AA3] mb-3" aria-label="Breadcrumb">
        <a href="index.php" class="hover:text-white">Layanan</a>
        <span class="mx-1.5">/</span>
        <?php if ($service || $platformInfo): ?>
        <a href="sosmed.php" class="hover:text-white">Sosmed Booster</a>
        <span class="mx-1.5">/</span>
        <span class="text-[#C7C7CE]"><?= htmlspecialchars($service ? $service['name'] : $platformInfo['brand']) ?></span>
        <?php else: ?>
        <span class="text-[#C7C7CE]">Sosmed Booster</span>
        <?php endif; ?>
    </nav>

    <?php if (!$ready): ?>
    <div class="card p-6 max-w-xl">
        <h1 class="text-lg font-extrabold mb-1">Sosmed booster belum tersambung</h1>
        <p class="text-[13px] text-[#A1A1AA] leading-relaxed">Admin belum mengaktifkan supplier. Coba lagi nanti.</p>
        <a href="index.php" class="btn btn-ghost mt-4">Kembali ke layanan</a>
    </div>
    <?php elseif ($err !== ''): ?>
    <div class="rounded-xl px-4 py-3 text-[12.5px] font-semibold bg-red-500/10 border border-red-500/30 text-red-200 mb-4"><?= htmlspecialchars($err) ?></div>
    <?php endif; ?>

    <?php if ($ready && $service): ?>
    <?php
    $sellPer1000 = $sellOf($service);
    $min = max(1, (int)($service['min_qty'] ?? 1));
    $max = max(0, (int)($service['max_qty'] ?? 0));
    ?>
    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px] items-start">
        <section class="card p-5 sm:p-6">
            <div class="flex items-center gap-3 mb-4">
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(ark_initial($service['name'])) ?></div>
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-[#9A9AA3]"><?= htmlspecialchars($service['brand'] !== '' ? $service['brand'] : 'Sosmed') ?></p>
                    <h1 class="text-lg sm:text-xl font-extrabold leading-tight"><?= htmlspecialchars($service['name']) ?></h1>
                </div>
            </div>

            <p class="text-[12px] text-[#A1A1AA] leading-relaxed mb-4">
                Harga Rp <?= number_format($sellPer1000, 0, ',', '.') ?> per 1.000 unit.
                <?php if ($min > 1 || $max > 0): ?>
                Batas pesanan <?= $min ?><?= $max > 0 ? ' sampai ' . $max : '' ?> unit.
                <?php endif; ?>
            </p>

            <form method="post" action="sosmed-order.php" class="space-y-4">
                <input type="hidden" name="product_id" value="<?= (int)$service['id'] ?>">
                <div>
                    <label class="block text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1.5" for="target">Target</label>
                    <input id="target" name="target" class="field" required maxlength="180" placeholder="Link postingan, username, atau URL profil" value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    <p class="text-[11.5px] text-[#8B8B93] mt-1.5">Pastikan akun tidak dikunci. Pesanan gagal karena akun privat tidak bisa dikembalikan.</p>
                </div>
                <div>
                    <label class="block text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1.5" for="qty">Jumlah unit</label>
                    <input id="qty" name="qty" type="number" class="field" required min="<?= $min ?>" <?= $max > 0 ? 'max="' . $max . '"' : '' ?> value="<?= $min ?>" inputmode="numeric">
                </div>
                <button type="submit" class="btn btn-primary w-full sm:w-auto">Lanjut ke pembayaran <i class="fa-solid fa-arrow-right text-xs"></i></button>
            </form>
        </section>

        <aside class="card p-5">
            <h2 class="text-[12px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-3">Cara order</h2>
            <ol class="space-y-2.5 text-[12.5px] text-[#C7C7CE] leading-relaxed list-decimal list-inside">
                <li>Tempel link atau username target.</li>
                <li>Tentukan jumlah sesuai batas layanan.</li>
                <li>Bayar lewat QRIS di halaman invoice.</li>
                <li>Pesanan masuk otomatis, progres tampil di invoice.</li>
            </ol>
            <a href="sosmed.php" class="btn btn-ghost w-full mt-4"><i class="fa-solid fa-arrow-left text-[11px]"></i> Layanan lain</a>
        </aside>
    </div>

    <?php elseif ($ready): ?>
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight"><?= $platformInfo ? htmlspecialchars($platformInfo['brand']) : 'Sosmed Booster' ?></h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= $total ?> layanan · <?= count($platforms) ?> platform · harga per 1.000 unit</p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]"></i> Otomatis</span>
    </div>

    <form method="get" action="sosmed.php" class="flex gap-2 mb-4">
        <?php if ($plat !== ''): ?><input type="hidden" name="p" value="<?= htmlspecialchars($plat) ?>"><?php endif; ?>
        <label for="q" class="sr-only">Cari layanan sosmed</label>
        <input id="q" name="q" class="field" placeholder="Cari layanan, cth: followers" value="<?= htmlspecialchars($search) ?>">
        <button type="submit" class="btn btn-ghost shrink-0"><i class="fa-solid fa-magnifying-glass text-[11px]"></i> Cari</button>
        <?php if ($search !== '' || $plat !== ''): ?>
        <a href="sosmed.php" class="btn btn-ghost shrink-0" aria-label="Reset"><i class="fa-solid fa-xmark text-[11px]"></i></a>
        <?php endif; ?>
    </form>

    <?php if (!$service && $search === '' && $plat === ''): ?>
    <div class="flex flex-wrap gap-2 mb-5">
        <?php foreach (array_slice($platforms, 0, 14) as $pf): ?>
        <a href="sosmed.php?p=<?= urlencode($pf['brand']) ?>" class="chip chip-mute hover:border-[#0E9594] transition-colors"><?= htmlspecialchars($pf['brand']) ?> · <?= (int)$pf['jumlah'] ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($rows)): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Belum ada layanan yang cocok.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1">Coba kata kunci lain, atau minta admin menjalankan sinkron katalog.</p>
        <a href="sosmed.php" class="btn btn-ghost mt-4">Lihat semua</a>
    </div>
    <?php else: ?>
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <?php foreach ($rows as $item): ?>
        <a href="sosmed.php?service=<?= (int)$item['id'] ?>" class="card p-3.5 hover:border-[#0E9594] transition-colors flex flex-col gap-2">
            <p class="text-[12.5px] font-bold leading-snug"><?= htmlspecialchars($item['name']) ?></p>
            <p class="text-[11px] text-[#8B8B93]"><?= htmlspecialchars($item['brand']) ?> · min <?= max(1, (int)$item['min_qty']) ?><?= (int)$item['max_qty'] > 0 ? ' · maks ' . (int)$item['max_qty'] : '' ?></p>
            <p class="money text-[12.5px] font-extrabold mt-auto">Rp <?= number_format($sellOf($item), 0, ',', '.') ?> <span class="text-[10.5px] font-bold text-[#8B8B93]">/ 1.000</span></p>
        </a>
        <?php endforeach; ?>
    </section>

    <?php if ($pages > 1): ?>
    <nav class="flex items-center justify-center gap-2 mt-6" aria-label="Halaman layanan">
        <?php
        $base = 'sosmed.php?';
        if ($plat !== '') $base .= 'p=' . urlencode($plat) . '&';
        if ($search !== '') $base .= 'q=' . urlencode($search) . '&';
        ?>
        <?php if ($page > 1): ?>
        <a href="<?= htmlspecialchars($base) ?>page=<?= $page - 1 ?>" class="btn btn-ghost px-3" aria-label="Sebelumnya"><i class="fa-solid fa-chevron-left text-[11px]"></i></a>
        <?php endif; ?>
        <span class="text-[12px] font-bold text-[#C7C7CE]">Halaman <?= $page ?> / <?= $pages ?></span>
        <?php if ($page < $pages): ?>
        <a href="<?= htmlspecialchars($base) ?>page=<?= $page + 1 ?>" class="btn btn-ghost px-3" aria-label="Berikutnya"><i class="fa-solid fa-chevron-right text-[11px]"></i></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>

</main>

<?= ark_page_foot($web_name) ?>
