<?php
/**
 * Script darurat untuk fix pricing anomali.
 * PROTECTED: Hanya bisa diakses oleh admin login atau via CLI.
 */

// Blokir akses publik
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    require __DIR__ . '/config.php';
    require __DIR__ . '/core.php';
    
    if (!ark_admin()) {
        http_response_code(403);
        exit('Access denied');
    }
}

if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
    require __DIR__ . '/config.php';
    require __DIR__ . '/core.php';
}

require __DIR__ . '/includes/arbakti/init.php';

echo "=== ArkPrem Pricing Fix & Sync ===\n\n";

// Step 1: Hapus manual override yang menyebabkan harga di bawah modal
echo "[1] Clearing invalid manual price overrides...\n";
$clear = mysqli_query($conn, "
    UPDATE arbakti_products
    SET price_manual_reseller = NULL, price_manual_buyer = NULL
    WHERE price_manual_reseller < price_modal OR price_manual_buyer < price_modal
");
$cleared = mysqli_affected_rows($conn);
echo "    Cleared $cleared invalid manual overrides\n\n";

// Step 2: Fix existing products dengan harga di bawah modal
echo "[2] Recalculating prices for all products...\n";
$sources = ['topup', 'sosmed'];
$fixed = 0;

foreach ($sources as $source) {
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='$source'");
    if (!$q) continue;
    
    $count = 0;
    while ($row = mysqli_fetch_assoc($q)) {
        $modal = (float)$row['price_modal'];
        if ($modal <= 0) continue;
        
        $over = [
            'reseller' => $row['price_manual_reseller'] !== null ? (float)$row['price_manual_reseller'] : null,
            'buyer' => $row['price_manual_buyer'] !== null ? (float)$row['price_manual_buyer'] : null
        ];
        
        $prices = ark_arbakti_prices($source, (string)$row['brand'], $modal, $over);
        $reseller = round((float)$prices['reseller']);
        $buyer = round((float)$prices['buyer']);
        
        // Apply safeguard
        if ($reseller < $modal) $reseller = ceil($modal * 1.05);
        if ($buyer < $modal) $buyer = ceil($modal * 1.10);
        if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
        
        // Update only if changed
        if ($reseller != $row['price_reseller'] || $buyer != $row['price_buyer']) {
            $id = (int)$row['id'];
            mysqli_query($conn, "UPDATE arbakti_products 
                                SET price_reseller=$reseller, price_buyer=$buyer 
                                WHERE id=$id LIMIT 1");
            $count++;
        }
    }
    
    echo "    $source: $count products updated\n";
    $fixed += $count;
}

echo "    Total: $fixed products fixed\n\n";

// Step 3: Sync fresh catalog dari Arbakti API
echo "[3] Syncing catalog from Arbakti API...\n";
$sync = arb_sync_products(['topup', 'sosmed']);

foreach ($sync as $src => $result) {
    if ($result['ok']) {
        echo "    $src: {$result['total']} products, {$result['inserted']} new, {$result['updated']} updated\n";
    } else {
        echo "    $src: ERROR - {$result['error']}\n";
    }
}

// Step 4: Verify no products below modal
echo "\n[4] Final verification...\n";
$check = mysqli_query($conn, "
    SELECT source, COUNT(*) as count 
    FROM arbakti_products 
    WHERE price_reseller < price_modal OR price_buyer < price_modal
    GROUP BY source
");

$issues = 0;
if ($check && mysqli_num_rows($check) > 0) {
    echo "    ⚠️ WARNING: Still found issues:\n";
    while ($r = mysqli_fetch_assoc($check)) {
        echo "       {$r['source']}: {$r['count']} products\n";
        $issues += (int)$r['count'];
    }
} else {
    echo "    ✓ All products have prices >= modal\n";
}

echo "\n=== Sync Complete ===\n";
echo "Cleared: $cleared invalid overrides\n";
echo "Fixed: $fixed products\n";
echo "Issues remaining: $issues\n";
