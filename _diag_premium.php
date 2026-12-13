<?php
/**
 * Diagnosa sementara untuk masalah katalog Akun Premium.
 * Dihapus lagi setelah dipakai. Akses butuh token di query.
 */
$token = 'diag-9f3c1a7b62d84e05';
if (($_GET['k'] ?? '') !== $token) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require_once __DIR__ . '/includes/manual_products.php';

echo "PHP ", PHP_VERSION, "\n";
echo "display_errors=", ini_get('display_errors'), " log_errors=", ini_get('log_errors'), "\n";
echo "output_buffering=", var_export(ini_get('output_buffering'), true), " error_log=", ini_get('error_log'), "\n";
echo "max_execution_time=", ini_get('max_execution_time'), " memory_limit=", ini_get('memory_limit'), "\n\n";

echo "=== services columns ===\n";
try {
    $q = mysqli_query($conn, "SHOW COLUMNS FROM services");
    $cols = [];
    while ($r = mysqli_fetch_assoc($q)) $cols[] = $r['Field'];
    echo implode(', ', $cols), "\n";
} catch (Throwable $e) {
    echo "THROW ", get_class($e), ": ", $e->getMessage(), "\n";
}

echo "\n=== manual rows appspremium ===\n";
try {
    $rows = ark_manual_products_for('appspremium');
    echo count($rows), " rows\n";
    foreach ($rows as $r) {
        echo '  #', $r['id'] ?? '?', ' ', $r['name'] ?? '?', ' buyer=', var_export($r['price_buyer'] ?? null, true), "\n";
    }
} catch (Throwable $e) {
    echo "THROW ", get_class($e), ": ", $e->getMessage(), "\n";
    echo $e->getFile(), ':', $e->getLine(), "\n";
}

echo "\n=== render manual ===\n";
try {
    ob_start();
    ark_render_manual_products('appspremium');
    $html = (string)ob_get_clean();
    echo "render ok ", strlen($html), " bytes\n";
} catch (Throwable $e) {
    while (ob_get_level() > 0) @ob_end_clean();
    echo "THROW ", get_class($e), ": ", $e->getMessage(), "\n";
    echo $e->getFile(), ':', $e->getLine(), "\n";
}

echo "\n=== premku api dengan kunci tersimpan ===\n";
$key = (string)ark_setting('api_key', '');
echo 'kunci panjang=', strlen($key), ' prefix=', substr($key, 0, 4), ' suffix=', substr($key, -4), "\n";

function diag_http($url, $payload, array $headers, $method = 'POST') {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$code, is_string($raw) ? $raw : '', $err];
}

$json = ['Content-Type: application/json'];

$variants = [
    'body api_key /api/products'      => ['https://premku.com/api/products', ['api_key' => $key], $json],
    'bearer /api/products'            => ['https://premku.com/api/products', ['api_key' => ''], array_merge($json, ['Authorization: Bearer ' . $key])],
    'body api_key /api/profile'       => ['https://premku.com/api/profile', ['api_key' => $key], $json],
    'bearer /api/profile'             => ['https://premku.com/api/profile', [], array_merge($json, ['Authorization: Bearer ' . $key])],
    'x-access-token /api/profile'     => ['https://premku.com/api/profile', [], array_merge($json, ['X-Access-Token: ' . $key])],
    'body access_token /api/profile'  => ['https://premku.com/api/profile', ['access_token' => $key], $json],
    'token /api/profile'              => ['https://premku.com/api/profile', ['token' => $key], $json],
];

foreach ($variants as $label => $v) {
    [$code, $body, $err] = diag_http($v[0], $v[1], $v[2]);
    $short = preg_replace('/\s+/', ' ', substr($body, 0, 180));
    echo str_pad($label, 34), ' HTTP ', $code, ' ', $err !== '' ? 'ERR ' . $err : $short, "\n";
}

echo "\n=== requestAPI('products') hasil nyata ===\n";
$res = requestAPI('products', []);
if (is_array($res)) {
    echo 'success=', var_export($res['success'] ?? null, true), ' jumlah=', isset($res['products']) && is_array($res['products']) ? count($res['products']) : 'n/a', "\n";
    echo 'kunci=', implode(',', array_slice(array_keys($res), 0, 8)), "\n";
    if (isset($res['products'][0])) echo 'contoh=', substr(json_encode($res['products'][0]), 0, 200), "\n";
} else {
    echo "bukan array\n";
}

echo "\n=== error_log tail ===\n";
$logCandidates = [__DIR__ . '/error_log', dirname(__DIR__) . '/error_log'];
foreach ($logCandidates as $lf) {
    if (!is_file($lf)) { echo "tidak ada: $lf\n"; continue; }
    $size = filesize($lf);
    $fh = fopen($lf, 'rb');
    fseek($fh, max(0, $size - 6000));
    $tail = fread($fh, 6000);
    fclose($fh);
    echo "--- $lf (", $size, " byte) ---\n", $tail, "\n";
}

echo "\n=== setting relevan ===\n";
foreach (['api_key', 'premku_base', 'wa_template_manual_order', 'nomor_admin'] as $k) {
    $v = (string)ark_setting($k, '');
    echo $k, ' = ', $k === 'api_key' ? 'len:' . strlen($v) : substr($v, 0, 120), "\n";
}
