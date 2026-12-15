<?php
require __DIR__ . '/config.php';
require __DIR__ . '/core.php';

// Query TikTok Followers yang bermasalah
$q = mysqli_query($conn, "
    SELECT 
        ext_id, name, brand, category,
        price_modal, price_reseller, price_buyer,
        price_manual_reseller, price_manual_buyer,
        ROUND((price_reseller / NULLIF(price_modal, 0)), 4) as ratio_reseller,
        ROUND((price_buyer / NULLIF(price_modal, 0)), 4) as ratio_buyer
    FROM arbakti_products
    WHERE source = 'sosmed'
      AND brand = 'TikTok'
      AND name LIKE '%Followers%'
      AND (ext_id IN ('44578', '44577', '44576') 
           OR name LIKE '%Max 10K%' 
           OR name LIKE '%Max 13K%' 
           OR name LIKE '%Max 20K%')
    ORDER BY price_modal ASC
");

echo "=== TikTok Followers Pricing Audit ===\n\n";
while ($r = mysqli_fetch_assoc($q)) {
    echo "Service ID: {$r['ext_id']}\n";
    echo "Name: {$r['name']}\n";
    echo "Modal: Rp " . number_format($r['price_modal'], 0, ',', '.') . "\n";
    echo "Reseller: Rp " . number_format($r['price_reseller'], 0, ',', '.') . " (ratio: {$r['ratio_reseller']})\n";
    echo "Buyer: Rp " . number_format($r['price_buyer'], 0, ',', '.') . " (ratio: {$r['ratio_buyer']})\n";
    echo "Manual Override Reseller: " . ($r['price_manual_reseller'] ? 'Rp ' . number_format($r['price_manual_reseller'], 0, ',', '.') : 'NULL') . "\n";
    echo "Manual Override Buyer: " . ($r['price_manual_buyer'] ? 'Rp ' . number_format($r['price_manual_buyer'], 0, ',', '.') : 'NULL') . "\n";
    
    // Cek anomali
    if ($r['price_reseller'] < $r['price_modal']) {
        echo "⚠️ ANOMALI: Harga reseller di BAWAH modal!\n";
    }
    if ($r['price_buyer'] < $r['price_modal']) {
        echo "⚠️ ANOMALI: Harga buyer di BAWAH modal!\n";
    }
    echo "\n";
}

// Query semua produk dengan harga di bawah modal
echo "\n=== All Products with Price Below Modal ===\n\n";
$q2 = mysqli_query($conn, "
    SELECT source, brand, COUNT(*) as count
    FROM arbakti_products
    WHERE price_reseller < price_modal OR price_buyer < price_modal
    GROUP BY source, brand
    ORDER BY source, count DESC
");

$total = 0;
while ($r = mysqli_fetch_assoc($q2)) {
    echo "{$r['source']} - {$r['brand']}: {$r['count']} produk\n";
    $total += (int)$r['count'];
}
echo "\nTotal produk bermasalah: $total\n";

// Tampilkan konfigurasi markup aktif
echo "\n=== Current Markup Configuration ===\n\n";
$pricing = ark_arbakti_pricing();
echo "Top Up Reseller: {$pricing['topup']['reseller']}%\n";
echo "Top Up Buyer: {$pricing['topup']['buyer']}%\n";
echo "Sosmed Reseller: {$pricing['sosmed']['reseller']}%\n";
echo "Sosmed Buyer: {$pricing['sosmed']['buyer']}%\n";
echo "Round: {$pricing['round']}\n";
