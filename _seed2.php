<?php
/**
 * Penyemai sekali pakai untuk API Key PG ShopeePay Merchant.
 * Dipanggil sekali, lalu berkas ini dihapus dari repo dan server.
 */
$token = 'seed2-4b7e11d9c2';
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
