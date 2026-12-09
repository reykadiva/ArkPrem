<?php
/**
 * ====================================================================
 * ArkPrem - SOSMED BOOSTER - katalog Arbakti
 * ====================================================================
 * Harga Arbakti dihitung per 1000 unit. Halaman ini menampilkan harga
 * per 1000 lalu menghitung total sesuai jumlah pesanan.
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

$serviceId = (int)($_GET['service'] ?? 0);
$list = $ready ? arb_sosmed_services() : ['ok' => true, 'error' => '', 'items' => []];
$service = null;
$platforms = [];
foreach ($list['items'] as $item) {
    if ($serviceId > 0 && (int)$item['id'] === $serviceId) $service = $item;
    $key = $item['platform'] !== '' ? $item['platform'] : 'Lainnya';
    $platforms[$key][] = $item;
}
ksort($platforms);

$err = trim((string)($_GET['err'] ?? ''));
$page_title = $service ? $service['name'] : 'Sosmed Booster';
$sellPer1000 = $service ? arb_price_for((float)$service['price']) : 0;

echo ark_page_head($page_title, 'Jasa suntik sosmed otomatis di ' . $web_name . ': follower, likes, dan views diproses setelah pembayaran.', $web_name);
?>

<main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10">

    <nav class="text-[11.5px] font-bold text-[#9A9AA3] mb-3" aria-label="Breadcrumb">
        <a href="index.php" class="hover:text-white">Layanan</a>
        <span class="mx-1.5">/</span>
        <?php if ($service): ?>
        <a href="sosmed.php" class="hover:text-white">Sosmed Booster</a>
        <span class="mx-1.5">/</span>
        <span class="text-[#C7C7CE]"><?= htmlspecialchars($service['name']) ?></span>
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
    <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px] items-start">
        <section class="card p-5 sm:p-6">
            <div class="flex items-center gap-3 mb-4">
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(ark_initial($service['name'])) ?></div>
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-widest text-[#9A9AA3]"><?= htmlspecialchars($service['platform'] !== '' ? $service['platform'] : 'Sosmed') ?></p>
                    <h1 class="text-lg sm:text-xl font-extrabold leading-tight"><?= htmlspecialchars($service['name']) ?></h1>
                </div>
            </div>

            <p class="text-[12px] text-[#A1A1AA] leading-relaxed mb-4">
                Harga Rp <?= number_format($sellPer1000, 0, ',', '.') ?> per 1.000 unit.
                <?php if ($service['min'] > 1 || $service['max'] > 0): ?>
                Batas pesanan <?= (int)$service['min'] ?><?= $service['max'] > 0 ? ' sampai ' . (int)$service['max'] : '' ?> unit.
                <?php endif; ?>
            </p>

            <form method="post" action="sosmed-order.php" class="space-y-4">
                <input type="hidden" name="service_id" value="<?= (int)$service['id'] ?>">
                <input type="hidden" name="service_name" value="<?= htmlspecialchars($service['name']) ?>">
                <div>
                    <label class="block text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1.5" for="target">Target</label>
                    <input id="target" name="target" class="field" required maxlength="180" placeholder="Link postingan, username, atau URL profil" value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    <p class="text-[11.5px] text-[#8B8B93] mt-1.5">Pastikan akun tidak dikunci. Pesanan yang gagal karena akun privat tidak bisa dikembalikan.</p>
                </div>
                <div>
                    <label class="block text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1.5" for="qty">Jumlah</label>
                    <input id="qty" name="qty" type="number" class="field" required min="<?= max(1, (int)$service['min']) ?>" <?= $service['max'] > 0 ? 'max="' . (int)$service['max'] . '"' : '' ?> value="<?= max(1, (int)$service['min']) ?>" inputmode="numeric">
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
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">Sosmed Booster</h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($list['items']) ?> layanan · harga per 1.000 unit</p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]"></i> Otomatis</span>
    </div>

    <?php if (empty($list['items'])): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Katalog sosmed belum tersedia.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= htmlspecialchars((string)($list['error'] ?? 'Admin perlu menyinkronkan katalog dari panel Arbakti.')) ?></p>
    </div>
    <?php else: ?>
    <div class="space-y-6">
        <?php foreach ($platforms as $platform => $items): ?>
        <section>
            <h2 class="text-[11px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-2.5"><?= htmlspecialchars($platform) ?></h2>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <?php foreach ($items as $item): ?>
                <?php $sell = arb_price_for((float)$item['price']); ?>
                <a href="sosmed.php?service=<?= (int)$item['id'] ?>" class="card p-3.5 hover:border-[#0E9594] transition-colors flex flex-col gap-2">
                    <p class="text-[12.5px] font-bold leading-snug"><?= htmlspecialchars($item['name']) ?></p>
                    <p class="text-[11px] text-[#8B8B93]">min <?= (int)$item['min'] ?><?= $item['max'] > 0 ? ' · maks ' . (int)$item['max'] : '' ?></p>
                    <p class="money text-[12.5px] font-extrabold mt-auto">Rp <?= number_format($sell, 0, ',', '.') ?> <span class="text-[10.5px] font-bold text-[#8B8B93]">/ 1.000</span></p>
                </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

</main>

<?= ark_page_foot($web_name) ?>
