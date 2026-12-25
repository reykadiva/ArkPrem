<?php
/**
 * ====================================================================
 * ArkPrem - WEBHOOK PEMBAYARAN & SUPPLIER
 * ====================================================================
 * Endpoint publik: https://arkprem.web.id/webhook.php
 *
 * 1. QRIS ShopeePay Merchant, /webhook.php?source=shopee
 *    Event: shopee.success | shopee.expired | shopee.cancelled
 *    Verifikasi: sign = md5(transactionId . status . apikey)
 *
 * 2. Status pesanan supplier Arbakti (Top Up & Sosmed), /webhook.php
 *    Verifikasi: X-Arbakti-Signature = "sha256=" + HMAC_SHA256(secret, timestamp . "." . raw)
 *
 * Balasan 2xx dikirim lebih dulu, pemrosesan berjalan setelah flush.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/shopee.php';
require __DIR__ . '/includes/arbakti/init.php';
require __DIR__ . '/includes/log_center.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 262144);
if (!is_string($raw)) $raw = '';
$body = json_decode($raw, true);
if (!is_array($body)) $body = [];

$source = strtolower(trim((string)($_GET['source'] ?? ($body['source'] ?? ''))));
$event = trim((string)($body['event'] ?? ($body['type'] ?? '')));
if ($event === '') $event = trim((string)($_SERVER['HTTP_X_EVENT'] ?? ''));

$isShopee = $source === 'shopee' || strpos($event, 'shopee.') === 0;

if ($isShopee) {
    $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
    $tid = trim((string)($data['transactionId'] ?? ($data['transaction_id'] ?? '')));
    $status = strtolower(trim((string)($data['status'] ?? '')));
    $sign = trim((string)($data['sign'] ?? ($body['sign'] ?? ($_SERVER['HTTP_X_SIGNATURE'] ?? ''))));
    $amount = (int)round((float)($data['amount'] ?? 0));

    $inv = $tid !== '' ? shopee_invoice_by_tid($tid) : null;
    $depositInvoice = trim((string)($data['reference_id'] ?? ($data['invoice'] ?? ($_GET['invoice'] ?? ''))));
    if ($depositInvoice === '' && preg_match('/\b(DEP-[A-Z0-9-]+)\b/i', (string)($data['description'] ?? ''), $depMatch)) $depositInvoice = strtoupper($depMatch[1]);
    $explicitDepositRef = preg_match('/^DEP-/i', $depositInvoice) === 1;
    if ($inv) {
        // QRIS ShopeePay hanya untuk transaksi Arbakti (Top Up & Sosmed).
        $trxRow = arb_trx_by_ref((string)$inv['trx_local']);
        if (!$trxRow || empty($trxRow['arb_source'])) {
            arb_log('webhook', 'shopee: transaksi bukan Arbakti', ['trx' => $inv['trx_local']]);
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'not_arbakti']);
            exit;
        }
    }
    if (!$inv && !$explicitDepositRef) {
        arb_log('webhook', 'shopee: transaksi tidak dikenal', ['tid' => $tid, 'body' => substr($raw, 0, 250)]);
        ark_log_webhook('shopee', $tid, 0, 'invoice_not_found', ['http_code' => 404, 'reason' => 'Invoice tidak ditemukan', 'payload' => $body]);
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'transaction_not_found']);
        exit;
    }

    if (!shopee_verify_sign($tid, $status, $sign)) {
        $signRef = $inv ? (string)$inv['trx_local'] : ($depositInvoice !== '' ? $depositInvoice : $tid);
        $signAmount = $inv ? (float)$inv['amount'] : 0.0;
        arb_log('webhook', 'shopee: sign salah', ['trx' => $signRef, 'tid' => $tid, 'status' => $status]);
        ark_log_webhook('shopee', $signRef, $signAmount, 'signature_invalid', ['signature_valid' => false, 'http_code' => 401, 'reason' => 'Signature tidak valid', 'payload' => $body]);
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'invalid_signature']);
        exit;
    }

    // Deposit reseller punya tabel/idempotency sendiri; jangan masuk handler order lama.
    if (!$inv && $explicitDepositRef) {
        require_once __DIR__ . '/includes/wallet.php';
        ark_wallet_process_verified_callback($conn, $data, $depositInvoice, $tid, $status);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($amount > 0 && (int)$inv['amount'] !== $amount) {
        arb_log('webhook', 'shopee: nominal tidak cocok', ['trx' => $inv['trx_local'], 'kirim' => $amount, 'tagihan' => (int)$inv['amount']]);
        ark_log_webhook('shopee', (string)$inv['trx_local'], (float)$inv['amount'], 'amount_mismatch', ['signature_valid' => true, 'http_code' => 409, 'reason' => 'Nominal tidak cocok: tagihan=' . $inv['amount'] . ', diterima=' . $amount, 'payload' => $body]);
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'amount_mismatch']);
        exit;
    }

    $fingerprint = arb_event_fingerprint('shopee.' . $status, $tid, (string)$amount);
    $claimed = arb_event_claim($fingerprint, 'shopee.' . $status, (string)$inv['trx_local'], 1, $raw, 'diterima');
    if (!$claimed) {
        ark_log_webhook('shopee', (string)$inv['trx_local'], (float)$inv['amount'], 'duplicate', ['signature_valid' => true, 'http_code' => 200, 'reason' => 'Callback duplikat (sudah diproses sebelumnya)', 'payload' => $body]);
        echo json_encode(['ok' => true, 'duplicate' => true]);
        exit;
    }

    echo json_encode(['ok' => true]);
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } else {
        @ob_end_flush();
        @flush();
    }
    @ignore_user_abort(true);
    @set_time_limit(90);

    $trx = (string)$inv['trx_local'];
    $result = ['ok' => true, 'note' => 'diabaikan'];

    if ($status === 'paid' || $status === 'success' || $status === 'settled') {
        if ((int)$inv['amount'] !== $amount && $amount === 0) {
            $result = ['ok' => false, 'note' => 'nominal kosong'];
        } else {
            // Tetap diproses walau invoice lokal sempat expired.
            $result = shopee_pay_invoice($trx, $data);
        }
    } elseif ($status === 'expired' || $status === 'cancelled' || $status === 'canceled') {
        if ((string)$inv['status'] !== 'paid') {
            shopee_invoice_update($trx, [
                'status' => $status === 'expired' ? 'expired' : 'cancelled',
                $status === 'expired' ? 'expired_at' : 'cancelled_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $row = null;
        $q = mysqli_query($conn, "SELECT status FROM transactions WHERE trx_local='" . mysqli_real_escape_string($conn, $trx) . "' LIMIT 1");
        if ($q) $row = mysqli_fetch_assoc($q);
        if ($row && !in_array((string)$row['status'], ['PAID', 'PROCESSING', 'COMPLETED'], true)) {
            shopee_set_trx_status($trx, 'FAILED', $status === 'expired' ? 'Tagihan QRIS kedaluwarsa.' : 'Pesanan dibatalkan.', strtoupper($status));
        }
        $result = ['ok' => true, 'note' => 'tagihan ' . $status];
    }

    arb_event_mark($fingerprint, !empty($result['ok']), (string)($result['note'] ?? ''));
    arb_log('webhook', 'shopee.' . $status . ' ' . (!empty($result['ok']) ? 'ok' : 'gagal') . ' trx=' . $trx, [
        'note' => $result['note'] ?? '',
    ]);
    ark_log_webhook('shopee', $trx, (float)$inv['amount'], !empty($result['ok']) ? 'processed' : 'failed', ['signature_valid' => true, 'http_code' => 200, 'reason' => $result['note'] ?? 'Proses webhook selesai', 'payload' => $body]);
    exit;
}

// ------------------------------------------------------------
// Status pesanan supplier Arbakti (keep: order/sosmed/manual)
// ------------------------------------------------------------
$cfg = arb_cfg();
$timestamp = trim((string)($_SERVER['HTTP_X_ARBAKTI_TIMESTAMP'] ?? ''));
$signature = trim((string)($_SERVER['HTTP_X_ARBAKTI_SIGNATURE'] ?? ''));

$data = is_array($body['data'] ?? null) ? $body['data'] : $body;
$ref = '';
foreach ([$body['ref_id'] ?? '', $body['reference_id'] ?? '', $data['ref_id'] ?? '', $data['reference_id'] ?? '', $data['id'] ?? ''] as $candidate) {
    if (is_scalar($candidate) && trim((string)$candidate) !== '') { $ref = trim((string)$candidate); break; }
}

if ($cfg['secret'] === '' || !arb_verify_signature($raw, $timestamp, $signature, $cfg['secret'])) {
    arb_log('webhook', 'tolak ' . ($event !== '' ? $event : 'tanpa-event'), [
        'reason' => 'signature_invalid',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'body' => substr($raw, 0, 300),
    ]);
    ark_log_webhook('arbakti', $ref !== '' ? $ref : 'unknown', 0, 'signature_invalid', ['signature_valid' => false, 'http_code' => 401, 'reason' => 'Arbakti signature invalid', 'payload' => $body]);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'signature_invalid']);
    exit;
}

$fingerprint = arb_event_fingerprint($event, $ref, (string)($data['otp_code'] ?? ''));
$claimed = arb_event_claim($fingerprint, $event, $ref, 1, $raw, 'diterima');
if (!$claimed) {
    ark_log_webhook('arbakti', $ref !== '' ? $ref : 'unknown', 0, 'duplicate', ['signature_valid' => true, 'http_code' => 200, 'reason' => 'Callback Arbakti duplikat (sudah diproses sebelumnya)', 'payload' => $body]);
    echo json_encode(['ok' => true, 'duplicate' => true]);
    exit;
}

// Deteksi non-blocking (hanya untuk log, tidak mengubah pemrosesan):
// - transaksi lokal tidak ditemukan
// - nominal yang dikirim supplier berbeda dengan amount_pay lokal
$arbTrx = function_exists('arb_find_trx') ? arb_find_trx($ref, $data) : null;
$arbAmount = $arbTrx ? (float)($arbTrx['amount_pay'] ?? 0) : 0.0;
$arbProvidedAmount = null;
foreach (['amount', 'total', 'price', 'nominal'] as $amountKey) {
    if (isset($data[$amountKey]) && is_numeric($data[$amountKey])) { $arbProvidedAmount = (float)$data[$amountKey]; break; }
}
$arbAmountMismatch = ($arbTrx && $arbProvidedAmount !== null && abs($arbProvidedAmount - $arbAmount) > 0.01);

echo json_encode(['ok' => true]);
if (function_exists('fastcgi_finish_request')) {
    @fastcgi_finish_request();
} else {
    @ob_end_flush();
    @flush();
}
@ignore_user_abort(true);
@set_time_limit(60);

$result = arb_webhook_process($event, ['data' => $data], $ref);
arb_event_mark($fingerprint, !empty($result['ok']), (string)($result['note'] ?? ''));
arb_log('webhook', $event . ' ' . (!empty($result['ok']) ? 'ok' : 'gagal') . ' ref=' . $ref, [
    'note' => $result['note'] ?? '',
]);

$arbNote = (string)($result['note'] ?? '');
$arbNeedsTrx = (bool)preg_match('/^(order|sosmed|manual)\./', $event);
if (!$arbTrx && $arbNeedsTrx) {
    ark_log_webhook('arbakti', $ref !== '' ? $ref : 'unknown', 0, 'invoice_not_found', ['signature_valid' => true, 'http_code' => 200, 'reason' => 'Transaksi lokal untuk ref tidak ditemukan' . ($arbNote !== '' ? ' (' . $arbNote . ')' : ''), 'payload' => $body]);
} elseif (!$arbTrx) {
    ark_log_webhook('arbakti', $ref !== '' ? $ref : 'unknown', 0, 'processed', ['signature_valid' => true, 'http_code' => 200, 'reason' => $arbNote !== '' ? $arbNote : 'Event dicatat tanpa transaksi lokal', 'payload' => $body]);
} elseif ($arbAmountMismatch) {
    ark_log_webhook('arbakti', (string)($arbTrx['trx_local'] ?? $ref), $arbAmount, 'amount_mismatch', ['signature_valid' => true, 'http_code' => 200, 'reason' => 'Nominal dikirim ' . $arbProvidedAmount . ' berbeda dengan tagihan lokal ' . $arbAmount . ($arbNote !== '' ? ' | catatan: ' . $arbNote : ''), 'payload' => $body]);
} else {
    ark_log_webhook('arbakti', (string)($arbTrx['trx_local'] ?? $ref), $arbAmount, !empty($result['ok']) ? 'processed' : 'failed', ['signature_valid' => true, 'http_code' => 200, 'reason' => $arbNote !== '' ? $arbNote : 'Proses webhook Arbakti selesai', 'payload' => $body]);
}
