<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: saldo, tagihan, channel, penarikan
 * ====================================================================
 */

// ============================================================
// SALDO & TAGIHAN
// ============================================================
if (!function_exists('arb_balance')) {
    function arb_balance() {
        $r = arb_get('/api/v1/balance', [], 'pg');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Gagal membaca saldo.', 'pending' => 0, 'on_hold' => 0, 'available' => 0];
        }
        $d = $r['data'];
        return [
            'ok' => true,
            'error' => '',
            'pending' => (int)($d['pending'] ?? 0),
            'on_hold' => (int)($d['on_hold'] ?? 0),
            'available' => (int)($d['available'] ?? 0),
            'request_id' => $r['request_id'],
        ];
    }
}

if (!function_exists('arb_whoami')) {
    function arb_whoami() {
        $r = arb_get('/api/v1/whoami');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Gagal membaca profil.', 'data' => []];
        }
        return ['ok' => true, 'error' => '', 'data' => is_array($r['data']['data'] ?? null) ? $r['data']['data'] : $r['data']];
    }
}

if (!function_exists('arb_channels')) {
    function arb_channels() {
        $r = arb_get('/api/v1/payment-channels', [], 'pg');
        if (!$r['ok'] || !isset($r['data']['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Gagal membaca channel.', 'items' => []];
        }
        return ['ok' => true, 'error' => '', 'items' => (array)$r['data']['data']];
    }
}

if (!function_exists('arb_datetime')) {
    function arb_datetime($value) {
        if (!$value) return null;
        $ts = strtotime((string)$value);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}

if (!function_exists('arb_payment_save')) {
    function arb_payment_save(array $bill, $trxLocal = '') {
        global $conn;
        $ref = (string)($bill['reference_id'] ?? '');
        if ($ref === '') return false;
        $ext = mysqli_real_escape_string($conn, (string)($bill['id'] ?? ''));
        $rf = mysqli_real_escape_string($conn, $ref);
        $tl = mysqli_real_escape_string($conn, (string)$trxLocal);
        $ch = mysqli_real_escape_string($conn, (string)($bill['channel'] ?? ''));
        $cc = mysqli_real_escape_string($conn, (string)($bill['channel_code'] ?? ''));
        $gross = (int)($bill['amount_gross'] ?? 0);
        $fee = (int)($bill['fee'] ?? 0);
        $net = (int)($bill['amount_net'] ?? 0);
        $st = mysqli_real_escape_string($conn, strtoupper((string)($bill['status'] ?? 'PENDING')));
        $action = mysqli_real_escape_string($conn, json_encode($bill['action'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $exp = arb_datetime($bill['expires_at'] ?? null);
        $expSql = $exp ? "'$exp'" : 'NULL';
        $paid = arb_datetime($bill['paid_at'] ?? null);
        $paidSql = $paid ? "'$paid'" : 'NULL';
        $settled = arb_datetime($bill['settled_at'] ?? null);
        $settledSql = $settled ? "'$settled'" : 'NULL';

        $sql = "INSERT INTO arbakti_payments
                (reference_id, ext_id, trx_local, channel, channel_code, amount_gross, fee, amount_net, status, action, expires_at, paid_at, settled_at)
                VALUES ('$rf','$ext','$tl','$ch','$cc',$gross,$fee,$net,'$st','$action',$expSql,$paidSql,$settledSql)
                ON DUPLICATE KEY UPDATE
                    ext_id=VALUES(ext_id), trx_local=IF(VALUES(trx_local)<>'', VALUES(trx_local), trx_local),
                    channel=VALUES(channel), channel_code=VALUES(channel_code), amount_gross=VALUES(amount_gross),
                    fee=VALUES(fee), amount_net=VALUES(amount_net), status=VALUES(status), action=VALUES(action),
                    expires_at=VALUES(expires_at), paid_at=VALUES(paid_at), settled_at=VALUES(settled_at)";
        return mysqli_query($conn, $sql) ? true : false;
    }
}

if (!function_exists('arb_payment_find')) {
    function arb_payment_find($referenceId) {
        global $conn;
        $ref = mysqli_real_escape_string($conn, (string)$referenceId);
        $q = mysqli_query($conn, "SELECT * FROM arbakti_payments WHERE reference_id='$ref' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_create_bill')) {
    /**
     * Buat tagihan. PG mandiri dipakai lebih dulu; kalau kredensialnya belum
     * lengkap, tagihan jatuh ke PG internal Arbakti supaya checkout tetap jalan.
     */
    function arb_create_bill($referenceId, $amount, array $customer, $description = '', $channel = null, $channelCode = null) {
        if (arb_own_pg_ready()) {
            return arb_pg_create_bill($referenceId, $amount, $customer, $description, $channel, $channelCode);
        }

        $c = arb_cfg();
        $channel = $channel ?: $c['channel'];
        $body = [
            'reference_id' => (string)$referenceId,
            'amount' => (int)round($amount),
            'channel' => $channel,
            'customer' => [
                'name' => (string)($customer['name'] ?? 'Customer ArkPrem'),
            ],
            'expires_in_hours' => $c['expiry'],
        ];
        if (!empty($customer['email'])) $body['customer']['email'] = (string)$customer['email'];
        if (!empty($customer['phone'])) $body['customer']['phone'] = (string)$customer['phone'];
        if ($channelCode === null && $channel !== 'QRIS' && $c['bank'] !== '') $channelCode = $c['bank'];
        if ($channelCode) $body['channel_code'] = (string)$channelCode;
        if ($description !== '') $body['description'] = $description;

        $r = arb_post('/api/v1/payments', $body, 'pg');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Tagihan gagal dibuat.', 'bill' => null];
        }
        $bill = $r['data'];
        if (!isset($bill['reference_id'])) $bill['reference_id'] = (string)$referenceId;
        arb_payment_save($bill, (string)$referenceId);
        return ['ok' => true, 'error' => '', 'bill' => $bill];
    }
}

if (!function_exists('arb_bill_status')) {
    /** Status tagihan: PG mandiri kalau aktif, kalau tidak ke Arbakti. */
    function arb_bill_status($referenceId) {
        if (arb_own_pg_ready()) {
            return arb_pg_bill_status($referenceId);
        }
        $ref = rawurlencode((string)$referenceId);
        $r = arb_get('/api/v1/payments/' . $ref, [], 'pg');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Status tagihan tidak terbaca.', 'bill' => null];
        }
        return ['ok' => true, 'error' => '', 'bill' => $r['data']];
    }
}
