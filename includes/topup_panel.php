<?php
/**
 * Panel order Top Up Game: 4 langkah (region, kategori, nominal, data akun).
 * Dipanggil dari topup.php saat satu game dibuka.
 */

if (!function_exists('ark_topup_panel')) {
    function ark_topup_panel($brand, array $groups, $brandBack = 'topup.php') {
        $items = $groups['items'] ?? [];
        $regions = $groups['regions'] ?? [];
        $categories = $groups['categories'] ?? [];
        $counts = $groups['counts'] ?? [];
        $hasRegion = !empty($groups['has_region']) && count($regions) > 1;

        if (empty($items)) {
            echo '<div class="tu-panel"><div class="tu-empty-state">Belum ada paket untuk game ini.</div></div>';
            return;
        }

        $cover = function_exists('arb_game_cover') ? arb_game_cover($brand) : '';
        $gameCfg = function_exists('arb_group_game') ? arb_group_game($brand) : null;
        $displayBrand = $gameCfg['brand'] ?? $brand;
        $preselect = (string)($_GET['sku'] ?? '');
        $selectedIndex = 0;
        if ($preselect !== '') {
            foreach ($items as $idx => $it) {
                if ((string)$it['sku'] === $preselect) { $selectedIndex = $idx; break; }
            }
        }
        $initRegion = '';
        if ($hasRegion) {
            $reqRegion = function_exists('arb_group_region_key')
                ? arb_group_region_key($brand, (string)($_GET['region'] ?? ''))
                : strtoupper((string)($_GET['region'] ?? ''));
            foreach ($regions as $r) {
                if ((string)$r['key'] === $reqRegion) { $initRegion = $reqRegion; break; }
            }
            if ($initRegion === '') $initRegion = (string)($regions[0]['key'] ?? '');
        }
        $first = $items[$selectedIndex];
        $firstRegion = $hasRegion ? (string)($regions[0]['key'] ?? '') : '';
        $firstCat = (string)($categories[0] ?? '');

        // Apakah game ini butuh Zone/Server dan apakah ada daftar server tetap.
        $spec = arb_idgame_spec((string)$first['sku'], $brand, (string)$first['name']);
        $idCheck = !empty($spec['available']);
        $needZone = $idCheck && !empty($spec['has_zone']);
        $zoneOptions = $needZone ? (array)($spec['zones'] ?? []) : [];
        $useZoneSelect = $needZone && count($zoneOptions) > 0;

        $step = 0;
        $numRegion = $hasRegion ? ++$step : 0;
        $numCat = ++$step;
        $numItem = ++$step;
        ?>
<section class="tu-panel" id="tuPanel" data-init-region="<?= htmlspecialchars($initRegion) ?>" data-init-sku="<?= htmlspecialchars($preselect) ?>" aria-label="Order top up <?= htmlspecialchars($displayBrand) ?>">
    <header class="tu-head">
        <?php if ($cover !== ''): ?>
        <span class="tu-head-art"><img src="<?= htmlspecialchars($cover) ?>" alt="" width="56" height="56" loading="eager" decoding="async"></span>
        <?php else: ?>
        <span class="tu-head-art tu-head-art--initial" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($brand, 0, 1))) ?></span>
        <?php endif; ?>
        <div class="tu-head-copy">
            <h1 class="tu-title"><?= htmlspecialchars($displayBrand) ?></h1>
            <p class="tu-sub">Proses Instan 24 Jam</p>
        </div>
        <span class="tu-badge"><i aria-hidden="true"></i>Otomatis</span>
        <a class="tu-close" href="<?= htmlspecialchars($brandBack) ?>" aria-label="Ganti game">&times;</a>
    </header>

    <form method="post" action="topup-order.php" class="tu-body" id="tuForm">
        <?php if (!empty($_GET['err'])): ?>
        <p class="tu-alert" role="alert"><?= htmlspecialchars((string)$_GET['err']) ?></p>
        <?php endif; ?>
        <input type="hidden" name="brand" value="<?= htmlspecialchars($brand) ?>">
        <input type="hidden" name="region" value="<?= htmlspecialchars($hasRegion ? $initRegion : $firstRegion) ?>" id="tuRegionInput">

        <?php if ($hasRegion): ?>
        <div class="tu-step">
            <p class="tu-step-label"><?= $numRegion ?>. PILIH REGION</p>
            <div class="tu-pills" id="tuRegions" role="tablist" aria-label="Pilih region">
                <?php foreach ($regions as $i => $r): $onRegion = (string)$r['key'] === $initRegion; ?>
                <button type="button" class="tu-pill<?= $onRegion ? ' is-active' : '' ?>" role="tab"
                        aria-selected="<?= $onRegion ? 'true' : 'false' ?>"
                        data-region="<?= htmlspecialchars((string)$r['key']) ?>">
                    <img src="<?= htmlspecialchars(arb_region_flag((string)$r['key'])) ?>" alt="" width="18" height="18" loading="eager" decoding="async">
                    <?= htmlspecialchars((string)$r['label']) ?>
                </button>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="tu-step">
            <p class="tu-step-label"><?= $numCat ?>. PILIH KATEGORI TOP UP</p>
            <div class="tu-pills tu-pills--cats" id="tuCats" role="tablist" aria-label="Pilih kategori top up">
                <?php foreach ($categories as $i => $cat): ?>
                <button type="button" class="tu-pill<?= $i === 0 ? ' is-active' : '' ?>" role="tab"
                        aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"
                        data-cat="<?= htmlspecialchars((string)$cat) ?>">
                    <?= htmlspecialchars((string)$cat) ?>
                    <span class="tu-pill-count"><?= (int)($counts[(string)$cat] ?? 0) ?></span>
                </button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="tu-step">
            <p class="tu-step-label"><?= $numItem ?>. PILIH NOMINAL ITEM</p>
            <div class="tu-grid" id="tuItems">
                <?php foreach ($items as $i => $it): ?>
                <label class="tu-item" data-region="<?= htmlspecialchars((string)$it['region']) ?>"
                       data-cat="<?= htmlspecialchars((string)$it['category']) ?>"
                       data-price="<?= (int)round((float)$it['price']) ?>">
                    <input type="radio" name="sku" value="<?= htmlspecialchars((string)$it['sku']) ?>" class="tu-radio"
                           <?= $i === $selectedIndex ? 'checked' : '' ?>>
                    <span class="tu-item-top">
                        <b><?= htmlspecialchars((string)$it['name']) ?></b>
                        <span class="tu-check" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 12.5 10 17.5 19 7"/></svg>
                        </span>
                    </span>
                    <span class="tu-price">Rp <?= number_format((float)$it['price'], 0, ',', '.') ?></span>
                    <span class="tu-gem" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M6.5 4h11l3.5 5-9 11-9-11z"/><path d="M3 9h18M9 4l-2.5 5L12 20M15 4l2.5 5L12 20"/></svg>
                    </span>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="tu-empty" id="tuEmpty" hidden>Belum ada item pada pilihan region dan kategori ini.</p>
        </div>

        <div class="tu-step">
            <p class="tu-step-label">DATA AKUN &amp; WHATSAPP</p>
            <div class="tu-fields">
                <?php if ($needZone): ?>
                <div class="tu-pair">
                    <div>
                        <label class="tu-label" for="tuTarget">User ID</label>
                        <input id="tuTarget" name="target" class="tu-input" required minlength="3" maxlength="24"
                               inputmode="numeric" autocomplete="off" placeholder="Masukkan User ID"
                               value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                    </div>
                    <div>
                        <label class="tu-label" for="tuZone">Zone ID</label>
                        <?php if ($useZoneSelect): ?>
                        <select id="tuZone" name="zone" class="tu-input" required>
                            <option value="">Pilih Zone</option>
                            <?php foreach ($zoneOptions as $opt): ?>
                            <option value="<?= htmlspecialchars((string)$opt['value']) ?>"><?= htmlspecialchars((string)$opt['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?>
                        <input id="tuZone" name="zone" class="tu-input" required minlength="1" maxlength="8"
                               inputmode="numeric" autocomplete="off" placeholder="Masukkan Zone ID"
                               value="<?= htmlspecialchars((string)($_GET['zone'] ?? '')) ?>">
                        <?php endif; ?>
                    </div>
                </div>
                <?php else: ?>
                <div>
                    <label class="tu-label" for="tuTarget">User ID / ID akun</label>
                    <input id="tuTarget" name="target" class="tu-input" required minlength="3" maxlength="40"
                           inputmode="numeric" autocomplete="off" placeholder="Masukkan User ID"
                           value="<?= htmlspecialchars((string)($_GET['target'] ?? '')) ?>">
                </div>
                <?php endif; ?>

                <div>
                    <label class="tu-label" for="tuWa">Nomor WhatsApp</label>
                    <div class="tu-wa">
                        <span class="tu-wa-prefix" aria-hidden="true">+62</span>
                        <input id="tuWa" name="wa" type="tel" class="tu-input tu-input--wa" required
                               inputmode="numeric" maxlength="16" autocomplete="tel" placeholder="81234567890">
                    </div>
                    <p class="tu-help">Masukkan nomor tanpa angka 0 atau 62 di awal (contoh: 81234567890)</p>
                </div>
            </div>
        </div>

        <footer class="tu-foot">
            <div class="tu-foot-total">
                <p>Total Pembayaran</p>
                <b id="tuTotal">Rp <?= number_format((float)$first['price'], 0, ',', '.') ?></b>
            </div>
            <button type="submit" class="tu-buy" id="tuBuy">Beli Sekarang <span aria-hidden="true">&rarr;</span></button>
        </footer>
    </form>
</section>

<script>
(function () {
    var panel = document.getElementById('tuPanel');
    if (!panel) return;
    var grid = document.getElementById('tuItems');
    var cards = Array.prototype.slice.call(grid.querySelectorAll('.tu-item'));
    var regionPills = Array.prototype.slice.call(document.querySelectorAll('#tuRegions .tu-pill'));
    var catPills = Array.prototype.slice.call(document.querySelectorAll('#tuCats .tu-pill'));
    var totalEl = document.getElementById('tuTotal');
    var emptyEl = document.getElementById('tuEmpty');
    var regionInput = document.getElementById('tuRegionInput');
    var buyBtn = document.getElementById('tuBuy');
    var form = document.getElementById('tuForm');

    var initSku = panel.getAttribute('data-init-sku') || '';
    var initRegion = panel.getAttribute('data-init-region') || '';
    var checked = grid.querySelector('input[type=radio]:checked');
    var startCard = (initSku !== '' && checked) ? checked.closest('.tu-item') : null;
    var activeRegion = startCard ? startCard.getAttribute('data-region')
        : (initRegion || (regionPills.length ? regionPills[0].getAttribute('data-region') : ''));
    var activeCat = startCard ? startCard.getAttribute('data-cat')
        : (catPills.length ? catPills[0].getAttribute('data-cat') : '');
    var activeCard = null;

    // Samakan pill dengan kartu yang sudah terpilih dari server.
    regionPills.forEach(function (p) {
        var on = p.getAttribute('data-region') === activeRegion;
        p.classList.toggle('is-active', on);
        p.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    catPills.forEach(function (p) {
        var on = p.getAttribute('data-cat') === activeCat;
        p.classList.toggle('is-active', on);
        p.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    if (startCard && regionInput) regionInput.value = activeRegion;

    function fmt(n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID'); }

    function visibleCards() {
        return cards.filter(function (c) {
            var okR = !activeRegion || c.getAttribute('data-region') === activeRegion;
            var okC = !activeCat || c.getAttribute('data-cat') === activeCat;
            return okR && okC;
        });
    }

    function selectCard(card) {
        if (!card) return;
        cards.forEach(function (c) { c.classList.toggle('is-selected', c === card); });
        var radio = card.querySelector('input[type=radio]');
        if (radio) radio.checked = true;
        activeCard = card;
        totalEl.textContent = fmt(card.getAttribute('data-price'));
        if (buyBtn) buyBtn.disabled = false;
    }

    function paint() {
        var vis = visibleCards();
        cards.forEach(function (c) {
            var show = vis.indexOf(c) !== -1;
            c.hidden = !show;
        });
        emptyEl.hidden = vis.length !== 0;
        if (buyBtn) buyBtn.disabled = vis.length === 0;

        var keep = vis.indexOf(activeCard) !== -1 ? activeCard : vis[0] || null;
        activeCard = null;
        if (keep) selectCard(keep);
        else if (totalEl) totalEl.textContent = 'Rp 0';
    }

    function setActive(list, btn, attr) {
        list.forEach(function (p) {
            var on = p === btn;
            p.classList.toggle('is-active', on);
            p.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    }

    // Kalau kategori terpilih kosong pada region baru, pindah ke kategori
    // pertama yang punya item di region tersebut.
    function ensureCategory() {
        if (!catPills.length || !regionPills.length) return;
        var has = cards.some(function (c) {
            return c.getAttribute('data-region') === activeRegion && c.getAttribute('data-cat') === activeCat;
        });
        if (has) return;
        for (var i = 0; i < catPills.length; i++) {
            var cat = catPills[i].getAttribute('data-cat');
            if (cards.some(function (c) { return c.getAttribute('data-region') === activeRegion && c.getAttribute('data-cat') === cat; })) {
                activeCat = cat;
                setActive(catPills, catPills[i], 'data-cat');
                return;
            }
        }
    }

    regionPills.forEach(function (pill) {
        pill.addEventListener('click', function () {
            activeRegion = pill.getAttribute('data-region');
            setActive(regionPills, pill, 'data-region');
            if (regionInput) regionInput.value = activeRegion;
            ensureCategory();
            paint();
        });
    });

    catPills.forEach(function (pill) {
        pill.addEventListener('click', function () {
            activeCat = pill.getAttribute('data-cat');
            setActive(catPills, pill, 'data-cat');
            paint();
        });
    });

    grid.addEventListener('change', function (e) {
        if (e.target && e.target.type === 'radio') {
            selectCard(e.target.closest('.tu-item'));
        }
    });

    if (form) {
        form.addEventListener('submit', function (e) {
            if (!activeCard) { e.preventDefault(); return; }
            if (regionInput) regionInput.value = activeRegion;
        });
    }

    paint();
})();
</script>
        <?php
    }
}
