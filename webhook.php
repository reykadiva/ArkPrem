<?php
/**
 * ====================================================================
 * ArkPrem - WEBHOOK PEMBAYARAN & SUPPLIER
 * ====================================================================
 * Endpoint publik: https://arkprem.web.id/webhook.php
 *
 * Sumber callback:
 *   1. Payment Gateway mandiri, /webhook.php?source=pg
 *      X-Signature: sha256=HMAC_SHA256(webhook_secret, timestamp + "." + raw)
 *      atau header X-Callback-Token berisi webhook secret apa adanya.
 *   2. Arbakti, /webhook.php
 *      X-Arbakti-Signature = "sha256=" + HMAC_SHA256(secret, timestamp + "." + raw_body)
 *      Tanpa signing secret, status diverifikasi lewat md5(ref_id + status + api_key).
 *
 * Balasan 2xx dikirim lebih dulu, pemrosesan berjalan setelah flush.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';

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
$cfg = arb_cfg();
$verified = false;
$reason = '';
$event = '';
$ref = '';
$data = [];

if ($source === 'pg') {
    $event = trim((string)($_SERVER['HTTP_X_PG_EVENT'] ?? ($body['event'] ?? '')));
    $timestamp = trim((string)($_SERVER['HTTP_X_PG_TIMESTAMP'] ?? ($_SERVER['HTTP_X_TIMESTAMP'] ?? '')));
    $signature = trim((string)($_SERVER['HTTP_X_PG_SIGNATURE'] ?? ($_SERVER['HTTP_X_SIGNATURE'] ?? '')));
    $token = trim((string)($_SERVER['HTTP_X_CALLBACK_TOKEN'] ?? ($_SERVER['HTTP_X_PG_TOKEN'] ?? '')));

    $verified = arb_pg_verify_webhook($raw, $timestamp, $signature, $token);
    if (!$verified) $reason = 'pg_signature_invalid';

    $mapped = arb_pg_webhook_event($body);
    $ref = (string)$mapped['ref'];
    $data = (array)$mapped['data'];
    if ($mapped['event'] !== '') $event = (string)$mapped['event'];
    if ($event === '' && $verified) $reason = 'pg_status_tidak_dikenal';
} else {
    $event = trim((string)($_SERVER['HTTP_X_ARBAKTI_EVENT'] ?? ''));
    $timestamp = trim((string)($_SERVER['HTTP_X_ARBAKTI_TIMESTAMP'] ?? ''));
    $signature = trim((string)($_SERVER['HTTP_X_ARBAKTI_SIGNATURE'] ?? ''));
    if ($event === '') $event = trim((string)($body['event'] ?? ''));

    if ($cfg['secret'] !== '') {
        if (arb_verify_signature($raw, $timestamp, $signature, $cfg['secret'])) {
            $verified = true;
        } else {
            $reason = 'signature_invalid';
        }
    } else {
        $legacyRef = (string)($body['ref_id'] ?? '');
        $legacyStatus = (string)($body['status'] ?? '');
        $legacySign = (string)($body['sign'] ?? '');
        if ($legacyRef !== '' && $legacySign !== '' && hash_equals(arb_legacy_sign($legacyRef, $legacyStatus), $legacySign)) {
            $verified = true;
        } else {
            $reason = 'signature_missing';
        }
    }

    $refCandidates = [
        $body['ref_id'] ?? '',
        $body['reference_id'] ?? '',
        $body['data']['ref_id'] ?? '',
        $body['data']['reference_id'] ?? '',
        $body['data']['id'] ?? '',
    ];
    foreach ($refCandidates as $candidate) {
        if (is_scalar($candidate) && trim((string)$candidate) !== '') {
            $ref = trim((string)$candidate);
            break;
        }
    }
    $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
}

if (!$verified) {
    arb_log('webhook', 'tolak ' . ($event !== '' ? $event : 'tanpa-event'), [
        'source' => $source !== '' ? $source : 'arbakti',
        'reason' => $reason,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'body' => substr($raw, 0, 300),
    ]);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => $reason !== '' ? $reason : 'signature_invalid']);
    exit;
}

if ($event === '') {
    echo json_encode(['ok' => true, 'note' => 'tanpa-event']);
    exit;
}

$otpCode = (string)($body['data']['otp_code'] ?? ($body['otp_code'] ?? ''));
$fingerprint = arb_event_fingerprint($event . '|' . ($source !== '' ? $source : 'arbakti'), $ref, $otpCode . '|' . (string)($data['status'] ?? ''));

$isNew = arb_event_claim($fingerprint, $event, $ref, 1, $raw, 'diterima');
if (!$isNew) {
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
@set_time_limit(60);

$result = arb_webhook_process($event, ['data' => $data], $ref);
arb_event_mark($fingerprint, !empty($result['ok']), (string)($result['note'] ?? ''));
arb_log('webhook', $event . ' ' . (!empty($result['ok']) ? 'ok' : 'gagal') . ' ref=' . $ref, [
    'source' => $source !== '' ? $source : 'arbakti',
    'note' => $result['note'] ?? '',
]);
