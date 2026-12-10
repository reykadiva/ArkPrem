<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 * Halaman utama: pemilih kategori layanan ArkPrem.
 * Katalog akun premium ada di appspremium.php.
 * Tampilan memakai sistem visual di assets/css/app.css.
 */
require 'config.php';
require 'core.php';

// ============================================================
// DUAL MODE: BUYER (tanpa login) / RESELLER (login ketat)
// ============================================================
$current_reseller = ark_reseller();
$is_reseller     = (bool)$current_reseller;
$role            = $is_reseller ? 'reseller' : 'buyer';

if (!$is_reseller && isset($_GET['mode']) && $_GET['mode'] === 'buyer') {
    ark_cookie_set(ARK_MODE_COOKIE, 'buyer', 365, false);
    header('Location: index.php');
    exit;
}

// ============================================================
// PENGATURAN WEB
// ============================================================
$settings = ark_settings(true);
$web_name = ark_setting('web_name', 'ArkPrem');
$admin_wa_link = ark_admin_wa();
$admin_wa_formatted = ark_format_wa($admin_wa_link);
$join_wa_link = ark_wa_link(ark_wa_fill(
    ark_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE),
    ['web_name' => $web_name]
));

// ============================================================
// DAFTAR KATEGORI LAYANAN
// Poster dipakai sebagai scene hero, potongan subjek dipakai di kartu.
// ============================================================
$services = [
    [
        'code' => '01',
        'name' => 'Akun Premium',
        'desc' => 'Langganan aplikasi hiburan dan produktivitas siap pakai, harga buyer dan reseller terpisah.',
        'art'  => 'assets/services/apps-premium.webp',
        'live' => true,
        'href' => 'appspremium.php',
        'cta'  => 'Buka katalog',
    ],
    [
        'code' => '02',
        'name' => 'Top Up Game',
        'desc' => 'Diamond, UC, dan voucher game diproses otomatis setelah pembayaran terverifikasi.',
        'art'  => 'assets/services/topup-game.webp',
        'live' => true,
        'href' => 'topup.php',
        'cta'  => 'Top up sekarang',
    ],
    [
        'code' => '03',
        'name' => 'Bot WA & Telegram',
        'desc' => 'Bot pesan otomatis untuk jualan, CS, dan notifikasi order di WhatsApp atau Telegram.',
        'art'  => 'assets/services/bot-wa.webp',
        'live' => true,
        'href' => 'botwa.php',
        'cta'  => 'Lihat produk',
    ],
    [
        'code' => '04',
        'name' => 'Sosmed Booster',
        'desc' => 'Followers, likes, views, dan komentar untuk akun sosial media kamu atau klien.',
        'art'  => 'assets/services/sosmed-booster.webp',
        'live' => true,
        'href' => 'sosmed.php',
        'cta'  => 'Lihat layanan',
    ],
];

$total_services = count($services);
$active_services = 0;
foreach ($services as $svc) {
    if (!empty($svc['live'])) $active_services++;
}

$slides = [];
foreach (['slides1.webp', 'slides2.webp', 'slide3.jpg', 'slide4.webp'] as $slideFile) {
    $slidePath = 'assets/main_page_slides/' . $slideFile;
    if (!is_file(__DIR__ . '/' . $slidePath)) continue;
    $dim = @getimagesize(__DIR__ . '/' . $slidePath);
    $slides[] = ['file' => $slidePath, 'w' => $dim ? $dim[0] : 1600, 'h' => $dim ? $dim[1] : 900];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ArkPrem - Layanan Digital Otomatis</title>

    <meta name="description" content="ArkPrem: akun premium, top up game, sosmed booster, dan bot WhatsApp/Telegram. Pembayaran QRIS otomatis 24 jam.">
    <meta name="robots" content="index, follow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="assets/css/app.css" rel="stylesheet">
</head>
<body>



<main class="wrap page">
    <h1 class="sr-only">ArkPrem</h1>

    <?php if (!empty($slides)): ?>
    <section class="hero-slider" aria-roledescription="carousel" aria-label="Sorotan ArkPrem">
        <div class="slide-stage" id="slideStage" tabindex="0">
            <div class="slide-track" id="slideTrack">
                <?php foreach ($slides as $i => $slide): ?>
                <div class="slide<?= $i === 0 ? ' is-active' : '' ?>" data-i="<?= $i ?>">
                    <img src="<?= htmlspecialchars($slide['file']) ?>" alt="Sorotan ArkPrem <?= $i + 1 ?>" width="<?= (int)$slide['w'] ?>" height="<?= (int)$slide['h'] ?>" <?= $i === 0 ? 'fetchpriority="high" decoding="async"' : 'loading="lazy" decoding="async"' ?>>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="slide-dots" id="slideDots" role="tablist" aria-label="Pilih slide">
            <?php foreach ($slides as $i => $slide): ?>
            <button type="button" class="dot" role="tab" aria-label="Slide <?= $i + 1 ?>" aria-current="<?= $i === 0 ? 'true' : 'false' ?>" data-i="<?= $i ?>"></button>
            <?php endforeach; ?>
        </div>
    </section>
    <script>
    (function () {
        var stage = document.getElementById('slideStage');
        var track = document.getElementById('slideTrack');
        if (!stage || !track) return;
        var real = Array.prototype.slice.call(track.children);
        var total = real.length;
        if (total < 2) return;

        var lastClone = real[total - 1].cloneNode(true);
        var firstClone = real[0].cloneNode(true);
        lastClone.setAttribute('aria-hidden', 'true');
        firstClone.setAttribute('aria-hidden', 'true');
        track.insertBefore(lastClone, real[0]);
        track.appendChild(firstClone);

        var slides = Array.prototype.slice.call(track.children);
        var dots = Array.prototype.slice.call(document.querySelectorAll('#slideDots .dot'));
        var pos = 1;
        var timer = null;
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var ACTIVE = 1, PEEK = 0.84, FAR = 0.72;

        function metrics() {
            var S = stage.clientWidth;
            var narrow = S < 720;
            var W = S * (narrow ? 0.94 : 0.70);
            var peekW = W * PEEK;
            var sliver = narrow ? 0 : S * 0.145;
            return { narrow: narrow, dist: W / 2 + sliver - peekW / 2 };
        }

        function realIndex() { return (pos - 1 + total) % total; }

        function paint(animate) {
            var m = metrics();
            var instant = (animate === false || reduce);
            slides.forEach(function (s, i) {
                var d = i - pos, ad = Math.abs(d);
                var dx = 0, sc = FAR, op = 0, active = ad === 0, near = false;
                if (active) { sc = ACTIVE; op = 1; }
                else if (ad === 1) {
                    dx = d * m.dist;
                    sc = PEEK;
                    op = m.narrow ? 0 : 1;
                    near = !m.narrow;
                } else {
                    dx = d * m.dist * 1.6;
                }
                s.style.transitionDuration = instant ? '0s' : '';
                s.style.transform = 'translate(-50%, -50%) translateX(' + dx.toFixed(2) + 'px) scale(' + sc + ')';
                s.style.opacity = op;
                s.style.zIndex = active ? 3 : (near ? 2 : 1);
                s.className = 'slide' + (active ? ' is-active' : (near ? ' is-near' : ''));
            });
            var r = realIndex();
            dots.forEach(function (d, i) { d.setAttribute('aria-current', i === r ? 'true' : 'false'); });
        }

        function settle() {
            if (pos === 0) { pos = total; paint(false); }
            else if (pos === total + 1) { pos = 1; paint(false); }
        }
        function go(i, animate) {
            pos = i;
            paint(animate);
            if (animate !== false && !reduce) setTimeout(settle, 520); else settle();
        }
        function start() { if (reduce || timer) return; timer = setInterval(function () { go(pos + 1); }, 5000); }
        function stop() { if (timer) { clearInterval(timer); timer = null; } }

        dots.forEach(function (d, i) { d.addEventListener('click', function () { stop(); go(i + 1); start(); }); });
        slides.forEach(function (s, i) {
            s.addEventListener('click', function () {
                if (Math.abs(i - pos) !== 1) return;
                stop(); go(i); start();
            });
        });
        stage.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowRight') { stop(); go(pos + 1); start(); }
            if (e.key === 'ArrowLeft') { stop(); go(pos - 1); start(); }
        });
        stage.addEventListener('mouseenter', stop);
        stage.addEventListener('mouseleave', start);
        stage.addEventListener('focusin', stop);
        stage.addEventListener('focusout', start);
        stage.addEventListener('pointerdown', stop);
        window.addEventListener('resize', function () { paint(false); });
        paint(false);
        requestAnimationFrame(function () { paint(true); });
        start();
    })();
    </script>
    <?php endif; ?>

    <div class="home-actions">
        <?php if ($is_reseller): ?>
        <a href="appspremium.php" class="btn btn-ghost btn-sm">Katalog</a>
        <a href="riwayat.php" class="btn btn-ghost btn-sm">Riwayat</a>
        <a href="logout.php" class="btn btn-ghost btn-sm">Logout</a>
        <?php else: ?>
        <a href="join.php" class="btn btn-ghost btn-sm">Join Reseller</a>
        <a href="login.php" class="btn btn-ghost btn-sm">Login</a>
        <?php endif; ?>
    </div>

    <!-- Kategori layanan -->
    <section id="layanan" aria-labelledby="layananTitle">
        <div class="section-head">
            <h2 id="layananTitle">Kategori layanan</h2>
            <p class="hint"><?= (int)$active_services ?> dari <?= (int)$total_services ?> tersedia</p>
        </div>

        <div class="svc-strip">
            <?php foreach ($services as $svc): ?>
            <?php $subject = preg_replace('/\.webp$/', '-subject.webp', $svc['art']); ?>
            <?php if (!empty($svc['live'])): ?>
            <a class="svc-tile" href="<?= htmlspecialchars($svc['href']) ?>">
            <?php else: ?>
            <div class="svc-tile">
            <?php endif; ?>
                <img src="<?= htmlspecialchars($subject) ?>" alt="" width="520" height="693" loading="lazy" decoding="async">
                <div>
                    <b><?= htmlspecialchars($svc['name']) ?></b>
                    <span><?= htmlspecialchars($svc['cta']) ?></span>
                </div>
            <?php if (!empty($svc['live'])): ?>
            </a>
            <?php else: ?>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Cara order -->
    <section aria-labelledby="caraTitle">
        <div class="section-head">
            <h2 id="caraTitle">Cara order</h2>
            <p class="hint">Pembayaran QRIS, status dicek otomatis</p>
        </div>

        <div class="grid-pack">
            <div class="pack">
                <div class="pack-top">
                    <h3 class="pack-name">Pilih layanan</h3>
                    <span class="tag">Langkah 1</span>
                </div>
                <p class="pack-note">Buka kategori di atas, lalu pilih produk atau paket yang kamu butuhkan.</p>
            </div>

            <div class="pack">
                <div class="pack-top">
                    <h3 class="pack-name">Isi data pesanan</h3>
                    <span class="tag">Langkah 2</span>
                </div>
                <p class="pack-note">Isi data yang diminta produk, misalnya ID game, link postingan, atau nomor tujuan.</p>
            </div>

            <div class="pack">
                <div class="pack-top">
                    <h3 class="pack-name">Bayar lewat QRIS</h3>
                    <span class="tag">Langkah 3</span>
                </div>
                <p class="pack-note">Kode QRIS muncul di halaman invoice. Semua bank dan e-wallet didukung, tanpa perlu transfer manual.</p>
            </div>

            <div class="pack">
                <div class="pack-top">
                    <h3 class="pack-name">Pesanan diproses</h3>
                    <span class="tag">Langkah 4</span>
                </div>
                <p class="pack-note">Sistem mengecek pembayaran sendiri. Detail akun dan status pesanan tampil di invoice begitu dana masuk.</p>
            </div>
        </div>
    </section>
</main>

<footer class="wrap foot">
    <span>
        &copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. Layanan digital dan akun premium dengan transaksi otomatis 24 jam. Jawa Barat, Indonesia.
        <?php if ($admin_wa_link): ?>
        <a href="https://wa.me/<?= htmlspecialchars($admin_wa_link) ?>" target="_blank" rel="noopener noreferrer">WhatsApp admin<?= $admin_wa_formatted ? ' ' . htmlspecialchars($admin_wa_formatted) : '' ?></a>
        <?php endif; ?>
    </span>
    <nav aria-label="Tautan kaki">
        <a href="appspremium.php">Katalog Akun Premium</a>
        <a href="topup.php">Top Up Game</a>
        <a href="botwa.php">Bot WA &amp; Telegram</a>
        <a href="sosmed.php">Sosmed Booster</a>
        <a href="join.php">Join Reseller</a>
        <?php if ($is_reseller): ?>
        <a href="riwayat.php">Riwayat</a>
        <a href="pricelist.php">Pricelist</a>
        <a href="logout.php">Logout</a>
        <?php endif; ?>
    </nav>
</footer>

<?php if (!$is_reseller && empty($_COOKIE[ARK_MODE_COOKIE])): ?>
<div id="roleGate" class="gate" role="dialog" aria-modal="true" aria-labelledby="roleGateTitle">
    <div class="gate-backdrop" data-gate-close="buyer"></div>
    <div class="gate-card">
        <div class="gate-head">
            <div>
                <h2 id="roleGateTitle">Mau masuk sebagai apa?</h2>
                <p>Harga dan tampilan katalog menyesuaikan pilihanmu. Bisa diganti kapan saja.</p>
            </div>
            <button type="button" class="gate-close" onclick="dismissRoleGate()" aria-label="Tutup pilihan role">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>
        <div class="gate-grid">
            <button type="button" class="gate-opt" data-buyer onclick="dismissRoleGate()">
                <span class="gate-ico"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M7 8V6.5a5 5 0 0 1 10 0V8h2.5a1 1 0 0 1 1 1.08l-1.1 10A2 2 0 0 1 17.42 21H6.58a2 2 0 0 1-1.99-1.84l-1.1-10A1 1 0 0 1 4.5 8H7Zm2 0h6V6.5a3 3 0 0 0-6 0V8Z"/></svg></span>
                <b>Masuk sebagai Buyer</b>
                <span>Belanja tanpa login. Harga Buyer tampil di katalog.</span>
                <span class="go">Jelajahi layanan <svg viewBox="0 0 24 24" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
            </button>
            <a href="login.php" class="gate-opt reseller">
                <span class="gate-ico"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M4.6 4.8 3 9.2V10a3 3 0 0 0 3 3v6.5a1 1 0 0 0 1 1h4v-5h2v5h4a1 1 0 0 0 1-1V13a3 3 0 0 0 3-3v-.8l-1.6-4.4a2 2 0 0 0-1.9-1.3h-11a2 2 0 0 0-1.9 1.3Z"/></svg></span>
                <b>Masuk sebagai Reseller</b>
                <span>Login pakai username dan password untuk harga modal.</span>
                <span class="go">Buka login <svg viewBox="0 0 24 24" width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
            </a>
        </div>
        <p class="gate-foot">Belum punya akun reseller? <a href="join.php">Daftar lewat admin</a>.</p>
    </div>
</div>
<?php endif; ?>

<script>
function dismissRoleGate() {
    var g = document.getElementById('roleGate');
    if (!g) return;
    g.remove();
    document.body.style.overflow = '';
    try { document.cookie = '<?= ARK_MODE_COOKIE ?>=buyer; path=/; max-age=31536000; SameSite=Lax'; } catch (e) {}
}
(function () {
    var g = document.getElementById('roleGate');
    if (!g) return;
    document.body.style.overflow = 'hidden';
    var b = g.querySelector('[data-buyer]');
    if (b) setTimeout(function () { b.focus(); }, 80);
    g.addEventListener('click', function (e) { if (e.target.closest('[data-gate-close]')) dismissRoleGate(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') dismissRoleGate(); });
})();
</script>
</body>
</html>
