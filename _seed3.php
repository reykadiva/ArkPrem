<?php
/**
 * Penyemai sekali pakai untuk API Key PG ShopeePay Merchant.
 * Dipanggil sekali, lalu berkas ini dihapus dari repo dan server.
 */
$token = 'seed3-91ac77e04b';
if (($_GET['k'] ?? '') !== $token) {
    http_response_code(404);
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/shopee.php';

$key = 'ARB-01519cd29a5bd1112ae088b7fb9dc7f2';
$before = (string)ark_setting('shopee_pg_key', '');
ark_save_setting('shopee_pg_key', $key);
if ((string)ark_setting('shopee_pg_base', '') === '') {
    ark_save_setting('shopee_pg_base', 'https://arbakti.id');
}
$after = (string)ark_setting('shopee_pg_key', '');

echo 'sebelum: ', $before === '' ? '(kosong)' : strlen($before) . ' karakter', "\n";
echo 'sesudah: ', strlen($after), ' karakter, prefix ', substr($after, 0, 4), ', suffix ', substr($after, -4), "\n";
echo 'cocok: ', $after === $key ? 'ya' : 'tidak', "\n";
echo 'base: ', (string)ark_setting('shopee_pg_base', ''), "\n";
echo 'modul: ', function_exists('shopee_create_invoice') ? 'ada' : 'hilang', "\n";
echo 'tabel invoice: ', (function_exists('shopee_table_ready') && shopee_table_ready()) ? 'siap' : 'belum', "\n";
echo 'callback: ', shopee_callback_url(), "\n";
echo 'patch marker: ', (string)ark_setting('ark_schema_patch', ''), "\n";
echo "--- tabel ---\n";
try {
    $q = mysqli_query($conn, "SHOW TABLES LIKE 'shopee_invoices'");
    echo 'jumlah baris: ', $q ? mysqli_num_rows($q) : -1, "\n";
} catch (Throwable $e) {
    echo 'THROW: ', $e->getMessage(), "\n";
}
echo "--- error_log tail ---\n";
$lf = __DIR__ . '/error_log';
if (is_file($lf)) {
    $fh = fopen($lf, 'rb'); fseek($fh, max(0, filesize($lf) - 2500)); echo fread($fh, 2500); fclose($fh);
} else { echo "tidak ada error_log\n"; }

if (($_GET['probe'] ?? '') === '1') {
    echo "--- probe create + cancel ---\n";
    $trx = 'PROBE-' . date('His');
    $r = shopee_create_invoice($trx, 1, 'Probe QRIS ArkPrem, batal otomatis');
    echo 'create: ', !empty($r['ok']) ? 'ok' : 'gagal', ' ', (string)($r['error'] ?? ''), "\n";
    if (!empty($r['ok'])) {
        $inv = $r['invoice'] ?: [];
        echo 'tid: ', (string)($inv['transaction_id'] ?? ''), ' amount: ', (int)($inv['amount'] ?? 0), ' qr: ', substr((string)($inv['qr_string'] ?? ''), 0, 24), "\n";
        $c = shopee_cancel($trx);
        echo 'cancel: ', !empty($c['ok']) ? 'ok' : 'gagal', ' ', (string)($c['error'] ?? ''), "\n";
    }
}
