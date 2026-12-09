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
     * Buat tagihan PG Otomatis. Mengembalikan array hasil baku.
     */
    function arb_create_bill($referenceId, $amount, array $customer, $description = '', $channel = null, $channelCode = null) {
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
    function arb_bill_status($referenceId) {
        $ref = rawurlencode((string)$referenceId);
        $r = arb_get('/api/v1/payments/' . $ref, [], 'pg');
        if (!$r['ok'] || !is_array($r['data'])) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Status tagihan tidak terbaca.', 'bill' => null];
        }
        return ['ok' => true, 'error' => '', 'bill' => $r['data']];
    }
}

// ============================================================
// PENARIKAN SALDO
// ============================================================
if (!function_exists('arb_withdraw_save')) {
    function arb_withdraw_save(array $row) {
        global $conn;
        if (!$conn) return false;
        $ext = mysqli_real_escape_string($conn, (string)($row['id'] ?? $row['reference_id'] ?? ''));
        $amount = (int)($row['amount'] ?? 0);
        $bank = mysqli_real_escape_string($conn, (string)($row['bank_code'] ?? $row['bank'] ?? ''));
        $acc = mysqli_real_escape_string($conn, (string)($row['account_number'] ?? $row['account'] ?? ''));
        $name = mysqli_real_escape_string($conn, mb_substr((string)($row['account_name'] ?? $row['name'] ?? ''), 0, 96));
        $status = mysqli_real_escape_string($conn, strtoupper((string)($row['status'] ?? 'PENDING')));
        $note = mysqli_real_escape_string($conn, mb_substr((string)($row['note'] ?? $row['message'] ?? ''), 0, 255));
        return (bool)mysqli_query($conn, "INSERT INTO arbakti_withdrawals
            (ext_id, amount, bank_code, account_number, account_name, status, note)
            VALUES ('$ext', $amount, '$bank', '$acc', '$name', '$status', '$note')");
    }
}

if (!function_exists('arb_withdrawals')) {
    function arb_withdrawals($limit = 10) {
        global $conn;
        $rows = [];
        $q = mysqli_query($conn, "SELECT * FROM arbakti_withdrawals ORDER BY id DESC LIMIT " . max(1, (int)$limit));
        if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
        return $rows;
    }
}

if (!function_exists('arb_withdraw_create')) {
    /**
     * Minta penarikan saldo PG ke rekening bank.
     * @return array{ok:bool,error:string,data:mixed}
     */
    function arb_withdraw_create($amount, $bankCode, $accountNumber, $accountName) {
        $c = arb_cfg();
        if (!$c['enabled'] || $c['pg_key'] === '') {
            return ['ok' => false, 'error' => 'Kunci Payment Gateway belum diisi.', 'data' => null];
        }
        $amount = (int)round((float)$amount);
        if ($amount < 10000) {
            return ['ok' => false, 'error' => 'Minimal penarikan Rp 10.000.', 'data' => null];
        }
        $bankCode = strtoupper(trim((string)$bankCode));
        $accountNumber = preg_replace('/\D+/', '', (string)$accountNumber);
        $accountName = trim((string)$accountName);
        if ($bankCode === '' || $accountNumber === '' || $accountName === '') {
            return ['ok' => false, 'error' => 'Bank, nomor rekening, dan nama pemilik wajib diisi.', 'data' => null];
        }

        $body = [
            'amount' => $amount,
            'bank_code' => $bankCode,
            'account_number' => $accountNumber,
            'account_name' => $accountName,
        ];
        $r = arb_post('/api/v1/withdrawals', $body, 'pg');
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Penarikan ditolak.', 'data' => $r['data']];
        }
        $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : (is_array($r['data']) ? $r['data'] : []);
        $data += ['amount' => $amount, 'bank_code' => $bankCode, 'account_number' => $accountNumber, 'account_name' => $accountName];
        arb_withdraw_save($data);
        arb_log('withdraw', 'permintaan penarikan ' . $amount, ['bank' => $bankCode]);
        return ['ok' => true, 'error' => '', 'data' => $data];
    }
}

if (!function_exists('arb_withdraw_sync')) {
    /**
     * Selaraskan status penarikan lokal dengan daftar dari Arbakti.
     */
    function arb_withdraw_sync() {
        global $conn;
        if (!$conn) return 0;
        $r = arb_get('/api/v1/withdrawals', [], 'pg');
        if (!$r['ok']) return 0;
        $rows = arb_rows_from($r['data'], ['data', 'withdrawals', 'items', 'result']);
        $n = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $ext = mysqli_real_escape_string($conn, (string)($row['id'] ?? $row['reference_id'] ?? ''));
            if ($ext === '') continue;
            $status = mysqli_real_escape_string($conn, strtoupper((string)($row['status'] ?? 'PENDING')));
            $note = mysqli_real_escape_string($conn, mb_substr((string)($row['note'] ?? $row['message'] ?? ''), 0, 255));
            if (mysqli_query($conn, "UPDATE arbakti_withdrawals SET status='$status', note='$note' WHERE ext_id='$ext'")) {
                if (mysqli_affected_rows($conn) > 0) $n++;
            }
        }
        return $n;
    }
}