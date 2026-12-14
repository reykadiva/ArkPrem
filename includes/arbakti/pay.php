<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: profil akun produk & order
 * ====================================================================
 * Pembayaran tidak lagi lewat bridge Arbakti. QRIS ditangani
 * includes/shopee.php. Yang tersisa di sini hanya pembacaan profil
 * untuk uji koneksi kunci produk/order.
 * ====================================================================
 */

if (!function_exists('arb_whoami')) {
    function arb_whoami() {
        $r = arb_get('/api/v1/whoami');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Gagal membaca profil.', 'data' => []];
        }
        return ['ok' => true, 'error' => '', 'data' => is_array($r['data']['data'] ?? null) ? $r['data']['data'] : $r['data']];
    }
}

if (!function_exists('arb_datetime')) {
    function arb_datetime($value) {
        if (!$value) return null;
        $ts = strtotime((string)$value);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
