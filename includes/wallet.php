<?php
/**
 * ====================================================================
 * ArkPrem - RESELLER WALLET & SHOPEEPAY QRIS DEPOSIT
 * ====================================================================
 * Deposit QRIS is isolated from existing order payment flows.
 * ====================================================================
 */

if (!defined('ARK_WALLET_DEPOSIT_MIN')) define('ARK_WALLET_DEPOSIT_MIN', 10000);
if (!defined('ARK_WALLET_DEPOSIT_MAX')) define('ARK_WALLET_DEPOSIT_MAX', 1000000);
if (!defined('ARK_WALLET_PROVIDER')) define('ARK_WALLET_PROVIDER', 'shopeepay_qris');

if (!function_exists('ark_wallet_fee_tiers')) {
    function ark_wallet_fee_tiers(): array {
        return [
            ['min' => 10000, 'max' => 50000, 'flat' => 400, 'rate' => 0.02, 'label' => 'Rp10.000–Rp50.000'],
            ['min' => 50001, 'max' => 150000, 'flat' => 1000, 'rate' => 0.03, 'label' => 'Rp50.001–Rp150.000'],
            ['min' => 150001, 'max' => 1000000, 'flat' => 1000, 'rate' => 0.03, 'label' => 'Rp150.001–Rp1.000.000'],
        ];
    }
}

if (!function_exists('ark_wallet_calc_deposit_fee')) {
    function ark_wallet_calc_deposit_fee(int $amount): array {
        if ($amount < ARK_WALLET_DEPOSIT_MIN || $amount > ARK_WALLET_DEPOSIT_MAX) {
            return ['ok' => false, 'status' => 'invalid_amount', 'message' => 'Nominal deposit harus antara Rp10.000 dan Rp1.000.000.', 'amount' => $amount, 'fee' => 0, 'total_pay' => 0, 'tier_label' => ''];
        }
        foreach (ark_wallet_fee_tiers() as $tier) {
            if ($amount >= $tier['min'] && $amount <= $tier['max']) {
                $fee = (int)$tier['flat'] + (int)ceil($amount * (float)$tier['rate']);
                return ['ok' => true, 'status' => 'ok', 'message' => '', 'amount' => $amount, 'fee' => $fee, 'total_pay' => $amount + $fee, 'tier_label' => $tier['label']];
            }
        }
        return ['ok' => false, 'status' => 'invalid_amount', 'message' => 'Tier biaya deposit tidak tersedia.', 'amount' => $amount, 'fee' => 0, 'total_pay' => 0, 'tier_label' => ''];
    }
}

if (!function_exists('ark_wallet_query_one')) {
    function ark_wallet_query_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) return null;
            if ($types !== '' && count($params) > 0) {
                if (strlen($types) !== count($params)) { $stmt->close(); return null; }
                $refs = [];
                foreach ($params as $i => $value) $refs[$i] = &$params[$i];
                if (!$stmt->bind_param($types, ...$refs)) { $stmt->close(); return null; }
            } elseif (($types === '') !== (count($params) === 0)) {
                $stmt->close();
                return null;
            }
            if (!$stmt->execute()) { $stmt->close(); return null; }
            $result = $stmt->get_result();
            $row = $result ? $result->fetch_assoc() : null;
            if ($result) $result->free();
            $stmt->close();
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('ark_wallet_query_one: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('ark_wallet_callback_url')) {
    /** Build an HTTPS callback using a validated server name, never raw HTTP_HOST. */
    function ark_wallet_callback_url(string $invoiceCode = '') {
        // Trusted deploy setting only. Never derive callback authority from request headers.
        $canonical = getenv('ARKPREM_CANONICAL_HOST');
        if (!is_string($canonical) || trim($canonical) === '') $canonical = (string)($_SERVER['ARKPREM_CANONICAL_HOST'] ?? '');
        $serverName = strtolower(trim($canonical));
        if ($serverName === '' || strlen($serverName) > 253 || strpos($serverName, '..') !== false) return false;
        if (filter_var($serverName, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) return false;
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $serverName)) return false;
        $hostHeader = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($hostHeader === '' || ($hostHeader !== $serverName && $hostHeader !== $serverName . ':443')) return false;
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
        if (!$https) return false;
        $query = ['source' => 'shopee'];
        if ($invoiceCode !== '') $query['invoice'] = $invoiceCode;
        return 'https://' . $serverName . '/webhook.php?' . http_build_query($query);
    }
}

if (!function_exists('ark_wallet_table_ready')) {
    function ark_wallet_table_ready(mysqli $conn): bool {
        try {
            $table = 'reseller_deposits';
            $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
            if (!$stmt) return false;
            if (!$stmt->bind_param('s', $table)) { $stmt->close(); return false; }
            if (!$stmt->execute()) { $stmt->close(); return false; }
            $result = $stmt->get_result();
            $row = $result ? $result->fetch_assoc() : null;
            $ready = (int)($row['c'] ?? 0) > 0;
            if ($result) $result->free();
            $stmt->close();
            return $ready;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ark_wallet_schema_ready')) {
    function ark_wallet_schema_ready(mysqli $conn): bool {
        foreach (['reseller_deposits','wallet_mutations'] as $table) {
            try {
                $stmt=$conn->prepare('SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
                if (!$stmt) return false;
                $stmt->bind_param('s',$table);
                if (!$stmt->execute()) { $stmt->close(); return false; }
                $res=$stmt->get_result(); $row=$res?$res->fetch_assoc():null; $found=(int)($row['c']??0)>0; if($res)$res->free(); $stmt->close();
                if (!$found) return false;
            } catch(Throwable $e) { return false; }
        }
        try {
            $column='balance'; $stmt=$conn->prepare('SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=\'resellers\' AND column_name=?');
            if (!$stmt) return false;
            $stmt->bind_param('s',$column);
            if (!$stmt->execute()) { $stmt->close(); return false; }
            $res=$stmt->get_result(); $row=$res?$res->fetch_assoc():null; $found=(int)($row['c']??0)>0; if($res)$res->free(); $stmt->close();
            return $found;
        } catch(Throwable $e) { return false; }
    }
}

if (!function_exists('ark_wallet_deposit_rate_allowed')) {
    /** Reserve at most three valid invoice-creation attempts per reseller in ten minutes. */
    function ark_wallet_deposit_rate_allowed(int $resellerId): bool {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/arkprem-wallet-deposit-rate';
        if (!(is_dir($dir) || @mkdir($dir, 0700, true)) || !is_writable($dir)) return false;
        $path = $dir . '/' . hash('sha256', (string)$resellerId) . '.json';
        $handle = @fopen($path, 'c+');
        if (!$handle) return false;
        $allowed = false;
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('rate bucket lock failed');
            $raw = stream_get_contents($handle);
            $times = json_decode((string)$raw, true);
            $times = is_array($times) ? array_values(array_filter($times, static fn($t) => (int)$t > time() - 600)) : [];
            if (count($times) >= 3) { return false; }
            $times[] = time();
            $encoded=json_encode($times);
            if (!is_string($encoded) || !ftruncate($handle, 0) || !rewind($handle) || fwrite($handle, $encoded) === false || !fflush($handle)) throw new RuntimeException('rate bucket write failed');
            $allowed = true;
        } catch (Throwable $e) {
            error_log('ark_wallet_deposit_rate_allowed: ' . $e->getMessage());
        } finally {
            @flock($handle, LOCK_UN); fclose($handle);
        }
        return $allowed;
    }
}

if (!function_exists('ark_wallet_compensate_provider_invoice')) {
    /** Cancel a remote invoice when local validation/persistence fails after create. */
    function ark_wallet_compensate_provider_invoice(string $providerRef, string $invoiceCode, string $reason): bool {
        if ($providerRef === '') {
            error_log('Wallet PG invoice could not be compensated: missing transactionId for '.$invoiceCode.' ('.$reason.')');
            return false;
        }
        try {
            if (!function_exists('shopee_request')) require_once __DIR__ . '/shopee.php';
            $cancel = shopee_request('/api/v1/payment/shopee/cancel', ['transactionId'=>$providerRef]);
            if (!empty($cancel['ok'])) return true;
            error_log('Wallet PG cancel was not confirmed for '.$invoiceCode.' after '.$reason);
            if (function_exists('ark_log_webhook')) {
                ark_log_webhook('shopee',$invoiceCode,0,'failed',['signature_valid'=>null,'http_code'=>(int)($cancel['http']??0),'reason'=>'PG cancel not confirmed after local failure: '.mb_substr($reason,0,180),'payload'=>['invoice_code'=>$invoiceCode,'provider_ref'=>$providerRef]]);
            }
        } catch (Throwable $e) {
            error_log('ark_wallet_compensate_provider_invoice: '.$e->getMessage());
        }
        return false;
    }
}

if (!function_exists('ark_wallet_provider_number')) {
    function ark_wallet_provider_number($value): ?float {
        if (is_int($value) || is_float($value)) {
            $number = (float)$value;
            return is_finite($number) ? $number : null;
        }
        if (is_string($value)) {
            $text = trim($value);
            if ($text !== '' && is_numeric($text)) {
                $number = (float)$text;
                return is_finite($number) ? $number : null;
            }
        }
        return null;
    }
}

if (!function_exists('ark_wallet_provider_keys')) {
    function ark_wallet_provider_keys(array $value): array {
        $keys = [];
        foreach (array_keys($value) as $key) {
            $safe = preg_replace('/[^A-Za-z0-9_.-]/', '?', substr((string)$key, 0, 48));
            if (is_string($safe) && $safe !== '') $keys[] = $safe;
            if (count($keys) >= 48) break;
        }
        return $keys;
    }
}

if (!function_exists('ark_wallet_provider_sources')) {
    function ark_wallet_provider_sources(array $pg): array {
        $sources = [];
        if (is_array($pg['data'] ?? null)) $sources[] = $pg['data'];
        $raw = json_decode((string)($pg['raw'] ?? ''), true);
        if (is_array($raw)) {
            if (is_array($raw['data'] ?? null)) $sources[] = $raw['data'];
            $sources[] = $raw;
        }
        $expanded = [];
        foreach ($sources as $source) {
            $expanded[] = $source;
            foreach (['payment', 'invoice', 'transaction', 'result', 'data'] as $wrap) {
                if (is_array($source[$wrap] ?? null)) $expanded[] = $source[$wrap];
            }
        }
        return $expanded;
    }
}

if (!function_exists('ark_wallet_provider_find')) {
    function ark_wallet_provider_find(array $sources, array $keys) {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') return $source[$key];
            }
        }
        return null;
    }
}

if (!function_exists('ark_wallet_provider_text')) {
    function ark_wallet_provider_text($value, int $max = 120): ?string {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (!is_scalar($value)) return null;
        $text = (string)$value;
        if (trim($text) === '') return null;
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
        $text = preg_replace('/\s+/', ' ', $text) ?? '';
        if (function_exists('ark_censor_text')) $text = (string)ark_censor_text($text);
        $text = preg_replace('/\b(api[\s_-]*key|apikey|signature|sign|secret|token|password|bearer)\b["\']?\s*[:=]\s*["\']?[^\s,;"\']+/i', '$1:[REDACTED]', $text) ?? '';
        $text = preg_replace('/000201[^\s]+/i', '[QR_REDACTED]', $text) ?? '';
        return mb_substr($text, 0, max(1, $max));
    }
}

if (!function_exists('ark_wallet_provider_has')) {
    function ark_wallet_provider_has(array $sources, array $keys): bool {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                if (!array_key_exists($key, $source)) continue;
                $value = $source[$key];
                if (is_array($value)) {
                    if (count($value) > 0) return true;
                } elseif (is_scalar($value) && trim((string)$value) !== '') {
                    return true;
                }
            }
        }
        return false;
    }
}

if (!function_exists('ark_wallet_provider_qr_fields')) {
    function ark_wallet_provider_qr_fields(array $sources): array {
        $qrRaw = ark_wallet_provider_find($sources, ['qr_string', 'qrString', 'qr_payload', 'qrPayload', 'qr_code', 'qrCode', 'qr']);
        $urlRaw = ark_wallet_provider_find($sources, ['paymentUrl', 'payment_url', 'paymentURL', 'payUrl', 'pay_url', 'checkoutUrl', 'checkout_url', 'qr_url', 'qrUrl', 'qr_image', 'qrImage', 'url', 'link']);
        if (is_array($qrRaw)) {
            $nested = [$qrRaw];
            foreach ($qrRaw as $part) if (is_array($part)) $nested[] = $part;
            $qrRaw = ark_wallet_provider_find($nested, ['string', 'qr_string', 'qrString', 'payload', 'data', 'code', 'qr']);
            if ($urlRaw === null || $urlRaw === '') $urlRaw = ark_wallet_provider_find($nested, ['url', 'link', 'paymentUrl', 'payment_url', 'checkoutUrl', 'checkout_url', 'qr_url', 'qrUrl', 'qr_image', 'qrImage']);
        }
        $qr = is_scalar($qrRaw) ? trim((string)$qrRaw) : '';
        $url = is_scalar($urlRaw) ? trim((string)$urlRaw) : '';
        if ($url !== '' && !preg_match('#^https://#i', $url)) $url = '';
        if ($qr !== '' && preg_match('#^https://#i', $qr)) {
            if ($url === '') $url = $qr;
            $qr = '';
        }
        return [$qr, $url];
    }
}

if (!function_exists('ark_wallet_provider_txid')) {
    function ark_wallet_provider_txid(array $sources): string {
        $primary = ark_wallet_provider_find($sources, ['transactionId', 'transaction_id', 'trxId', 'trx_id']);
        if (is_scalar($primary) && trim((string)$primary) !== '') return trim((string)$primary);
        $fallback = ark_wallet_provider_find($sources, ['reference_id', 'referenceId', 'ref', 'ref_id']);
        if (!is_scalar($fallback)) return '';
        $fallback = trim((string)$fallback);
        if ($fallback === '' || preg_match('/^DEP-/i', $fallback)) return '';
        return $fallback;
    }
}

if (!function_exists('ark_wallet_log_provider_failure')) {
    function ark_wallet_log_provider_failure(string $operation, array $pg, string $reason, array $context = []): void {
        $sources = ark_wallet_provider_sources($pg);
        $data = is_array($pg['data'] ?? null) ? $pg['data'] : [];
        $raw = json_decode((string)($pg['raw'] ?? ''), true);
        $safeContext = [];
        foreach ($context as $key => $value) {
            if (is_int($value) || is_float($value) || is_bool($value) || $value === null) $safeContext[$key] = $value;
            elseif (is_string($value)) $safeContext[$key] = ark_wallet_provider_text($value, 96);
        }
        $messageValue = ark_wallet_provider_find($sources, ['message', 'msg']);
        $errorValue = ark_wallet_provider_find($sources, ['error', 'errorMessage', 'error_message']);
        if ($errorValue === null && isset($pg['error']) && is_scalar($pg['error'])) $errorValue = $pg['error'];
        $payload = [
            'op' => $operation,
            'reason' => $reason,
            'http' => (int)($pg['http'] ?? 0),
            'ok' => array_key_exists('ok', $pg) ? (bool)$pg['ok'] : null,
            'top_keys' => is_array($raw) ? ark_wallet_provider_keys($raw) : [],
            'data_keys' => ark_wallet_provider_keys($data),
            'amount' => ark_wallet_provider_number(ark_wallet_provider_find($sources, ['totalAmount', 'total_amount', 'payAmount', 'pay_amount', 'amount'])),
            'baseAmount' => ark_wallet_provider_number(ark_wallet_provider_find($sources, ['baseAmount', 'base_amount', 'base'])),
            'fee' => ark_wallet_provider_number(ark_wallet_provider_find($sources, ['fee', 'pgFee', 'providerFee', 'provider_fee', 'pg_fee', 'gatewayFee', 'gateway_fee'])),
            'status' => ark_wallet_provider_text(ark_wallet_provider_find($sources, ['status', 'paymentStatus', 'payment_status']), 60),
            'code' => ark_wallet_provider_text(ark_wallet_provider_find($sources, ['code', 'statusCode', 'status_code']), 60),
            'ok_field' => ark_wallet_provider_text(ark_wallet_provider_find($sources, ['ok', 'success']), 30),
            'has_ref' => ark_wallet_provider_has($sources, ['transactionId', 'transaction_id', 'reference_id', 'referenceId', 'ref', 'ref_id']),
            'has_qr' => ark_wallet_provider_has($sources, ['qr_string', 'qrString', 'qr_payload', 'qrPayload', 'qr_code', 'qrCode', 'qr']),
            'has_url' => ark_wallet_provider_has($sources, ['paymentUrl', 'payment_url', 'paymentURL', 'payUrl', 'pay_url', 'checkoutUrl', 'checkout_url', 'qr_url', 'qrUrl', 'qr_image', 'qrImage', 'url', 'link']),
            'has_expires_at' => ark_wallet_provider_has($sources, ['expiredAt', 'expired_at', 'expiresAt', 'expires_at', 'expiry', 'expire_at']),
            'message' => ark_wallet_provider_text($messageValue, 160),
            'error' => ark_wallet_provider_text($errorValue, 160),
            'context' => $safeContext,
        ];
        error_log('ark_wallet provider diagnostic ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

if (!function_exists('ark_wallet_bind_execute')) {
    /** Prepared execution using OOP MySQLi; the type signature is always argument one. */
    function ark_wallet_bind_execute(mysqli $conn, string $sql, string $types = '', array $params = []): array {
        $out = ['ok' => false, 'errno' => 0, 'error' => ''];
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) { $out['error'] = 'Database prepare failed'; $out['errno'] = (int)$conn->errno; return $out; }
            if ($types !== '' && count($params) > 0) {
                if (strlen($types) !== count($params)) { $stmt->close(); $out['error'] = 'Bind type count mismatch'; return $out; }
                $refs = [];
                foreach ($params as $i => $value) $refs[$i] = &$params[$i];
                if (!$stmt->bind_param($types, ...$refs)) {
                    $out['error'] = (string)$stmt->error; $out['errno'] = (int)$stmt->errno; $stmt->close(); return $out;
                }
            } elseif (($types === '') !== (count($params) === 0)) {
                $stmt->close(); $out['error'] = 'Bind type count mismatch'; return $out;
            }
            $out['ok'] = $stmt->execute();
            $out['errno'] = (int)$stmt->errno;
            $out['error'] = $out['ok'] ? '' : (string)$stmt->error;
            $stmt->close();
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            $out['errno'] = (int)($conn->errno ?? 0);
        }
        return $out;
    }
}

if (!function_exists('ark_wallet_apply_mutation_locked')) {
    /** Apply one mutation inside the caller's transaction. Caller owns commit/rollback. */
    function ark_wallet_apply_mutation_locked(mysqli $conn, int $resellerId, float $amount, string $type, string $refType, string $refId, string $note, string $actor, string $actorId, string $direction): array {
        $existing = ark_wallet_query_one($conn, 'SELECT id FROM wallet_mutations WHERE type=? AND ref_type=? AND ref_id=? LIMIT 1 FOR UPDATE', 'sss', [$type, $refType, $refId]);
        if ($existing) return ['ok' => true, 'status' => 'already_processed', 'message' => 'Mutasi ini sudah diproses.'];
        $reseller = ark_wallet_query_one($conn, 'SELECT balance FROM resellers WHERE id=? FOR UPDATE', 'i', [$resellerId]);
        if (!$reseller) return ['ok' => false, 'status' => 'reseller_not_found', 'message' => 'Akun reseller tidak ditemukan.'];
        $before = (float)$reseller['balance'];
        if ($direction === 'debit' && $before < $amount) return ['ok' => false, 'status' => 'insufficient_balance', 'message' => 'Saldo reseller tidak mencukupi.'];
        $after = round($direction === 'credit' ? $before + $amount : $before - $amount, 2);
        $update = ark_wallet_bind_execute($conn, 'UPDATE resellers SET balance=? WHERE id=?', 'di', [$after, $resellerId]);
        if (!$update['ok']) return ['ok' => false, 'status' => 'failed', 'message' => 'Pembaruan saldo gagal.'];
        $safeNote = function_exists('ark_censor_text') ? ark_censor_text($note) : '[REDACTED]';
        $insert = ark_wallet_bind_execute($conn, 'INSERT INTO wallet_mutations (reseller_id,type,amount,balance_before,balance_after,ref_type,ref_id,note,actor,actor_id,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())', 'isdddsssss', [$resellerId,$type,$amount,$before,$after,$refType,$refId,mb_substr($safeNote,0,500),$actor,mb_substr($actorId,0,100)]);
        if (!$insert['ok']) {
            if ($insert['errno'] === 1062) return ['ok' => true, 'status' => 'already_processed', 'message' => 'Mutasi ini sudah diproses.'];
            return ['ok' => false, 'status' => 'failed', 'message' => 'Pencatatan mutasi saldo gagal.'];
        }
        return ['ok' => true, 'status' => $direction === 'credit' ? 'credited' : 'debited', 'balance_before' => $before, 'balance_after' => $after, 'message' => $direction === 'credit' ? 'Saldo berhasil ditambahkan.' : 'Saldo berhasil dikurangi.'];
    }
}

if (!function_exists('ark_wallet_credit_atomic')) {
    function ark_wallet_credit_atomic(mysqli $conn, int $resellerId, float $amount, string $type, string $refType, string $refId, string $note, string $actor = 'system', string $actorId = 'system'): array {
        $allowedTypes = ['deposit', 'refund', 'admin_credit'];
        if ($resellerId < 1 || $amount <= 0 || !is_finite($amount) || $amount > 1000000000 || !in_array($type, $allowedTypes, true) || trim($refType) === '' || trim($refId) === '') {
            return ['ok' => false, 'status' => 'invalid', 'message' => 'Data mutasi saldo tidak valid.'];
        }
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('begin transaction failed');
            $mutation = ark_wallet_apply_mutation_locked($conn, $resellerId, $amount, $type, $refType, $refId, $note, $actor, $actorId, 'credit');
            if (($mutation['status'] ?? '') === 'already_processed') { $conn->rollback(); return $mutation; }
            if (empty($mutation['ok'])) throw new RuntimeException((string)($mutation['status'] ?? 'failed'));
            $conn->commit();
            return $mutation;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('ark_wallet_credit_atomic: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'failed', 'message' => 'Mutasi saldo gagal diproses.'];
        }
    }
}

if (!function_exists('ark_wallet_debit_atomic')) {
    function ark_wallet_debit_atomic(mysqli $conn, int $resellerId, float $amount, string $type, string $refType, string $refId, string $note, string $actor = 'system', string $actorId = 'system'): array {
        $allowedTypes = ['order_debit','admin_debit'];
        if ($resellerId < 1 || $amount <= 0 || !is_finite($amount) || $amount > 1000000000 || !in_array($type, $allowedTypes, true) || trim($refType) === '' || trim($refId) === '') {
            return ['ok' => false, 'status' => 'invalid', 'message' => 'Data mutasi saldo tidak valid.'];
        }
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('begin transaction failed');
            $mutation = ark_wallet_apply_mutation_locked($conn, $resellerId, $amount, $type, $refType, $refId, $note, $actor, $actorId, 'debit');
            if (($mutation['status'] ?? '') === 'already_processed') { $conn->rollback(); return $mutation; }
            if (empty($mutation['ok'])) { $conn->rollback(); return $mutation; }
            $conn->commit();
            return $mutation;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('ark_wallet_debit_atomic: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'failed', 'message' => 'Mutasi saldo gagal diproses.'];
        }
    }
}

if (!function_exists('ark_wallet_settle_deposit_paid')) {
    function ark_wallet_settle_deposit_paid(mysqli $conn, string $invoiceCode, float $receivedTotal, string $providerRef = '', string $actor = 'system'): array {
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('begin transaction failed');
            $deposit = ark_wallet_query_one($conn, 'SELECT * FROM reseller_deposits WHERE invoice_code=? LIMIT 1 FOR UPDATE', 's', [$invoiceCode]);
            if (!$deposit) { $conn->rollback(); return ['ok' => false, 'status' => 'invoice_not_found', 'message' => 'Invoice deposit tidak ditemukan.']; }
            if ($providerRef !== '' && !hash_equals((string)$deposit['provider_ref'], $providerRef)) { $conn->rollback(); return ['ok'=>false,'status'=>'provider_ref_mismatch','message'=>'Referensi provider tidak cocok.']; }
            if (abs((float)$deposit['total_pay'] - $receivedTotal) > 0.001) { $conn->rollback(); return ['ok' => false, 'status' => 'amount_mismatch', 'message' => 'Nominal pembayaran tidak cocok.']; }
            if ((string)$deposit['status'] === 'paid') { $conn->commit(); return ['ok' => true, 'status' => 'duplicate', 'message' => 'Deposit sudah diproses.']; }
            if ((string)$deposit['status'] !== 'pending') { $conn->commit(); return ['ok' => false, 'status' => 'invalid_status', 'message' => 'Status invoice tidak dapat dikreditkan.']; }
            $credit = ark_wallet_apply_mutation_locked($conn, (int)$deposit['reseller_id'], (float)$deposit['amount'], 'deposit', 'reseller_deposit', (string)$deposit['invoice_code'], 'Deposit QRIS ShopeePay', 'system', $actor, 'credit');
            if (($credit['status'] ?? '') === 'already_processed') { $conn->rollback(); return ['ok'=>true,'status'=>'duplicate','message'=>'Mutasi deposit sudah diproses.']; }
            if (empty($credit['ok']) || ($credit['status'] ?? '') !== 'credited') { $conn->rollback(); return ['ok' => false, 'status' => 'failed', 'message' => 'Saldo deposit gagal dikreditkan.']; }
            $update = ark_wallet_bind_execute($conn, "UPDATE reseller_deposits SET status='paid', provider_ref=IF(?='',provider_ref,?), paid_at=IFNULL(paid_at,NOW()), updated_at=NOW() WHERE id=? AND status='pending'", 'ssi', [$providerRef,$providerRef,(int)$deposit['id']]);
            if (!$update['ok']) throw new RuntimeException('deposit status update failed: ' . $update['error']);
            $conn->commit();
            return ['ok' => true, 'status' => 'credited', 'amount' => (float)$deposit['amount'], 'message' => 'Saldo deposit berhasil ditambahkan.'];
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('ark_wallet_settle_deposit_paid: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'failed', 'message' => 'Deposit gagal diproses.'];
        }
    }
}

if (!function_exists('ark_wallet_create_deposit')) {
    function ark_wallet_create_deposit(mysqli $conn, int $resellerId, int $amount): array {
        $calc = ark_wallet_calc_deposit_fee($amount);
        if (empty($calc['ok'])) return $calc;
        if ($resellerId < 1) return ['ok'=>false,'status'=>'invalid_reseller','message'=>'Akun reseller tidak valid.'];
        if (!ark_wallet_schema_ready($conn)) return ['ok'=>false,'status'=>'migration_missing','message'=>'Fitur saldo belum siap. Hubungi admin.'];
        $pending = ark_wallet_query_one($conn, "SELECT COUNT(*) AS c FROM reseller_deposits WHERE reseller_id=? AND status='pending' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)", 'i', [$resellerId]);
        if (!is_array($pending) || !array_key_exists('c',$pending)) return ['ok'=>false,'status'=>'database_error','message'=>'Status invoice pending belum dapat diperiksa. Coba lagi.'];
        if ((int)($pending['c'] ?? 0) >= 3) {
            if (function_exists('ark_log_anomaly')) ark_log_anomaly('rate_limit','reseller_deposit','blocked',['reason'=>'Batas invoice pending reseller tercapai','hit_count'=>'3/3']);
            return ['ok'=>false,'status'=>'pending_limit','message'=>'Maksimal 3 invoice pending dalam satu jam.'];
        }
        if (!ark_wallet_deposit_rate_allowed($resellerId)) {
            if (function_exists('ark_log_anomaly')) ark_log_anomaly('rate_limit','reseller_deposit','blocked',['reason'=>'Batas pembuatan invoice 3 per 10 menit tercapai','hit_count'=>'3/3']);
            return ['ok'=>false,'status'=>'rate_limited','message'=>'Terlalu banyak permintaan deposit. Coba lagi dalam beberapa menit.'];
        }
        $invoiceCode = 'DEP-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $callbackUrl = ark_wallet_callback_url($invoiceCode);
        if (!is_string($callbackUrl) || $callbackUrl === '') return ['ok'=>false,'status'=>'callback_url_unavailable','message'=>'URL callback HTTPS tidak dapat divalidasi. Hubungi admin.'];
        if (!function_exists('shopee_request')) require_once __DIR__ . '/shopee.php';
        $pg = shopee_request('/api/v1/payment/shopee/create', ['amount'=>(int)$calc['total_pay'],'description'=>'Deposit reseller ' . $invoiceCode,'callbackUrl'=>$callbackUrl]);
        if (empty($pg['ok'])) {
            ark_wallet_log_provider_failure('create',$pg,'provider_http_error',['invoice_code'=>$invoiceCode,'requested_base'=>(int)$calc['total_pay']]);
            return ['ok'=>false,'status'=>'provider_error','message'=>'Pembayaran QRIS belum dapat dibuat. Coba lagi beberapa saat atau hubungi admin.'];
        }
        $data = is_array($pg['data'] ?? null) ? $pg['data'] : [];
        $sources = ark_wallet_provider_sources($pg);
        $requestedBase = (int)$calc['total_pay'];
        $transactionId = ark_wallet_provider_txid($sources);
        $reportedBaseRaw = ark_wallet_provider_find($sources, ['baseAmount','base_amount','base']);
        $reportedBase = $reportedBaseRaw === null ? (float)$requestedBase : ark_wallet_provider_number($reportedBaseRaw);
        $providerFeeRaw = ark_wallet_provider_find($sources, ['fee','pgFee','providerFee','provider_fee','pg_fee','gatewayFee','gateway_fee']);
        $providerFee = $providerFeeRaw === null ? 0.0 : ark_wallet_provider_number($providerFeeRaw);
        $reportedAmountRaw = ark_wallet_provider_find($sources, ['totalAmount','total_amount','payAmount','pay_amount','amount']);
        $reportedAmount = ark_wallet_provider_number($reportedAmountRaw);
        $amountDerived = false;
        if ($reportedAmount === null && $reportedAmountRaw === null && $reportedBase !== null && $providerFee !== null) {
            $reportedAmount = round($reportedBase + $providerFee, 2);
            $amountDerived = true;
        }
        $statusRaw = ark_wallet_provider_find($sources, ['status','paymentStatus','payment_status']);
        $statusInput = is_scalar($statusRaw) ? $statusRaw : 'pending';
        $status = function_exists('shopee_status_norm') ? shopee_status_norm($statusInput) : strtolower(trim((string)$statusInput));
        [$qr, $paymentUrl] = ark_wallet_provider_qr_fields($sources);
        $baseOk = $reportedBase !== null && abs($reportedBase - (float)$requestedBase) <= 0.01;
        $amountOk = $reportedAmount !== null && $reportedAmount > 0 && $reportedAmount + 0.001 >= (float)$requestedBase;
        $feeOk = $providerFee !== null && $providerFee >= 0;
        $statusOk = in_array($status, ['pending','paid'], true);
        if ($transactionId === '') {
            ark_wallet_log_provider_failure('create',$pg,'missing_transaction_id',['invoice_code'=>$invoiceCode,'requested_base'=>$requestedBase,'reported_base'=>$reportedBase,'reported_amount'=>$reportedAmount,'reported_fee'=>$providerFee,'normalized_status'=>$status]);
            error_log('ShopeePay create returned no transactionId for '.$invoiceCode.'; remote payment cannot be canceled automatically.');
            return ['ok'=>false,'status'=>'provider_invalid_response','message'=>'ID transaksi pembayaran tidak tersedia. Hubungi admin sebelum mencoba kembali.'];
        }
        if (!$baseOk || !$amountOk || !$feeOk || !$statusOk) {
            $reasons = [];
            if (!$baseOk) $reasons[] = 'base_mismatch_or_invalid';
            if (!$amountOk) $reasons[] = 'amount_missing_or_invalid';
            if (!$feeOk) $reasons[] = 'fee_invalid';
            if (!$statusOk) $reasons[] = 'status_not_payable';
            ark_wallet_log_provider_failure('create',$pg,implode(',',$reasons),['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'requested_base'=>$requestedBase,'reported_base'=>$reportedBase,'reported_amount'=>$reportedAmount,'reported_fee'=>$providerFee,'normalized_status'=>$status]);
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'provider response validation failed: '.implode(',',$reasons));
            return ['ok'=>false,'status'=>'provider_invalid_response','message'=>'Respons pembayaran QRIS tidak valid. Coba lagi atau hubungi admin.'];
        }
        if ($amountDerived) {
            ark_wallet_log_provider_failure('create',$pg,'amount_derived_from_base_and_fee',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'requested_base'=>$requestedBase,'derived_amount'=>$reportedAmount,'reported_fee'=>$providerFee]);
        }
        if ($qr === '' && $paymentUrl === '') {
            ark_wallet_log_provider_failure('create',$pg,'qr_missing_status_refresh',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'normalized_status'=>$status]);
            $statusPg = shopee_request('/api/v1/payment/shopee/status', ['transactionId'=>$transactionId]);
            if (!empty($statusPg['ok'])) {
                [$qrRefresh, $urlRefresh] = ark_wallet_provider_qr_fields(ark_wallet_provider_sources($statusPg));
                if ($qrRefresh !== '' || $urlRefresh !== '') {
                    $qr = $qrRefresh;
                    $paymentUrl = $urlRefresh;
                } else {
                    ark_wallet_log_provider_failure('status',$statusPg,'qr_still_missing',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId]);
                }
            } else {
                ark_wallet_log_provider_failure('status',$statusPg,'qr_refresh_http_error',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId]);
            }
        }
        $rawExpiry = trim((string)(ark_wallet_provider_find($sources, ['expiredAt','expired_at','expiresAt','expires_at','expiry','expire_at']) ?? ''));
        if ($rawExpiry === '') {
            $expiryTs = time() + 900;
        } else {
            $expiryTs = strtotime($rawExpiry);
            if ($expiryTs === false) {
                ark_wallet_log_provider_failure('create',$pg,'expiry_parse_failed',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'expires_at'=>$rawExpiry]);
                $expiryTs = time() + 900;
            } elseif ($expiryTs <= time()) {
                ark_wallet_log_provider_failure('create',$pg,'expiry_not_future',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'expires_at'=>$rawExpiry]);
                ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'provider expiry already past');
                return ['ok'=>false,'status'=>'provider_invalid_expiry','message'=>'Masa berlaku QRIS tidak valid. Coba lagi atau hubungi admin.'];
            }
        }
        if ($expiryTs <= time()) {
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'provider expiry invalid');
            return ['ok'=>false,'status'=>'provider_invalid_expiry','message'=>'Masa berlaku QRIS tidak valid. Coba lagi atau hubungi admin.'];
        }
        $expiry = date('Y-m-d H:i:s', $expiryTs);
        $actualTotal=round((float)$reportedAmount,2);
        $combinedFee=round(max(0.0, $actualTotal - (float)$calc['amount']), 2);
        $addedProviderFee=round(max(0.0, $actualTotal - (float)$requestedBase), 2);
        if ($addedProviderFee > 0.01) {
            ark_wallet_log_provider_failure('create',$pg,'provider_fee_difference',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'requested_base'=>$requestedBase,'actual_total'=>$actualTotal,'added_fee'=>$addedProviderFee,'reported_fee'=>$providerFee]);
        }
        $insert = ark_wallet_bind_execute($conn, 'INSERT INTO reseller_deposits (reseller_id,invoice_code,amount,fee,total_pay,provider,provider_ref,qr_payload,payment_url,status,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', 'isdddssssssss', [$resellerId,$invoiceCode,$calc['amount'],$combinedFee,$actualTotal,ARK_WALLET_PROVIDER,$transactionId,$qr,$paymentUrl,'pending',$expiry,date('Y-m-d H:i:s'),date('Y-m-d H:i:s')]);
        if (!$insert['ok']) {
            ark_wallet_log_provider_failure('create',$pg,'local_persist_failed',['invoice_code'=>$invoiceCode,'transaction_id'=>$transactionId,'db_error'=>$insert['error']]);
            error_log('ark_wallet_create_deposit insert failed: ' . $insert['error']);
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'local persistence failed');
            return ['ok'=>false,'status'=>'database_error','message'=>'Invoice QRIS tidak dapat disimpan. Coba lagi.'];
        }
        if ($status==='paid') {
            $settlement=ark_wallet_settle_deposit_paid($conn,$invoiceCode,$actualTotal,$transactionId,'create_response');
            if (empty($settlement['ok'])) return ['ok'=>false,'status'=>$settlement['status']??'failed','message'=>$settlement['message']??'Pembayaran terdeteksi tetapi saldo belum terverifikasi.','invoice_code'=>$invoiceCode];
        }
        return ['ok'=>true,'status'=>$status,'message'=>'Invoice deposit berhasil dibuat.','invoice_code'=>$invoiceCode,'provider_ref'=>$transactionId,'amount'=>$calc['amount'],'fee'=>$combinedFee,'service_fee'=>$calc['fee'],'provider_fee'=>$addedProviderFee,'total_pay'=>$actualTotal,'qr_payload'=>$qr,'payment_url'=>$paymentUrl,'expires_at'=>$expiry,'callback_url'=>$callbackUrl];
    }
}

if (!function_exists('ark_wallet_check_deposit_status')) {
    function ark_wallet_check_deposit_status(mysqli $conn, string $invoiceCode, int $resellerId): array {
        if (!ark_wallet_schema_ready($conn)) return ['ok'=>false,'status'=>'migration_missing','message'=>'Fitur saldo belum siap. Hubungi admin.'];
        $deposit = ark_wallet_query_one($conn, 'SELECT * FROM reseller_deposits WHERE invoice_code=? AND reseller_id=? LIMIT 1', 'si', [$invoiceCode,$resellerId]);
        if (!$deposit) return ['ok'=>false,'status'=>'invoice_not_found','message'=>'Invoice deposit tidak ditemukan.'];
        if ((string)$deposit['status'] === 'paid') return ['ok'=>true,'status'=>'paid','message'=>'Deposit sudah masuk.','deposit'=>$deposit];
        if ((string)$deposit['status'] !== 'pending') return ['ok'=>true,'status'=>(string)$deposit['status'],'message'=>'Invoice tidak lagi pending.','deposit'=>$deposit];
        if (!function_exists('shopee_request')) require_once __DIR__ . '/shopee.php';
        $pg = shopee_request('/api/v1/payment/shopee/status', ['transactionId'=>(string)$deposit['provider_ref']]);
        if (empty($pg['ok'])) {
            ark_wallet_log_provider_failure('status',$pg,'provider_http_error',['invoice_code'=>$invoiceCode,'transaction_id'=>(string)$deposit['provider_ref']]);
            return ['ok'=>false,'status'=>'provider_error','message'=>'Status QRIS belum dapat diperiksa. Coba lagi.'];
        }
        $sources = ark_wallet_provider_sources($pg);
        $statusRaw = ark_wallet_provider_find($sources, ['status','paymentStatus','payment_status']);
        if ($statusRaw === null || !is_scalar($statusRaw) || trim((string)$statusRaw) === '') {
            ark_wallet_log_provider_failure('status',$pg,'status_missing',['invoice_code'=>$invoiceCode,'transaction_id'=>(string)$deposit['provider_ref']]);
            return ['ok'=>false,'status'=>'provider_invalid_response','message'=>'Status QRIS belum dapat diverifikasi. Coba lagi.'];
        }
        $providerStatus = function_exists('shopee_status_norm') ? shopee_status_norm($statusRaw) : strtolower(trim((string)$statusRaw));
        if (in_array($providerStatus, ['pending','paid'], true)) {
            $currentQr = trim((string)($deposit['qr_payload'] ?? ''));
            $currentUrl = trim((string)($deposit['payment_url'] ?? ''));
            if ($currentQr === '' || $currentUrl === '') {
                [$refreshQr, $refreshUrl] = ark_wallet_provider_qr_fields($sources);
                $nextQr = $currentQr !== '' ? $currentQr : $refreshQr;
                $nextUrl = $currentUrl !== '' ? $currentUrl : $refreshUrl;
                if ($nextQr !== $currentQr || $nextUrl !== $currentUrl) {
                    ark_wallet_bind_execute($conn, 'UPDATE reseller_deposits SET qr_payload=?,payment_url=?,updated_at=NOW() WHERE id=? AND status=\'pending\'', 'ssi', [$nextQr,$nextUrl,(int)$deposit['id']]);
                    $deposit['qr_payload'] = $nextQr;
                    $deposit['payment_url'] = $nextUrl;
                }
            }
        }
        if ($providerStatus === 'paid') {
            $reportedRaw = ark_wallet_provider_find($sources, ['totalAmount','total_amount','payAmount','pay_amount','amount']);
            $reported = ark_wallet_provider_number($reportedRaw);
            if ($reported === null || $reported <= 0) {
                ark_wallet_log_provider_failure('status',$pg,'paid_amount_missing_or_invalid',['invoice_code'=>$invoiceCode,'transaction_id'=>(string)$deposit['provider_ref'],'stored_total_pay'=>(float)$deposit['total_pay']]);
                return ['ok'=>false,'status'=>'amount_unverified','message'=>'Nominal pembayaran belum dapat diverifikasi.'];
            }
            if (isset($deposit['total_pay']) && abs((float)$deposit['total_pay'] - $reported) > 0.001) {
                ark_wallet_log_provider_failure('status',$pg,'amount_mismatch',['invoice_code'=>$invoiceCode,'transaction_id'=>(string)$deposit['provider_ref'],'stored_total_pay'=>(float)$deposit['total_pay'],'reported_amount'=>$reported]);
                ark_log_webhook('shopee', $invoiceCode, $reported, 'amount_mismatch', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Nominal status PG tidak cocok dengan total invoice deposit.','payload'=>['status'=>(string)$statusRaw,'amount'=>$reported]]);
                return ['ok'=>false,'status'=>'amount_mismatch','message'=>'Nominal pembayaran tidak cocok.','deposit'=>$deposit];
            }
            $settle = ark_wallet_settle_deposit_paid($conn, $invoiceCode, $reported, (string)$deposit['provider_ref'], 'status_poll');
            $fresh = ark_wallet_query_one($conn, 'SELECT * FROM reseller_deposits WHERE invoice_code=? AND reseller_id=? LIMIT 1', 'si', [$invoiceCode,$resellerId]);
            $settle['deposit'] = $fresh;
            return $settle;
        }
        if (in_array($providerStatus, ['expired','cancelled'], true)) {
            $localStatus = $providerStatus === 'expired' ? 'expired' : 'failed';
            ark_wallet_bind_execute($conn, 'UPDATE reseller_deposits SET status=?,updated_at=NOW() WHERE id=? AND status=\'pending\'', 'si', [$localStatus,(int)$deposit['id']]);
            return ['ok'=>true,'status'=>$localStatus,'message'=>'Invoice QRIS sudah berakhir.'];
        }
        return ['ok'=>true,'status'=>'pending','message'=>'Pembayaran belum terdeteksi.','deposit'=>$deposit];
    }
}

if (!function_exists('ark_wallet_process_verified_callback')) {
    /** Process only already MD5-verified Shopee callbacks explicitly marked as DEP invoices. */
    function ark_wallet_process_verified_callback(mysqli $conn, array $data, string $invoiceCode, string $transactionId, string $status): array {
        $invoiceCode = trim($invoiceCode);
        if ($invoiceCode === '') $invoiceCode = trim((string)($data['reference_id'] ?? ($data['invoice'] ?? '')));
        if ($invoiceCode === '') {
            $description = (string)($data['description'] ?? '');
            if (preg_match('/\b(DEP-[0-9]{12}-[A-F0-9]{6})\b/i', $description, $match)) $invoiceCode = strtoupper($match[1]);
        }
        if (!preg_match('/^DEP-/i', $invoiceCode)) {
            return ['handled'=>false,'ok'=>true,'status'=>'not_deposit','message'=>'Bukan invoice deposit.'];
        }
        if (!preg_match('/^DEP-[0-9]{12}-[A-F0-9]{6}$/i', $invoiceCode)) {
            ark_log_webhook('shopee', $invoiceCode, 0, 'invoice_not_found', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Format invoice deposit tidak valid.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'invoice_not_found','message'=>'Invoice deposit tidak ditemukan.'];
        }
        $known = ark_wallet_query_one($conn, 'SELECT invoice_code,total_pay,provider_ref,status FROM reseller_deposits WHERE invoice_code=? LIMIT 1', 's', [$invoiceCode]);
        if (!$known) {
            ark_log_webhook('shopee', $invoiceCode, 0, 'invoice_not_found', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Invoice deposit tidak ditemukan.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'invoice_not_found','message'=>'Invoice deposit tidak ditemukan.'];
        }
        if ((string)$known['provider_ref'] !== $transactionId) {
            ark_log_webhook('shopee', $invoiceCode, 0, 'failed', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Provider reference tidak cocok.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'failed','message'=>'Provider reference tidak cocok.'];
        }
        if ((string)($data['reference_id'] ?? $invoiceCode) !== $invoiceCode) {
            ark_log_webhook('shopee', $invoiceCode, 0, 'failed', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Reference deposit tidak cocok.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'failed','message'=>'Reference deposit tidak cocok.'];
        }
        $normalizedStatus = function_exists('shopee_status_norm') ? shopee_status_norm($status) : strtolower($status);
        if ($normalizedStatus === 'paid' && isset($data['amount']) && is_numeric($data['amount']) && abs((float)$data['amount'] - (float)$known['total_pay']) > 0.001) {
            ark_log_webhook('shopee', $invoiceCode, (float)$data['amount'], 'amount_mismatch', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Nominal callback tidak sama dengan total invoice deposit.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'amount_mismatch','message'=>'Nominal pembayaran tidak cocok.'];
        }
        if ($normalizedStatus === 'expired' || $normalizedStatus === 'cancelled') {
            $localStatus = $normalizedStatus === 'expired' ? 'expired' : 'failed';
            ark_wallet_bind_execute($conn, 'UPDATE reseller_deposits SET status=?,updated_at=NOW() WHERE invoice_code=? AND status=\'pending\'', 'ss', [$localStatus,$invoiceCode]);
            ark_log_webhook('shopee', $invoiceCode, (float)$known['total_pay'], 'failed', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Invoice deposit ' . $localStatus . '.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>$localStatus,'message'=>'Invoice deposit berakhir.'];
        }
        if ($normalizedStatus === 'pending') {
            ark_log_webhook('shopee', $invoiceCode, (float)$known['total_pay'], 'processed', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Callback deposit belum berstatus paid.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'pending','message'=>'Deposit belum dibayar.'];
        }
        if ($normalizedStatus !== 'paid') {
            ark_log_webhook('shopee', $invoiceCode, (float)$known['total_pay'], 'failed', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Status deposit PG tidak didukung.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'failed','message'=>'Status deposit PG tidak didukung.'];
        }
        $receivedTotal = $data['amount'] ?? ($data['totalAmount'] ?? null);
        if (!is_numeric($receivedTotal)) {
            ark_log_webhook('shopee', $invoiceCode, (float)$known['total_pay'], 'amount_mismatch', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Callback tidak menyertakan nominal pembayaran terverifikasi.','payload'=>$data]);
            return ['handled'=>true,'ok'=>true,'status'=>'amount_mismatch','message'=>'Nominal pembayaran tidak dapat diverifikasi.'];
        }
        $settlement = ark_wallet_settle_deposit_paid($conn, $invoiceCode, (float)$receivedTotal, $transactionId, 'webhook');
        $logStatus = ['credited'=>'processed','duplicate'=>'duplicate','amount_mismatch'=>'amount_mismatch','invoice_not_found'=>'invoice_not_found','failed'=>'failed','invalid_status'=>'failed'][$settlement['status'] ?? 'failed'] ?? 'failed';
        ark_log_webhook('shopee', $invoiceCode, (float)$receivedTotal, $logStatus, ['signature_valid'=>true,'http_code'=>200,'reason'=>(string)($settlement['message'] ?? ''),'payload'=>$data]);
        return ['handled'=>true,'ok'=>true,'status'=>$logStatus,'message'=>(string)($settlement['message'] ?? '')];
    }
}

if (!function_exists('ark_wallet_resolve_callback_candidate')) {
    /** Identify DEP callback from explicit invoice metadata or stored PG reference. */
    function ark_wallet_resolve_callback_candidate(mysqli $conn, array $data, string $queryInvoice, string $transactionId): array {
        $invoice = trim((string)($data['reference_id'] ?? ($data['invoice'] ?? $queryInvoice)));
        if ($invoice === '') {
            $description = (string)($data['description'] ?? '');
            if (preg_match('/\b(DEP-[0-9]{12}-[A-F0-9]{6})\b/i', $description, $match)) $invoice = strtoupper($match[1]);
        }
        $candidate = preg_match('/^DEP-/i', $invoice) === 1;
        $row = null;
        if ($candidate) {
            $row = ark_wallet_query_one($conn, 'SELECT invoice_code,provider_ref FROM reseller_deposits WHERE invoice_code=? LIMIT 1', 's', [$invoice]);
        } elseif ($transactionId !== '') {
            $row = ark_wallet_query_one($conn, 'SELECT invoice_code,provider_ref FROM reseller_deposits WHERE provider_ref=? LIMIT 1', 's', [$transactionId]);
        }
        if ($row) { $invoice = (string)$row['invoice_code']; $candidate = true; }
        if (!$candidate && $invoice !== '') return ['candidate'=>false,'invoice_code'=>'','deposit'=>null];
        return ['candidate'=>$candidate,'invoice_code'=>$invoice,'deposit'=>$row];
    }
}
?>
