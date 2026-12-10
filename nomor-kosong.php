<?php
/**
 * ====================================================================
 * ArkPrem - NOMOR KOSONG (OTP) - katalog Arbakti
 * ====================================================================
 * Alur: pilih layanan -> pilih negara -> pilih operator -> bayar.
 * Kode OTP masuk lewat webhook dan tampil di halaman invoice.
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
$numberId = (int)($_GET['number'] ?? 0);

$services = ['ok' => true, 'error' => '', 'items' => []];
$countries = ['ok' => true, 'error' => '', 'items' => []];
$operators = ['ok' => true, 'error' => '', 'items' => []];
$service = null;

if ($ready) {
    $services = arb_otp_services();
    foreach ($services['items'] as $item) {
        if ($serviceId > 0 && (int)$item['id'] === $serviceId) $service = $item;
    }
    if ($service) $countries = arb_otp_countries($serviceId);
    if ($service && $numberId > 0) $operators = arb_otp_operators($serviceId, $numberId);
}

$sell = function ($modal) { return arb_price_for((float)$modal); };
$err = trim((string)($_GET['err'] ?? ''));
$page_title = $service ? $service['name'] : 'Nomor Kosong';

echo ark_page_head($page_title, 'Sewa nomor kosong untuk verifikasi OTP di ' . $web_name . '. Pilih layanan, negara, dan operator, kode dikirim otomatis.', $web_name);
?>

<main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 sm:py-10">

    <nav class="text-[11.5px] font-bold text-[#9A9AA3] mb-3" aria-label="Breadcrumb">
        <a href="index.php" class="hover:text-white">Layanan</a>
        <span class="mx-1.5">/</span>
        <?php if ($service): ?>
        <a href="nomor-kosong.php" class="hover:text-white">Nomor Kosong</a>
        <span class="mx-1.5">/</span>
        <span class="text-[#C7C7CE]"><?= htmlspecialchars($service['name']) ?></span>
        <?php else: ?>
        <span class="text-[#C7C7CE]">Nomor Kosong</span>
        <?php endif; ?>
    </nav>

    <?php if (!$ready): ?>
    <div class="card p-6 max-w-xl">
        <h1 class="text-lg font-extrabold mb-1">Nomor kosong belum tersambung</h1>
        <p class="text-[13px] text-[#A1A1AA] leading-relaxed">Admin belum mengaktifkan supplier. Coba lagi nanti atau hubungi admin.</p>
        <a href="index.php" class="btn btn-ghost mt-4">Kembali ke layanan</a>
    </div>
    <?php elseif ($err !== ''): ?>
    <div class="rounded-xl px-4 py-3 text-[12.5px] font-semibold bg-red-500/10 border border-red-500/30 text-red-200 mb-4"><?= htmlspecialchars($err) ?></div>
    <?php endif; ?>

    <?php if ($ready && $service && $numberId > 0): ?>
    <!-- PILIH OPERATOR -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight leading-tight"><?= htmlspecialchars($service['name']) ?></h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($operators['items']) ?> operator tersedia · harga <?= $is_reseller ? 'reseller' : 'buyer' ?></p>
        </div>
        <a href="nomor-kosong.php?service=<?= (int)$serviceId ?>" class="btn btn-ghost shrink-0"><i class="fa-solid fa-arrow-left text-[11px]"></i> Ganti negara</a>
    </div>

    <?php if (empty($operators['items'])): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Belum ada operator untuk negara ini.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= htmlspecialchars((string)($operators['error'] ?? '')) ?></p>
    </div>
    <?php else: ?>
    <section class="grid gap-3 sm:grid-cols-2">
        <?php foreach ($operators['items'] as $op): ?>
        <?php $price = $sell($op['price']); ?>
        <form method="post" action="nomor-kosong-order.php" class="card p-4 flex flex-col gap-3">
            <input type="hidden" name="service_id" value="<?= (int)$serviceId ?>">
            <input type="hidden" name="number_id" value="<?= (int)$numberId ?>">
            <input type="hidden" name="provider_id" value="<?= htmlspecialchars((string)$op['provider_id']) ?>">
            <input type="hidden" name="operator_id" value="<?= (int)$op['operator_id'] ?>">
            <input type="hidden" name="service_name" value="<?= htmlspecialchars($service['name']) ?>">
            <input type="hidden" name="operator_name" value="<?= htmlspecialchars($op['name']) ?>">
            <div>
                <p class="text-[13px] font-bold leading-snug"><?= htmlspecialchars($op['name']) ?></p>
                <p class="text-[11.5px] text-[#8B8B93] mt-1"><?= (int)$op['stock'] > 0 ? 'Stok ' . (int)$op['stock'] . ' nomor' : 'Siap dipesan' ?></p>
            </div>
            <div class="mt-auto">
                <label class="block text-[10.5px] font-extrabold uppercase tracking-widest text-[#9A9AA3] mb-1" for="wa<?= (int)$op['operator_id'] ?>">Nomor WhatsApp kamu</label>
                <input id="wa<?= (int)$op['operator_id'] ?>" name="wa" class="field mb-3" required inputmode="numeric" pattern="[0-9+ ]{8,20}" placeholder="08xxxxxxxxxx" value="<?= htmlspecialchars((string)($_COOKIE['ark_wa'] ?? '')) ?>">
                <div class="flex items-center justify-between gap-3">
                    <p class="money text-[15px] font-extrabold"><?= $price > 0 ? 'Rp ' . number_format($price, 0, ',', '.') : 'Harga menyusul' ?></p>
                    <button type="submit" class="btn btn-primary px-4">Sewa nomor</button>
                </div>
            </div>
        </form>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php elseif ($ready && $service): ?>
    <!-- PILIH NEGARA -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight leading-tight"><?= htmlspecialchars($service['name']) ?></h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1">Pilih negara nomor · <?= count($countries['items']) ?> pilihan</p>
        </div>
        <a href="nomor-kosong.php" class="btn btn-ghost shrink-0"><i class="fa-solid fa-arrow-left text-[11px]"></i> Semua layanan</a>
    </div>

    <?php if (empty($countries['items'])): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Negara belum terbaca.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= htmlspecialchars((string)($countries['error'] ?? '')) ?></p>
    </div>
    <?php else: ?>
    <section class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
        <?php foreach ($countries['items'] as $ct): ?>
        <a href="nomor-kosong.php?service=<?= (int)$serviceId ?>&amp;number=<?= (int)$ct['id'] ?>" class="card p-3.5 hover:border-[#0E9594] transition-colors">
            <p class="text-[12.5px] font-bold truncate" title="<?= htmlspecialchars($ct['name']) ?>"><?= htmlspecialchars($ct['name']) ?></p>
            <p class="text-[11px] text-[#8B8B93] mt-0.5"><?= (int)$ct['stock'] > 0 ? (int)$ct['stock'] . ' nomor' : 'Tersedia' ?></p>
            <?php $cp = $sell($ct['price']); ?>
            <p class="money text-[12.5px] font-extrabold mt-1.5"><?= $cp > 0 ? 'Rp ' . number_format($cp, 0, ',', '.') : 'Lihat harga' ?></p>
        </a>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php elseif ($ready): ?>
    <!-- DAFTAR LAYANAN -->
    <div class="flex items-end justify-between gap-3 mb-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-tight">Nomor Kosong</h1>
            <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= count($services['items']) ?> layanan · kode OTP masuk otomatis 24 jam</p>
        </div>
        <span class="chip chip-live shrink-0"><i class="fa-solid fa-bolt text-[9px]"></i> Instan</span>
    </div>

    <?php if (empty($services['items'])): ?>
    <div class="card p-6 max-w-xl">
        <p class="text-[13px] font-bold">Katalog nomor belum tersedia.</p>
        <p class="text-[12.5px] text-[#A1A1AA] mt-1"><?= htmlspecialchars((string)($services['error'] ?? 'Admin perlu menyinkronkan katalog dari panel Arbakti.')) ?></p>
    </div>
    <?php else: ?>
    <section class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
        <?php foreach ($services['items'] as $sv): ?>
        <a href="nomor-kosong.php?service=<?= (int)$sv['id'] ?>" class="card overflow-hidden group hover:border-[#0E9594] transition-colors">
            <div class="thumb h-24 flex items-center justify-center">
                <div class="initial" aria-hidden="true"><?= htmlspecialchars(ark_initial($sv['name'])) ?></div>
            </div>
            <div class="p-3">
                <p class="text-[12.5px] font-bold truncate" title="<?= htmlspecialchars($sv['name']) ?>"><?= htmlspecialchars($sv['name']) ?></p>
                <p class="text-[11px] text-[#8B8B93] mt-0.5"><?= (int)$sv['stock'] > 0 ? (int)$sv['stock'] . ' nomor' : 'Tersedia' ?></p>
                <?php $sp = $sell($sv['price']); ?>
                <p class="money text-[12.5px] font-extrabold mt-1.5"><?= $sp > 0 ? 'Rp ' . number_format($sp, 0, ',', '.') : 'Harga per operator' ?></p>
            </div>
        </a>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

</main>

<?= ark_page_foot($web_name) ?>
