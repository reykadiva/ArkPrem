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
        $ref = mysqli_real_escape_string($conn, mb_substr((string)($row['reference_id'] ?? ''), 0, 80));
        $ext = mysqli_real_escape_string($conn, mb_substr((string)($row['id'] ?? ''), 0, 64));
        $amount = (int)($row['amount'] ?? 0);
        $bank = mysqli_real_escape_string($conn, mb_substr((string)($row['bank_code'] ?? ''), 0, 32));
        $acc = mysqli_real_escape_string($conn, mb_substr((string)($row['account_number'] ?? $row['bank_account'] ?? ''), 0, 64));
        $name = mysqli_real_escape_string($conn, mb_substr((string)($row['account_name'] ?? $row['bank_holder'] ?? ''), 0, 96));
        $status = mysqli_real_escape_string($conn, strtoupper((string)($row['status'] ?? 'REQUESTED')));
        $note = mysqli_real_escape_string($conn, mb_substr((string)($row['failure'] ?? $row['note'] ?? $row['message'] ?? ''), 0, 255));
        return (bool)mysqli_query($conn, "INSERT INTO arbakti_withdrawals
            (reference_id, ext_id, amount, bank_code, account_number, account_name, status, note)
            VALUES ('$ref', '$ext', $amount, '$bank', '$acc', '$name', '$status', '$note')");
    }
}

if (!function_exists('arb_withdraw_by_ref')) {
    /** Cari penarikan lokal lewat reference_id, dipakai supaya tidak dobel. */
    function arb_withdraw_by_ref($refId) {
        global $conn;
        $refId = trim((string)$refId);
        if ($refId === '' || !$conn) return null;
        $r = mysqli_real_escape_string($conn, mb_substr($refId, 0, 80));
        $q = mysqli_query($conn, "SELECT * FROM arbakti_withdrawals WHERE reference_id='$r' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_withdraw_error')) {
    /** Terjemahkan kode tolok Arbakti ke kalimat yang berguna di panel. */
    function arb_withdraw_error($raw) {
        $u = strtoupper((string)$raw);
        if (strpos($u, 'BANK_ACCOUNT_NOT_SET') !== false) return 'Rekening penarikan belum diatur di dashboard PG Otomatis.';
        if (strpos($u, 'INSUFFICIENT') !== false) return 'Saldo available kurang untuk nominal ini.';
        if (strpos($u, 'WITHDRAW_FROZEN') !== false) return 'Penarikan sedang dibekukan di sisi Arbakti.';
        if (strpos($u, 'WHITELIST') !== false || strpos($u, 'IP_NOT') !== false) return 'IP server belum masuk whitelist Arbakti.';
        if (strpos($u, 'UNAUTHORIZED') !== false) return 'Kunci payment gateway ditolak Arbakti.';
        return trim((string)$raw) !== '' ? (string)$raw : 'Penarikan ditolak.';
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
     * Minta penarikan saldo PG ke rekening yang sudah disetujui di dashboard.
     * Body resmi hanya amount + reference_id; reference_id yang sama diulang
     * mengembalikan penarikan yang sama, bukan penarikan baru.
     * @return array{ok:bool,error:string,data:mixed}
     */
    function arb_withdraw_create($amount, $bankCode = '', $accountNumber = '', $accountName = '', $refId = '') {
        $c = arb_cfg();
        if (!$c['enabled'] || $c['pg_key'] === '') {
            return ['ok' => false, 'error' => 'Kunci Payment Gateway belum diisi.', 'data' => null];
        }
        $amount = (int)round((float)$amount);
        if ($amount < 10000) {
            return ['ok' => false, 'error' => 'Minimal penarikan Rp 10.000.', 'data' => null];
        }

        $refId = trim((string)$refId);
        if ($refId === '' || mb_strlen($refId) < 5 || mb_strlen($refId) > 50) {
            $refId = 'WD-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        }

        $known = arb_withdraw_by_ref($refId);
        if ($known) {
            return ['ok' => true, 'error' => '', 'data' => [
                'id' => (string)$known['ext_id'],
                'reference_id' => $refId,
                'status' => (string)$known['status'],
                'duplicate' => true,
            ]];
        }

        $r = arb_post('/api/v1/withdrawals', ['amount' => $amount, 'reference_id' => $refId], 'pg');
        if (!$r['ok']) {
            arb_log('withdraw', 'penarikan ditolak ' . $amount, ['error' => $r['error'], 'ref' => $refId]);
            return ['ok' => false, 'error' => arb_withdraw_error($r['error']), 'data' => $r['data']];
        }

        $data = is_array($r['data']) ? $r['data'] : [];
        $data['reference_id'] = (string)($data['reference_id'] ?? $refId);
        $data['bank_code'] = (string)($data['bank_code'] ?? strtoupper(trim((string)$bankCode)));
        $data['account_number'] = (string)($data['bank_account'] ?? preg_replace('/\D+/', '', (string)$accountNumber));
        $data['account_name'] = (string)($data['bank_holder'] ?? trim((string)$accountName));
        $data['amount'] = (int)($data['amount'] ?? $amount);
        arb_withdraw_save($data);
        arb_log('withdraw', 'permintaan penarikan ' . $amount, ['ref' => $data['reference_id'], 'id' => $data['id'] ?? '']);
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
        $r = arb_get('/api/v1/withdrawals', ['limit' => 50], 'pg');
        if (!$r['ok']) return 0;
        $rows = arb_rows_from($r['data'], ['data', 'withdrawals', 'items', 'result']);
        $n = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $ext = mysqli_real_escape_string($conn, mb_substr((string)($row['id'] ?? ''), 0, 64));
            $ref = mysqli_real_escape_string($conn, mb_substr((string)($row['reference_id'] ?? ''), 0, 80));
            if ($ext === '' && $ref === '') continue;
            $where = [];
            if ($ext !== '') $where[] = "ext_id='$ext'";
            if ($ref !== '') $where[] = "reference_id='$ref'";
            $status = mysqli_real_escape_string($conn, strtoupper((string)($row['status'] ?? 'REQUESTED')));
            $note = mysqli_real_escape_string($conn, mb_substr((string)($row['failure'] ?? $row['note'] ?? $row['message'] ?? ''), 0, 255));
            if (mysqli_query($conn, "UPDATE arbakti_withdrawals SET status='$status', note='$note' WHERE " . implode(' OR ', $where))) {
                if (mysqli_affected_rows($conn) > 0) $n++;
            }
        }
        return $n;
    }
}
