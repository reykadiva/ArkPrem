<?php
/**
 * ====================================================================
 * ArkPrem - PAYMENT GATEWAY MANDIRI
 * ====================================================================
 * Kontrak JSON sederhana supaya kredensial PG milik admin sendiri bisa
 * dipakai untuk membuat tagihan dan menerima callback pembayaran.
 *
 * Buat tagihan : POST {base}{pg_create_path}
 *   {"reference_id","amount","channel","customer":{"name","phone"},
 *    "description","callback_url","expires_in_hours","partner_id"}
 * Cek tagihan  : GET {base}{pg_status_path} dengan {ref} diganti referensi
 *
 * Header keluar:
 *   Authorization: Bearer {api_key}   (atau X-Api-Key, sesuai pg_auth_mode)
 *   X-Partner-Id: {partner_id}
 *   X-Timestamp + X-Signature: sha256=HMAC_SHA256(secret, timestamp + "." + body)
 *
 * Callback masuk: POST /webhook.php?source=pg
 *   X-Signature: sha256=HMAC_SHA256(webhook_secret, timestamp + "." + raw)
 *   atau header X-Callback-Token berisi webhook secret apa adanya.
 * ====================================================================
 */

if (!defined('ARB_PG_LOADED')) {
    define('ARB_PG_LOADED', true);
}

if (!function_exists('arb_pg_cfg')) {
    function arb_pg_cfg($fresh = false) {
        static $cfg = null;
        if ($fresh || $cfg === null) {
            $base = rtrim(trim((string)ark_setting('pg_base', '')), '/');
            $create = trim((string)ark_setting('pg_create_path', '/v1/payments'));
            $status = trim((string)ark_setting('pg_status_path', '/v1/payments/{ref}'));
            $auth = (string)ark_setting('pg_auth_mode', 'bearer');
            if (!in_array($auth, ['bearer', 'x-api-key', 'none'], true)) $auth = 'bearer';
            $cfg = [
                'enabled' => ark_setting('pg_enabled', '0') === '1',
                'provider' => trim((string)ark_setting('pg_provider', 'generic')),
                'base' => $base,
                'partner' => trim((string)ark_setting('pg_partner_id', '')),
                'api_key' => trim((string)ark_setting('pg_api_key', '')),
                'secret' => trim((string)ark_setting('pg_secret', '')),
                'webhook_secret' => trim((string)ark_setting('pg_webhook_secret', '')),
                'auth' => $auth,
                'sign' => ark_setting('pg_sign_mode', 'hmac') === 'none' ? 'none' : 'hmac',
                'channel' => strtoupper((string)ark_setting('pg_channel', 'QRIS')),
                'create_path' => $create !== '' ? $create : '/v1/payments',
                'status_path' => $status !== '' ? $status : '/v1/payments/{ref}',
                'expiry' => max(1, min(720, (int)ark_setting('pg_expiry_hours', '24'))),
                'timeout' => max(5, min(60, (int)ark_setting('pg_timeout', '25'))),
            ];
            $cfg['verify_ssl'] = stripos($cfg['base'], 'http://') !== 0;
        }
        return $cfg;
    }
}

if (!function_exists('arb_own_pg_ready')) {
    /** PG mandiri siap dipakai kalau aktif, base URL dan kuncinya terisi. */
    function arb_own_pg_ready() {
        $c = arb_pg_cfg();
        return $c['enabled'] && $c['base'] !== '' && ($c['api_key'] !== '' || $c['partner'] !== '');
    }
}

if (!function_exists('arb_pg_callback_url')) {
    function arb_pg_callback_url() {
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') $host = 'arkprem.web.id';
        $https = function_exists('ark_is_https') ? ark_is_https() : true;
        return ($https ? 'https' : 'http') . '://' . $host . '/webhook.php?source=pg';
    }
}

if (!function_exists('arb_pg_request')) {
    /**
     * Panggilan HTTP ke PG mandiri. Balasan baku sama dengan arb_request().
     */
    function arb_pg_request($method, $path, $body = null, array $query = []) {
        $c = arb_pg_cfg();
        $out = ['ok' => false, 'status' => 0, 'data' => null, 'error' => '', 'raw' => ''];

        if ($c['base'] === '') {
            $out['error'] = 'Base URL Payment Gateway belum diisi.';
            return $out;
        }

        $url = $c['base'] . '/' . ltrim((string)$path, '/');
        if (!empty($query)) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);

        $payload = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) $payload = '';

        $ts = (string)time();
        $headers = [
            'Accept: application/json',
            'User-Agent: ArkPrem/1.0 (+https://arkprem.web.id)',
        ];
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        if ($c['partner'] !== '') $headers[] = 'X-Partner-Id: ' . $c['partner'];
        if ($c['api_key'] !== '' && $c['auth'] !== 'none') {
            $headers[] = $c['auth'] === 'x-api-key'
                ? 'X-Api-Key: ' . $c['api_key']
                : 'Authorization: Bearer ' . $c['api_key'];
        }
        if ($c['sign'] === 'hmac' && $c['secret'] !== '') {
            $headers[] = 'X-Timestamp: ' . $ts;
            $headers[] = 'X-Signature: sha256=' . hash_hmac('sha256', $ts . '.' . $payload, $c['secret']);
        }

        $raw = false;
        $status = 0;
        $curlErr = '';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, $c['timeout']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $c['verify_ssl']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $c['verify_ssl'] ? 2 : 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $worthRetry = ($raw === false || $raw === '' || $status === 429 || $status >= 500);
            if (!$worthRetry || $attempt === 3) break;
            arb_log('pg', $method . ' ' . $path . ' diulang', ['attempt' => $attempt, 'status' => $status]);
            usleep(($status === 429 ? 900000 : 350000) * $attempt);
        }

        $out['status'] = $status;
        $out['raw'] = is_string($raw) ? $raw : '';
        if (!is_string($raw) || $raw === '') {
            $out['error'] = $curlErr !== '' ? $curlErr : 'Balasan kosong dari Payment Gateway.';
            arb_log('pg', $method . ' ' . $path . ' gagal', ['status' => $status, 'error' => $out['error']]);
            return $out;
        }

        $json = json_decode($raw, true);
        $out['data'] = $json;
        if (is_array($json)) {
            if (isset($json['error']) && is_array($json['error'])) {
                $out['error'] = (string)($json['error']['message'] ?? $json['error']['code'] ?? 'Permintaan ditolak PG.');
            } elseif (isset($json['error']) && is_scalar($json['error']) && trim((string)$json['error']) !== '') {
                $out['error'] = (string)$json['error'];
            } elseif (isset($json['status']) && $json['status'] === false) {
                $out['error'] = (string)($json['message'] ?? $json['msg'] ?? 'Permintaan ditolak PG.');
            } elseif (isset($json['success']) && $json['success'] === false) {
                $out['error'] = (string)($json['message'] ?? $json['msg'] ?? 'Permintaan ditolak PG.');
            }
        } else {
            $out['error'] = 'Balasan bukan JSON (HTTP ' . $status . ').';
        }

        $out['ok'] = $status >= 200 && $status < 300 && $out['error'] === '';
        if (!$out['ok']) {
            arb_log('pg', $method . ' ' . $path . ' ditolak', [
                'status' => $status,
                'error' => $out['error'],
                'body' => substr($raw, 0, 600),
            ]);
        }
        return $out;
    }
}

if (!function_exists('arb_pg_payload')) {
    /** Ambil objek inti dari balasan PG yang bentuknya bisa berlapis. */
    function arb_pg_payload($data) {
        if (!is_array($data)) return [];
        foreach (['data', 'result', 'payment', 'transaction'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) return $data[$key];
        }
        return $data;
    }
}

if (!function_exists('arb_pg_status')) {
    /** Status PG disamakan dengan status tagihan lokal. */
    function arb_pg_status($value) {
        $s = strtoupper(trim((string)$value));
        $map = [
            'PAID' => 'PAID', 'SUCCESS' => 'PAID', 'SUCCEEDED' => 'PAID', 'SETTLED' => 'PAID',
            'COMPLETED' => 'PAID', 'CAPTURE' => 'PAID', 'ACCEPTED' => 'PAID',
            'EXPIRED' => 'EXPIRED', 'EXPIRE' => 'EXPIRED', 'TIMEOUT' => 'EXPIRED',
            'FAILED' => 'FAILED', 'FAILURE' => 'FAILED', 'DENIED' => 'FAILED', 'DECLINED' => 'FAILED',
            'CANCEL' => 'FAILED', 'CANCELLED' => 'FAILED', 'CANCELED' => 'FAILED', 'VOID' => 'FAILED',
            'ERROR' => 'FAILED', 'STOPPED' => 'FAILED',
        ];
        return $map[$s] ?? 'PENDING';
    }
}

if (!function_exists('arb_pg_action')) {
    /** Arahkan data PG ke bentuk yang dibaca halaman invoice. */
    function arb_pg_action(array $d) {
        $action = [];
        foreach (['qr_string', 'qr_code', 'qr_payload', 'qr_content', 'qris', 'payment_code'] as $key) {
            if (!empty($d[$key]) && is_string($d[$key])) { $action['qr_string'] = $d[$key]; break; }
        }
        foreach (['payment_url', 'checkout_url', 'redirect_url', 'deeplink', 'url'] as $key) {
            if (!empty($d[$key]) && is_string($d[$key])) { $action['redirect_url'] = $d[$key]; break; }
        }
        if (empty($action['qr_string']) && !empty($d['qr']) && is_array($d['qr'])) {
            foreach (['string', 'content', 'payload', 'code'] as $key) {
                if (!empty($d['qr'][$key]) && is_string($d['qr'][$key])) { $action['qr_string'] = $d['qr'][$key]; break; }
            }
        }
        if (!empty($d['account_number']) && is_scalar($d['account_number'])) {
            $action['account_number'] = (string)$d['account_number'];
            $action['bank_code'] = (string)($d['bank_code'] ?? $d['bank'] ?? '');
        }
        if (!empty($d['retail_outlet']) && is_scalar($d['retail_outlet'])) {
            $action['retail_outlet'] = (string)$d['retail_outlet'];
        }
        if (!empty($d['payment_code']) && is_scalar($d['payment_code'])) {
            $action['payment_code'] = (string)$d['payment_code'];
        }
        return $action;
    }
}

if (!function_exists('arb_pg_bill_from')) {
    /** Bentuk tagihan lokal dari balasan PG. */
    function arb_pg_bill_from(array $payload, $referenceId, $amount, $channel) {
        return [
            'id' => (string)($payload['id'] ?? ($payload['trx_id'] ?? ($payload['payment_id'] ?? ''))),
            'reference_id' => (string)$referenceId,
            'channel' => strtoupper((string)($payload['channel'] ?? $channel)),
            'channel_code' => (string)($payload['channel_code'] ?? ''),
            'amount_gross' => (int)(float)($payload['amount'] ?? ($payload['amount_gross'] ?? $amount)),
            'fee' => (int)(float)($payload['fee'] ?? 0),
            'amount_net' => (int)(float)($payload['amount_net'] ?? ($payload['amount'] ?? $amount)),
            'status' => arb_pg_status($payload['status'] ?? 'PENDING'),
            'action' => arb_pg_action($payload),
            'expires_at' => $payload['expires_at'] ?? ($payload['expiry_at'] ?? ($payload['expired_at'] ?? null)),
            'paid_at' => arb_pg_status($payload['status'] ?? '') === 'PAID'
                ? ($payload['paid_at'] ?? date('c'))
                : null,
        ];
    }
}

if (!function_exists('arb_pg_create_bill')) {
    function arb_pg_create_bill($referenceId, $amount, array $customer, $description = '', $channel = null, $channelCode = null) {
        $c = arb_pg_cfg();
        $channel = $channel ?: $c['channel'];
        $body = [
            'reference_id' => (string)$referenceId,
            'amount' => (int)round($amount),
            'channel' => $channel,
            'customer' => ['name' => (string)($customer['name'] ?? 'Customer ArkPrem')],
            'callback_url' => arb_pg_callback_url(),
            'expires_in_hours' => $c['expiry'],
        ];
        if (!empty($customer['phone'])) $body['customer']['phone'] = (string)$customer['phone'];
        if (!empty($customer['email'])) $body['customer']['email'] = (string)$customer['email'];
        if ($description !== '') $body['description'] = $description;
        if ($c['partner'] !== '') $body['partner_id'] = $c['partner'];
        if ($channelCode) $body['channel_code'] = (string)$channelCode;

        $path = str_replace('{ref}', rawurlencode((string)$referenceId), $c['create_path']);
        $r = arb_pg_request('POST', $path, $body);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Tagihan gagal dibuat di Payment Gateway.', 'bill' => null];
        }

        $payload = arb_pg_payload($r['data']);
        if (!$payload) {
            return ['ok' => false, 'error' => 'Balasan Payment Gateway tidak berisi data tagihan.', 'bill' => null];
        }
        if (empty($payload['reference_id'])) $payload['reference_id'] = (string)$referenceId;

        $bill = arb_pg_bill_from($payload, (string)$referenceId, (int)round($amount), $channel);
        arb_payment_save($bill, (string)$referenceId);
        return ['ok' => true, 'error' => '', 'bill' => $bill];
    }
}

if (!function_exists('arb_pg_bill_status')) {
    function arb_pg_bill_status($referenceId) {
        $c = arb_pg_cfg();
        $path = str_replace('{ref}', rawurlencode((string)$referenceId), $c['status_path']);
        $r = arb_pg_request('GET', $path);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Status tagihan tidak terbaca dari Payment Gateway.', 'bill' => null];
        }
        $payload = arb_pg_payload($r['data']);
        if (!$payload) {
            return ['ok' => false, 'error' => 'Balasan Payment Gateway kosong.', 'bill' => null];
        }
        if (empty($payload['reference_id'])) $payload['reference_id'] = (string)$referenceId;
        $bill = arb_pg_bill_from($payload, (string)$referenceId, (int)(float)($payload['amount'] ?? 0), $c['channel']);
        return ['ok' => true, 'error' => '', 'bill' => $bill];
    }
}

if (!function_exists('arb_pg_verify_webhook')) {
    /**
     * Cocokkan tanda tangan callback PG. Signature boleh berbentuk
     * "sha256=..." atau hash mentah; token statis juga diterima.
     */
    function arb_pg_verify_webhook($rawBody, $timestamp = '', $signature = '', $token = '') {
        $c = arb_pg_cfg();
        $secret = $c['webhook_secret'] !== '' ? $c['webhook_secret'] : $c['secret'];
        $token = trim((string)$token);
        if ($secret !== '' && $token !== '' && hash_equals($secret, $token)) return true;

        $signature = trim((string)$signature);
        if ($secret === '' || $signature === '') return false;
        if (stripos($signature, 'sha256=') === 0) $signature = substr($signature, 7);
        $timestamp = trim((string)$timestamp);
        $payload = $timestamp !== '' ? $timestamp . '.' . $rawBody : $rawBody;
        return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
    }
}

if (!function_exists('arb_pg_webhook_event')) {
    /**
     * Terjemahkan status callback PG menjadi event internal Arbakti.
     * Mengembalikan [event, data] siap dipakai arb_webhook_process().
     */
    function arb_pg_webhook_event(array $body) {
        $d = arb_pg_payload($body);
        $ref = '';
        foreach (['reference_id', 'order_id', 'merchant_ref', 'external_id', 'trx_id', 'id'] as $key) {
            if (!empty($d[$key]) && is_scalar($d[$key])) { $ref = trim((string)$d[$key]); break; }
        }
        if ($ref === '') {
            foreach (['reference_id', 'order_id', 'merchant_ref', 'external_id'] as $key) {
                if (!empty($body[$key]) && is_scalar($body[$key])) { $ref = trim((string)$body[$key]); break; }
            }
        }

        $status = arb_pg_status($d['status'] ?? ($body['status'] ?? ($body['transaction_status'] ?? '')));
        $event = [
            'PAID' => 'payment.succeeded',
            'EXPIRED' => 'payment.expired',
            'FAILED' => 'payment.failed',
        ][$status] ?? '';

        $data = [
            'reference_id' => $ref,
            'id' => (string)($d['id'] ?? ($d['trx_id'] ?? '')),
            'status' => $status,
            'amount_gross' => (int)(float)($d['amount'] ?? ($d['amount_gross'] ?? ($d['gross_amount'] ?? 0))),
            'fee' => (int)(float)($d['fee'] ?? 0),
            'amount_net' => (int)(float)($d['amount_net'] ?? ($d['settled_amount'] ?? 0)),
            'channel' => (string)($d['channel'] ?? ''),
            'channel_code' => (string)($d['channel_code'] ?? ''),
            'paid_at' => $d['paid_at'] ?? ($d['settled_at'] ?? date('c')),
        ];

        return $event !== '' ? ['event' => $event, 'ref' => $ref, 'data' => $data] : ['event' => '', 'ref' => $ref, 'data' => $data];
    }
}
