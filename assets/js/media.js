(function () {
    if (document.getElementById('arkMediaStyle')) return;
    var css = ''
        + '.media-hold{overflow:hidden;background:#16171A}.media-hold.media-rel{position:relative}'
        + '.media-hold::before{content:"";position:absolute;inset:0;pointer-events:none;'
        + 'background:linear-gradient(100deg,rgba(255,255,255,0) 20%,rgba(255,255,255,.07) 45%,rgba(255,255,255,0) 70%);'
        + 'background-size:220% 100%;animation:arkMediaShimmer 1.4s linear infinite}'
        + '.media-hold.is-ready::before{display:none}'
        + '.media-hold img{opacity:0;transition:opacity .25s ease}'
        + '.media-hold.is-ready img{opacity:1}'
        + '.media-fallback{position:absolute;inset:0;display:none;align-items:center;justify-content:center;'
        + 'font-size:15px;font-weight:800;letter-spacing:.06em;color:#B4B6BD;'
        + 'background:linear-gradient(145deg,#1B1C20,#141518)}'
        + '.media-hold.is-broken .media-fallback{display:flex}'
        + '@keyframes arkMediaShimmer{from{background-position:130% 0}to{background-position:-80% 0}}'
        + '@media (prefers-reduced-motion: reduce){.media-hold::before{animation:none;background:none}}';
    var style = document.createElement('style');
    style.id = 'arkMediaStyle';
    style.textContent = css;
    document.head.appendChild(style);
})();

/**
 * Skeleton dan cadangan gambar ArkPrem.
 * Setiap gambar di dalam wadah ber-class media-hold diberi efek shimmer sampai
 * selesai dimuat. Kalau gagal, wadah menampilkan inisial supaya tidak ada kotak
 * hitam kosong.
 */
(function () {
    function initialFor(img) {
        var host = img.closest('[data-media-initial]');
        var text = host ? host.getAttribute('data-media-initial') : '';
        if (!text) {
            var alt = img.getAttribute('alt') || '';
            text = alt || '?';
        }
        return text.trim().charAt(0).toUpperCase();
    }

    function prepare(img) {
        // Gambar dekoratif yang sudah punya lapisan sendiri tidak perlu skeleton.
        if (img.closest('[data-no-media]')) return;
        if (img.closest('.brand')) return;
        var srcPath = (img.getAttribute('src') || '').split('?')[0].toLowerCase();
        if (srcPath.slice(-4) === '.svg') return;
        if (img.dataset.mediaReady === '1') return;
        img.dataset.mediaReady = '1';
        var host = img.parentElement;
        if (!host) return;
        host.classList.add('media-hold');
        // Wadah absolute tetap absolute; hanya wadah statis yang diberi relative
        // agar overlay fallback punya acuan tanpa merusak tata letak.
        if (getComputedStyle(host).position === 'static') host.classList.add('media-rel');
        var fallback = host.querySelector('.media-fallback');
        if (!fallback) {
            fallback = document.createElement('span');
            fallback.className = 'media-fallback';
            fallback.setAttribute('aria-hidden', 'true');
            fallback.textContent = initialFor(img);
            host.appendChild(fallback);
        }
        function done() { host.classList.add('is-ready'); }
        function broken() {
            host.classList.add('is-broken');
            img.style.visibility = 'hidden';
        }
        // Gambar lazy yang belum masuk viewport bisa "complete" dengan
        // naturalWidth 0. Itu belum tentu rusak, jadi tunggu event load/error.
        if (img.complete && img.naturalWidth > 0) { done(); return; }
        img.addEventListener('load', done);
        img.addEventListener('error', broken);
    }

    function scan(root) {
        (root || document).querySelectorAll('img:not([data-media-ready])').forEach(prepare);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { scan(document); });
    } else {
        scan(document);
    }
    window.arkScanMedia = scan;
})();
