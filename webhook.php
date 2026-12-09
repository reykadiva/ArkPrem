<?php
/**
 * ====================================================================
 * ArkPrem - WEBHOOK ARBAKTI
 * ====================================================================
 * Endpoint publik: https://arkprem.web.id/webhook.php
 *
 * Verifikasi:
 *   X-Arbakti-Signature = "sha256=" + HMAC_SHA256(secret, timestamp + "." + raw_body)
 * Tanpa signing secret, top up diverifikasi lewat md5(ref_id + status + api_key).
 *
 * Balasan 2xx dikirim lebih dulu, pemrosesan berjalan setelah flush.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/arbakti.php';
require __DIR__ . '/arbakti-webhook.php';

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

$event     = trim((string)($_SERVER['HTTP_X_ARBAKTI_EVENT'] ?? ''));
$timestamp = trim((string)($_SERVER['HTTP_X_ARBAKTI_TIMESTAMP'] ?? ''));
$signature = trim((string)($_SERVER['HTTP_X_ARBAKTI_SIGNATURE'] ?? ''));

$body = json_decode($raw, true);
if (!is_array($body)) $body = [];
if ($event === '') $event = trim((string)($body['event'] ?? ''));

$cfg = arb_cfg();
$verified = false;
$reason = '';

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

if (!$verified) {
    arb_log('webhook', 'tolak ' . ($event !== '' ? $event : 'tanpa-event'), [
        'reason' => $reason,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'has_secret' => $cfg['secret'] !== '',
        'ts' => $timestamp,
        'body' => substr($raw, 0, 300),
    ]);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => $reason]);
    exit;
}

$ref = '';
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
$otpCode = (string)($body['data']['otp_code'] ?? ($body['otp_code'] ?? ''));
$fingerprint = arb_event_fingerprint($event, $ref, $otpCode);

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

$result = arb_webhook_process($event, $body, $ref);
arb_event_mark($fingerprint, !empty($result['ok']), (string)($result['note'] ?? ''));
arb_log('webhook', $event . ' ' . (!empty($result['ok']) ? 'ok' : 'gagal') . ' ref=' . $ref, [
    'note' => $result['note'] ?? '',
]);
