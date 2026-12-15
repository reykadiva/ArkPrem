<?php
/**
 * Debug endpoint minimal untuk test pay-arbakti.php
 * Upload ke: web/debug-invoice.php
 * Akses: https://arkprem.web.id/debug-invoice.php?trx=SMD-261215-AADE47EF
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('log_errors', '1');

echo "<pre>";
echo "=== DEBUG INVOICE ARBAKTI ===\n\n";

// Load dependencies
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/includes/shopee.php';

$trx = $_GET['trx'] ?? 'SMD-261215-AADE47EF';
echo "Invoice: $trx\n\n";

// Check functions available
echo "Functions check:\n";
echo "- shopee_invoice_find: " . (function_exists('shopee_invoice_find') ? 'YES' : 'NO') . "\n";
echo "- ark_reseller: " . (function_exists('ark_reseller') ? 'YES' : 'NO') . "\n";
echo "- ark_asset: " . (function_exists('ark_asset') ? 'YES' : 'NO') . "\n";
echo "- arb_parse_meta: " . (function_exists('arb_parse_meta') ? 'YES' : 'NO') . "\n\n";

// Get transaction
$current_reseller = ark_reseller();
$reseller_id = $current_reseller ? (int)$current_reseller['id'] : 0;
$scope_sql = $current_reseller
    ? "reseller_id='$reseller_id'"
    : "(reseller_id IS NULL OR role_type='buyer')";

$trx_esc = mysqli_real_escape_string($conn, $trx);
$q = mysqli_query($conn, "SELECT * FROM transactions WHERE trx_local='$trx_esc' AND $scope_sql LIMIT 1");
$d = $q ? mysqli_fetch_assoc($q) : null;

if (!$d) {
    echo "ERROR: Transaction not found or not accessible\n";
    echo "Reseller ID: $reseller_id\n";
    echo "Scope SQL: $scope_sql\n";
    exit;
}

echo "Transaction found:\n";
echo "- ID: {$d['id']}\n";
echo "- Status: {$d['status']}\n";
echo "- arb_source: {$d['arb_source']}\n";
echo "- arb_target: {$d['arb_target']}\n";
echo "- product_name: {$d['product_name']}\n";
echo "- account_data length: " . strlen($d['account_data'] ?? '') . " bytes\n\n";

// Check shopee invoice
$shopee_inv = shopee_invoice_find($trx);
if (!$shopee_inv) {
    echo "ERROR: Shopee invoice not found\n";
    exit;
}

echo "Shopee invoice found:\n";
echo "- status: {$shopee_inv['status']}\n";
echo "- amount: {$shopee_inv['amount']}\n\n";

// Try to include pay-arbakti.php
echo "Attempting to include pay-arbakti.php...\n\n";

$web_name = 'ArkPrem';
$admin_wa_link = '6285267900655';

ob_start();
try {
    require __DIR__ . '/pay-arbakti.php';
    $output = ob_get_clean();
    echo "SUCCESS: pay-arbakti.php loaded\n";
    echo "Output length: " . strlen($output) . " bytes\n";
    
    // Check for errors in output
    if (stripos($output, 'fatal error') !== false) {
        echo "\nFATAL ERROR FOUND IN OUTPUT:\n";
        preg_match('/Fatal error:.*/', $output, $matches);
        echo $matches[0] ?? 'Could not extract error';
    } elseif (stripos($output, 'warning') !== false) {
        echo "\nWARNING FOUND IN OUTPUT:\n";
        preg_match_all('/Warning:.*/', $output, $matches);
        foreach (array_slice($matches[0], 0, 3) as $warn) {
            echo "$warn\n";
        }
    }
} catch (Throwable $e) {
    ob_end_clean();
    echo "EXCEPTION CAUGHT:\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . "\n";
    echo "Line: " . $e->getLine() . "\n\n";
    echo "Stack trace:\n";
    echo $e->getTraceAsString();
}

echo "\n\n=== END DEBUG ===";
echo "</pre>";
