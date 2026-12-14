<?php
/**
 * ====================================================================
 * ArkPrem - PREMKU: klien API supplier akun premium
 * ====================================================================
 * Terpisah dari Arbakti. Semua komunikasi ke premku.com lewat sini.
 *
 * Premku mengenal dua gaya autentikasi:
 *   1. api_key di body JSON (dipakai saat ini, terbukti 200)
 *   2. access_token / Authorization Bearer (dipakai kalau gaya lama ditolak)
 * Gaya kedua dicoba otomatis hanya ketika server membalas 400/401/403/404.
 * ====================================================================
 */

if (!defined('PREMKU_CLIENT_LOADED')) {
    define('PREMKU_CLIENT_LOADED', true);
}

if (!function_exists('premku_base')) {
    function premku_base() {
        $base = trim((string)ark_setting('premku_base', 'https://premku.com/api/'));
        if ($base === '') $base = 'https://premku.com/api/';
        return rtrim($base, '/') . '/';
    }
}

if (!function_exists('premku_key')) {
    function premku_key() {
        $key = defined('API_KEY') ? (string)API_KEY : '';
        if ($key === '') $key = (string)ark_setting('api_key', '');
        return trim($key);
    }
}

if (!function_exists('premku_http')) {
    /**
     * Satu percobaan HTTP ke premku.
     * @return array{code:int,body:string,error:string}
     */
    function premku_http($url, array $payload, array $headers = []) {
        $out = ['code' => 0, 'body' => '', 'error' => ''];
        if (!function_exists('curl_init')) {
            $out['error'] = 'Ekstensi curl tidak tersedia.';
            return $out;
        }
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Accept: application/json';
        $headers[] = 'User-Agent: ArkPrem/1.0 (+https://arkprem.web.id)';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $out['code'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $out['error'] = (string)curl_error($ch);
        curl_close($ch);
        $out['body'] = is_string($raw) ? $raw : '';
        return $out;
    }
}

if (!function_exists('premku_api')) {
    /**
     * Panggil endpoint premku. $endpoint mis. "products" atau "profile".
     * @return array{ok:bool,data:mixed,error:string,raw:string,http:int}
     */
    function premku_api($endpoint, array $data = []) {
        $out = ['ok' => false, 'data' => null, 'error' => '', 'raw' => '', 'http' => 0];
        $key = premku_key();
        if ($key === '') {
            $out['error'] = 'Kunci API premku belum diisi.';
            if (function_exists('ark_log_system')) {
                ark_log_system('Akun Premium - Premku', $out['error'], [
                    'provider' => 'Premku', 'event' => 'api.key',
                ]);
            }
            return $out;
        }

        $url = premku_base() . ltrim((string)$endpoint, '/');
        $attempts = [
            ['payload' => ['api_key' => $key], 'headers' => []],
            ['payload' => ['access_token' => $key], 'headers' => ['Authorization: Bearer ' . $key]],
        ];

        $last = null;
        foreach ($attempts as $index => $attempt) {
            $payload = $attempt['payload'] + $data;
            $res = premku_http($url, $payload, $attempt['headers']);
            $last = $res;
            $json = json_decode($res['body'], true);
            $retryable = in_array($res['code'], [400, 401, 403, 404], true);

            if (is_array($json)) {
                $rejected = (isset($json['status']) && $json['status'] === false)
                    || (isset($json['success']) && $json['success'] === false)
                    || !empty($json['error']);
                if (!$rejected && $res['code'] >= 200 && $res['code'] < 300) {
                    $out['ok'] = true;
                    $out['data'] = $json;
                    $out['raw'] = $res['body'];
                    $out['http'] = $res['code'];
                    return $out;
                }
                if ($index === 0 && $retryable) continue;
                $out['data'] = $json;
                $out['raw'] = $res['body'];
                $out['http'] = $res['code'];
                $msg = $json['message'] ?? ($json['msg'] ?? '');
                if ($msg === '' && !empty($json['error'])) {
                    $msg = is_array($json['error']) ? ($json['error']['message'] ?? '') : $json['error'];
                }
                $out['error'] = $msg !== '' ? (string)$msg : 'Permintaan ditolak premku (HTTP ' . $res['code'] . ').';
                return $out;
            }

            if ($index === 0 && $retryable) continue;
            break;
        }

        $out['http'] = $last['code'] ?? 0;
        $out['raw'] = $last['body'] ?? '';
        if (function_exists('ark_log_system')) {
            ark_log_system('Akun Premium - Premku', $out['error'] !== '' ? $out['error'] : 'Permintaan API gagal.', [
                'provider' => 'Premku', 'event' => 'api.' . $endpoint,
                'http' => (int)$out['http'], 'extra' => ['endpoint' => $endpoint],
            ]);
        }
        if ($out['error'] === '') {
            if (($last['error'] ?? '') !== '') {
                $out['error'] = 'Gagal menghubungi premku: ' . $last['error'];
            } elseif (($last['body'] ?? '') === '') {
                $out['error'] = 'Balasan kosong dari premku.';
            } else {
                $out['error'] = 'Balasan premku bukan JSON (HTTP ' . ($last['code'] ?? 0) . ').';
            }
        }
        return $out;
    }
}

if (!function_exists('premku_products')) {
    /**
     * Katalog produk premku dalam bentuk siap pakai.
     * @return array{ok:bool,products:array,error:string,http:int}
     */
    function premku_products() {
        $res = premku_api('products');
        $out = ['ok' => false, 'products' => [], 'error' => '', 'http' => (int)($res['http'] ?? 0)];
        if (!$res['ok']) {
            $out['error'] = $res['error'];
            return $out;
        }
        $data = $res['data'];
        $rows = [];
        if (is_array($data)) {
            foreach (['products', 'data', 'items', 'result'] as $key) {
                if (isset($data[$key]) && is_array($data[$key]) && $data[$key] !== []) { $rows = $data[$key]; break; }
            }
            if ($rows === [] && function_exists('array_is_list') && array_is_list($data)) $rows = $data;
        }
        $products = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $products[] = $row;
        }
        $out['ok'] = true;
        $out['products'] = $products;
        if ($products === []) $out['error'] = 'Premku mengirim katalog kosong.';
        return $out;
    }
}

if (!function_exists('premku_profile')) {
    function premku_profile() {
        $res = premku_api('profile');
        if (!$res['ok']) return ['ok' => false, 'error' => $res['error'], 'data' => []];
        $data = is_array($res['data']) ? $res['data'] : [];
        if (isset($data['data']) && is_array($data['data'])) $data = $data['data'];
        return ['ok' => true, 'error' => '', 'data' => $data];
    }
}
