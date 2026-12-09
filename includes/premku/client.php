<?php
/**
 * ====================================================================
 * ArkPrem - PREMKU: klien API supplier akun premium
 * ====================================================================
 * Terpisah dari Arbakti. Semua komunikasi ke premku.com lewat sini.
 * ====================================================================
 */

if (!function_exists('premku_base')) {
    function premku_base() {
        $base = trim((string)ark_setting('premku_base', 'https://premku.com/api/'));
        return rtrim($base, '/') . '/';
    }
}

if (!function_exists('premku_api')) {
    /**
     * Panggil endpoint premku. $endpoint mis. "product" atau "order".
     * @return array{ok:bool,data:mixed,error:string,raw:string}
     */
    function premku_api($endpoint, array $data = []) {
        $out = ['ok' => false, 'data' => null, 'error' => '', 'raw' => ''];
        $key = defined('API_KEY') ? (string)API_KEY : (string)ark_setting('api_key', '');
        if ($key === '') {
            $out['error'] = 'Kunci API premku belum diisi.';
            return $out;
        }
        $data['api_key'] = $key;

        $ch = curl_init(premku_base() . ltrim((string)$endpoint, '/'));
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        $out['raw'] = is_string($raw) ? $raw : '';
        if ($raw === false || $raw === '') {
            $out['error'] = $err !== '' ? $err : 'Balasan kosong dari premku.';
            return $out;
        }
        $json = json_decode((string)$raw, true);
        if (!is_array($json)) {
            $out['error'] = 'Balasan premku bukan JSON.';
            return $out;
        }
        $out['data'] = $json;
        if (isset($json['status']) && $json['status'] === false) {
            $out['error'] = (string)($json['message'] ?? $json['msg'] ?? 'Permintaan ditolak premku.');
            return $out;
        }
        if (isset($json['error']) && $json['error']) {
            $out['error'] = is_array($json['error']) ? (string)($json['error']['message'] ?? 'Kesalahan premku.') : (string)$json['error'];
            return $out;
        }
        $out['ok'] = true;
        return $out;
    }
}