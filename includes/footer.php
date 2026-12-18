<?php
/**
 * Footer global ArkPrem (versi ringkas).
 * Dipakai semua halaman: tiga kolom sejajar, tinggi compact, tanpa kartu logo.
 */
if (!function_exists('ark_footer_links')) {
    function ark_footer_links() {
        return [
            ['Top Up Game', 'topup.php'],
            ['Apps Premium', 'appspremium.php'],
            ['Sosmed Booster', 'sosmed.php'],
            ['Bot WA & Telegram', 'botwa.php'],
            ['Cek Pesanan', 'cek_pesanan.php'],
            ['Join Reseller', 'join.php'],
        ];
    }
}

$web_name = ark_setting('web_name', 'ArkPrem');
$admin_wa = ark_admin_wa();
$admin_wa_fmt = ark_format_wa($admin_wa);
?>
<style>
.arkfoot { position: relative; margin: 48px 0 0; padding: 24px 0 18px; border-top: 1px solid #26262A; background: #121212; overflow: visible; }
.arkfoot-in { max-width: 1120px; margin: 0 auto; padding: 0 20px; display: grid;
    grid-template-columns: minmax(0, 1.25fr) minmax(0, 1.1fr) minmax(0, 0.9fr); gap: 32px; align-items: start; }
.arkfoot-logo { height: 24px; width: auto; display: block; }
.arkfoot-tag { margin: 8px 0 12px; font-size: 11.5px; line-height: 1.5; color: #9A9CA4; }
.arkfoot-wa { display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; margin-top: 2px;
    border-radius: 50%; border: 1px solid #2E3036; background: #17181B; color: #5EEAD4; }
.arkfoot-wa:hover { border-color: #0E9594; }
.arkfoot-wa svg { width: 17px; height: 17px; }
.arkfoot h4 { margin: 0 0 10px; font-size: 10px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: #9A9CA4; }
.arkfoot-links { display: grid; grid-template-columns: 1fr 1fr; gap: 7px 18px; }
.arkfoot-links a { color: #B4B6BD; font-size: 11.5px; font-weight: 600; text-decoration: none; }
.arkfoot-links a:hover { color: #F5F5F7; }
.arkfoot-meta { display: flex; align-items: flex-start; gap: 7px; font-size: 11.5px; color: #B4B6BD; font-weight: 600; }
.arkfoot-meta + .arkfoot-meta { margin-top: 7px; }
.arkfoot-meta svg { flex: none; width: 12px; height: 12px; margin-top: 2px; color: #5EEAD4; }
.arkfoot-legal { max-width: 1120px; margin: 16px auto 0; padding: 10px 20px 0; border-top: 1px solid #202126;
    display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: center; justify-content: space-between;
    font-size: 10.5px; color: #8B8D95; }
@media (max-width: 860px) {
    .arkfoot-in { grid-template-columns: 1fr 1fr; gap: 22px; }
    .arkfoot-brand { grid-column: 1 / -1; }
}
@media (max-width: 560px) {
    .arkfoot { margin-top: 36px; padding-top: 22px; }
    .arkfoot-in { grid-template-columns: 1fr; }
}
</style>
<footer class="arkfoot">
    <div class="ark-cat ark-cat-footer-left">
        <img src="assets/cats/kucing_01_duduk_depan.png" alt="" width="68" height="66" loading="lazy" decoding="async" aria-hidden="true" draggable="false">
    </div>
    <div class="arkfoot-in">
        <div class="arkfoot-brand">
            <img class="arkfoot-logo" data-no-media src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36">
            <p class="arkfoot-tag">Layanan digital otomatis &amp; pembayaran QRIS 24 jam.</p>
            <?php if ($admin_wa !== ''): ?>
            <a class="arkfoot-wa" href="https://wa.me/<?= htmlspecialchars($admin_wa) ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp admin">
                <svg viewBox="0 0 448 512" fill="currentColor" aria-hidden="true"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157z"/></svg>
            </a>
            <?php endif; ?>
        </div>

        <div>
            <h4>Layanan</h4>
            <div class="arkfoot-links">
                <?php foreach (ark_footer_links() as $link): ?>
                <a href="<?= htmlspecialchars($link[1]) ?>"><?= htmlspecialchars($link[0]) ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div>
            <h4>Hubungi Kami</h4>
            <div class="arkfoot-meta">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s7-5.4 7-11a7 7 0 1 0-14 0c0 5.6 7 11 7 11z"/><circle cx="12" cy="10" r="2.6"/></svg>
                <span>Jawa Barat, Indonesia</span>
            </div>
            <?php if ($admin_wa !== ''): ?>
            <div class="arkfoot-meta">
                <svg viewBox="0 0 448 512" fill="currentColor" aria-hidden="true"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157z"/></svg>
                <a href="https://wa.me/<?= htmlspecialchars($admin_wa) ?>" target="_blank" rel="noopener noreferrer" style="color:inherit;text-decoration:none"><?= htmlspecialchars($admin_wa_fmt) ?></a>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="arkfoot-legal">
        <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
        <span>Pembayaran QRIS otomatis 24 jam</span>
    </div>
</footer>
