<?php
/**
 * Render kartu Produk Manual Order untuk satu halaman layanan.
 * Dipanggil dari appspremium.php, topup.php, sosmed.php, dan botwa.php.
 */
if (!function_exists('ark_render_manual_products')) {
    function ark_render_manual_products($placement) {
        if (!function_exists('ark_manual_products_for')) return;
        try {
            $items = ark_manual_products_for($placement);
        } catch (Throwable $e) {
            // Halaman publik tidak boleh ikut mati kalau data manual bermasalah.
            error_log('ark_render_manual_products: ' . $e->getMessage());
            return;
        }
        if (empty($items)) return;

        $wa_template = (string)ark_setting('wa_template_manual_order', '');
        $role_label = ark_role_label(ark_role());
        $web_name = ark_setting('web_name', 'ArkPrem');
        $placement_name = function_exists('ark_service_label') ? ark_service_label($placement) : 'Halaman Layanan';
        ?>
        <style>
        .amp-wrap { max-width: 1120px; margin: 26px auto 0; padding: 0 20px; }
        .amp-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .amp-head h2 { margin: 0; font-size: 17px; font-weight: 800; color: #F5F5F7; }
        .amp-head p { margin: 0; font-size: 11.5px; color: #9A9CA4; font-weight: 600; }
        .amp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 12px; }
        .amp-card { display: flex; flex-direction: column; gap: 8px; padding: 14px; border-radius: 12px; border: 1px solid #323236; background: #1E1E20; }
        .amp-card b { font-size: 13px; font-weight: 800; color: #F5F5F7; }
        .amp-card p { margin: 0; font-size: 11.5px; line-height: 1.55; color: #A1A1AA; }
        .amp-price { font-size: 14px; font-weight: 800; color: #5EEAD4; }
        .amp-cta { display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 34px; padding: 0 12px;
            border-radius: 8px; background: #121417; border: 1px solid #0E9594; color: #5EEAD4; font-size: 11.5px; font-weight: 800; text-decoration: none; }
        .amp-cta:hover { background: rgba(14,149,148,.14); }
        @media (max-width: 560px) { .amp-grid { grid-template-columns: 1fr; } }
        </style>
        <section class="amp-wrap" aria-labelledby="ampTitle">
            <div class="amp-head">
                <h2 id="ampTitle">Layanan Manual</h2>
                <p>Order lewat WhatsApp admin</p>
            </div>
            <div class="amp-grid">
                <?php foreach ($items as $item):
                    $sid = (int)$item['id'];
                    $price = (float)ark_variant_price([
                        'price' => 0,
                        'price_reseller' => $item['price_reseller'] ?? 0,
                        'price_buyer' => $item['price_buyer'] ?? 0,
                        'price_jual' => $item['price_jual'] ?? 0,
                        'order_type' => 'manual',
                    ], ark_role());
                    $price_label = $price > 1 ? 'Rp ' . number_format($price, 0, ',', '.') : 'Harga Custom';
                    $msg = ark_wa_fill($wa_template, [
                        'web_name' => $web_name,
                        'produk' => (string)$item['name'],
                        'paket' => (string)$item['name'],
                        'jenis' => 'Manual Order',
                        'qty' => '1',
                        'role' => $role_label,
                        'harga' => $price_label,
                        'kupon' => '-',
                        'total' => $price_label,
                    ]);
                    $link = ark_wa_link($msg);
                    $desc = trim((string)($item['description'] ?? ''));
                    if ($desc === '-' ) $desc = '';
                    ?>
                <article class="amp-card">
                    <b><?= htmlspecialchars((string)$item['name']) ?></b>
                    <?php if ($desc !== ''): ?><p><?= htmlspecialchars(mb_substr($desc, 0, 120)) ?></p><?php endif; ?>
                    <span class="amp-price"><?= htmlspecialchars($price_label) ?></span>
                    <?php if ($link !== ''): ?>
                    <a class="amp-cta" href="<?= htmlspecialchars($link) ?>" target="_blank" rel="noopener noreferrer">
                        <svg viewBox="0 0 448 512" width="12" height="12" fill="currentColor" aria-hidden="true"><path d="M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157z"/></svg>
                        Order via Admin
                    </a>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
    }
}
