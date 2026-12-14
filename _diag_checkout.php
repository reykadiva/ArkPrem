<?php
/**
 * Diagnosa sementara checkout: Premku pay + QRIS Arbakti.
 * Token wajib, berkas dihapus setelah dipakai.
 */
$token = 'diag-checkout-8f42c1';
if (($_GET['k'] ?? '') !== $token) { http_response_code(404); exit; }

header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');
require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/shopee.php';
require __DIR__ . '/includes/premku/client.php';

echo "PHP ", PHP_VERSION, " display_errors=", ini_get('display_errors'), "\n";
echo "buy.php mtime=", date('c', filemtime(__DIR__ . '/buy.php')), " size=", filesize(__DIR__ . '/buy.php'), "\n";
echo "core.php mtime=", date('c', filemtime(__DIR__ . '/core.php')), " client=", date('c', filemtime(__DIR__ . '/includes/premku/client.php')), "\n";
$buyHead = file_get_contents(__DIR__ . '/buy.php', false, null, 0, 6);
echo "buy bytes=", bin2hex($buyHead), "\n";
echo "fn ark_log_system=", function_exists('ark_log_system') ? 'ada' : 'HILANG', " shopee_key len=", strlen(shopee_key()), "\n";

echo "\n=== kolom transactions ===\n";
try {
    $q = mysqli_query($conn, "SHOW COLUMNS FROM transactions");
    $cols = [];
    while ($r = mysqli_fetch_assoc($q)) $cols[] = $r['Field'];
    echo implode(', ', $cols), "\n";
    foreach (['arb_source', 'shopee_trx_id', 'qr_string'] as $need) echo $need, '=', in_array($need, $cols, true) ? 'ada' : 'TIDAK ADA', ' ';
    echo "\n";
} catch (Throwable $e) { echo 'THROW ', $e->getMessage(), "\n"; }

echo "\n=== system_logs terakhir ===\n";
try {
    $q = mysqli_query($conn, "SELECT created_at, category, provider, product, wa, http_code, message FROM system_logs ORDER BY id DESC LIMIT 6");
    if ($q) while ($r = mysqli_fetch_assoc($q)) {
        echo $r['created_at'], ' | ', $r['category'], ' | ', $r['provider'], ' | ', $r['http_code'], ' | ',
             mb_substr((string)$r['message'], 0, 220), "\n";
    }
} catch (Throwable $e) { echo 'THROW ', $e->getMessage(), "\n"; }

echo "\n=== premku profile ===\n";
$p = premku_profile();
echo 'ok=', var_export($p['ok'], true), ' error=', mb_substr((string)$p['error'], 0, 200), ' user=', (string)($p['data']['username'] ?? ''), "\n";

echo "\n=== premku pay (invoice uji 1000) ===\n";
if (($_GET['pay'] ?? '') === '1') {
    $r = premku_api('pay', ['amount' => 1000]);
    echo 'ok=', var_export($r['ok'], true), ' http=', $r['http'], ' error=', mb_substr((string)$r['error'], 0, 200), "\n";
    echo 'raw=', mb_substr((string)$r['raw'], 0, 400), "\n";
} else {
    echo "dilewati (tambah &pay=1)\n";
}

echo "\n=== QRIS Arbakti create (amount 1) ===\n";
if (($_GET['pg'] ?? '') === '1') {
    $payload = json_encode([
        'apikey' => shopee_key(),
        'amount' => 1,
        'description' => 'diag-checkout',
        'callbackUrl' => shopee_callback_url(),
    ]);
    $ch = curl_init(rtrim(shopee_base(), '/') . '/api/v1/payment/shopee/create');
    curl_setopt_array($ch, [
        CURLOPT_POST => 1,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    echo 'http=', $code, ' body=', mb_substr((string)$raw, 0, 500), "\n";
} else {
    echo "dilewati (tambah &pg=1)\n";
}

echo "\n=== error_log tail (relevan) ===\n";
$lf = __DIR__ . '/error_log';
if (is_file($lf)) {
    $fh = fopen($lf, 'rb');
    fseek($fh, max(0, filesize($lf) - 20000));
    $tail = (string)fread($fh, 20000);
    fclose($fh);
    $keep = [];
    foreach (explode("\n", $tail) as $line) {
        if (preg_match('/buy\.php|Fatal|Uncaught|Premku|shopee|checkout|system_logs/', $line, $m)) $keep[] = $line;
    }
    echo implode("\n", array_slice($keep, -25)), "\n";
} else {
    echo "error_log tidak ada\n";
}
