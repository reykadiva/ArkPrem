<?php
/**
 * Footer global ArkPrem.
 * Dipakai semua halaman supaya navigasi antarlayanan konsisten. Gaya ditulis
 * di dalam komponen ini agar tetap sama di halaman app.css maupun Tailwind.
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
.arkfoot { margin: 56px 0 0; padding: 34px 0 22px; border-top: 1px solid #2E3036; background: #121212; }
.arkfoot-in { max-width: 1120px; margin: 0 auto; padding: 0 20px; display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) minmax(0, 1fr); gap: 28px; }
.arkfoot-brand img { height: 26px; width: auto; display: block; }
.arkfoot-brand p { margin: 12px 0 14px; font-size: 12px; line-height: 1.6; color: #9A9CA4; max-width: 320px; }
.arkfoot-wa { display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 50%; border: 1px solid #2E3036; color: #5EEAD4; }
.arkfoot-wa:hover { border-color: #0E9594; }
.arkfoot-wa svg { width: 16px; height: 16px; }
.arkfoot h4 { margin: 0 0 12px; font-size: 10.5px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: #9A9CA4; }
.arkfoot ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.arkfoot a { color: #B4B6BD; font-size: 12px; font-weight: 600; text-decoration: none; }
.arkfoot a:hover { color: #F5F5F7; }
.arkfoot-meta { display: flex; align-items: flex-start; gap: 8px; font-size: 12px; color: #B4B6BD; font-weight: 600; }
.arkfoot-meta svg { flex: none; width: 13px; height: 13px; margin-top: 2px; color: #5EEAD4; }
.arkfoot-legal { max-width: 1120px; margin: 26px auto 0; padding: 16px 20px 0; border-top: 1px solid #232427; display: flex; flex-wrap: wrap; gap: 8px 18px; align-items: center; justify-content: space-between; font-size: 11px; color: #9A9CA4; }
@media (max-width: 860px) {
    .arkfoot-in { grid-template-columns: 1fr 1fr; gap: 22px; }
    .arkfoot-brand { grid-column: 1 / -1; }
}
@media (max-width: 560px) {
    .arkfoot-in { grid-template-columns: 1fr; }
    .arkfoot { margin-top: 36px; }
}
</style>
<footer class="arkfoot">
    <div class="arkfoot-in">
        <div class="arkfoot-brand">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($web_name) ?>" width="112" height="36">
            <p><?= htmlspecialchars($web_name) ?> menyediakan akun premium, top up game, sosmed booster, dan bot WhatsApp dengan pembayaran QRIS otomatis 24 jam.</p>
            <?php if ($admin_wa !== ''): ?>
            <a class="arkfoot-wa" href="https://wa.me/<?= htmlspecialchars($admin_wa) ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp admin">
                <svg viewBox="0 0 448 512" fill="currentColor" aria-hidden="true"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157zm-157 341.6c-33.2 0-65.7-8.9-94-25.7l-6.7-4-69.8 18.3L72 359.2l-4.4-7c-18.5-29.4-28.2-63.3-28.2-98.2 0-101.7 82.8-184.5 184.6-184.5 49.3 0 95.6 19.2 130.4 54.1 34.8 34.9 56.2 81.2 56.1 130.5 0 101.8-84.9 184.6-186.6 184.6zm101.2-138.2c-5.5-2.8-32.8-16.2-37.9-18-5.1-1.9-8.8-2.8-12.5 2.8-3.7 5.6-14.3 18-17.6 21.8-3.2 3.7-6.5 4.2-12 1.4-32.6-16.3-54-29.1-75.5-66-5.7-9.8 5.7-9.1 16.3-30.3 1.8-3.7.9-6.9-.5-9.7-1.4-2.8-12.5-30.1-17.1-41.2-4.5-10.8-9.1-9.3-12.5-9.5-3.2-.2-6.9-.2-10.6-.2-3.7 0-9.7 1.4-14.8 6.9-5.1 5.6-19.4 19-19.4 46.3 0 27.3 19.9 53.7 22.6 57.4 2.8 3.7 39.1 59.7 94.8 83.8 35.2 15.2 49 16.5 66.6 13.9 10.7-1.6 32.8-13.4 37.4-26.4 4.6-13 4.6-24.1 3.2-26.4-1.3-2.5-5-3.9-10.5-6.6z"/></svg>
            </a>
            <?php endif; ?>
        </div>

        <div>
            <h4>Layanan</h4>
            <ul>
                <?php foreach (ark_footer_links() as $link): ?>
                <li><a href="<?= htmlspecialchars($link[1]) ?>"><?= htmlspecialchars($link[0]) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div>
            <h4>Hubungi Kami</h4>
            <div class="arkfoot-meta">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s7-5.4 7-11a7 7 0 1 0-14 0c0 5.6 7 11 7 11z"/><circle cx="12" cy="10" r="2.6"/></svg>
                <span>Jawa Barat, Indonesia</span>
            </div>
            <?php if ($admin_wa !== ''): ?>
            <div class="arkfoot-meta" style="margin-top:8px">
                <svg viewBox="0 0 448 512" fill="currentColor" aria-hidden="true"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157z"/></svg>
                <a href="https://wa.me/<?= htmlspecialchars($admin_wa) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($admin_wa_fmt) ?></a>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="arkfoot-legal">
        <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
        <span>Pembayaran QRIS otomatis 24 jam</span>
    </div>
</footer>
