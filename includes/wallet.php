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
        if (empty($pg['ok'])) return ['ok'=>false,'status'=>'provider_error','message'=>(string)($pg['error'] ?? 'PG menolak pembuatan QRIS.')];
        $data = is_array($pg['data'] ?? null) ? $pg['data'] : [];
        $transactionId = trim((string)($data['transactionId'] ?? ''));
        $reportedAmount = isset($data['amount']) && is_numeric($data['amount']) ? (float)$data['amount'] : (float)$calc['total_pay'];
        $status = function_exists('shopee_status_norm') ? shopee_status_norm($data['status'] ?? 'pending') : 'pending';
        $qr = (string)($data['qr_string'] ?? '');
        $paymentUrl = (string)($data['paymentUrl'] ?? ($data['payment_url'] ?? ($data['url'] ?? '')));
        if ($paymentUrl !== '' && !preg_match('#^https://#i', $paymentUrl)) $paymentUrl = '';
        $reportedBaseRaw=$data['baseAmount'] ?? ($data['base_amount'] ?? null);
        $reportedBase=is_numeric($reportedBaseRaw)?(float)$reportedBaseRaw:(float)$calc['total_pay'];
        $providerFeeRaw=$data['fee'] ?? 0;
        $providerFee=is_numeric($providerFeeRaw)?max(0,(float)$providerFeeRaw):0.0;
        $baseMatchesRequest=abs($reportedBase-(float)$calc['total_pay'])<=0.001;
        $amountContractValid=$baseMatchesRequest && $reportedAmount>0 && $reportedAmount >= (float)$calc['total_pay'] && abs($reportedAmount-((float)$calc['total_pay']+$providerFee))<=0.001;
        if ($transactionId === '') {
            error_log('ShopeePay create returned no transactionId for '.$invoiceCode.'; remote payment cannot be canceled automatically.');
            return ['ok'=>false,'status'=>'provider_invalid_response','message'=>'PG tidak mengirim ID transaksi. Hubungi admin sebelum mencoba kembali.'];
        }
        if (!$amountContractValid || !in_array($status,['pending','paid'],true) || ($qr === '' && $paymentUrl === '')) {
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'provider response amount/status/QR mismatch');
            return ['ok'=>false,'status'=>'provider_invalid_response','message'=>'Respons QRIS PG tidak lengkap atau nominal tidak cocok.'];
        }
        $rawExpiry = trim((string)($data['expiredAt'] ?? ''));
        $expiryTs = $rawExpiry !== '' ? strtotime($rawExpiry) : time() + 900;
        if ($expiryTs === false || $expiryTs <= time()) {
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'provider expiry invalid');
            return ['ok'=>false,'status'=>'provider_invalid_expiry','message'=>'Masa berlaku QRIS dari PG tidak valid.'];
        }
        $expiry = date('Y-m-d H:i:s', $expiryTs);
        $providerFeeAmount=(float)$providerFee;
        $combinedFee=round((float)$calc['fee']+$providerFeeAmount,2);
        $actualTotal=round((float)$reportedAmount,2);
        $insert = ark_wallet_bind_execute($conn, 'INSERT INTO reseller_deposits (reseller_id,invoice_code,amount,fee,total_pay,provider,provider_ref,qr_payload,payment_url,status,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', 'isdddssssssss', [$resellerId,$invoiceCode,$calc['amount'],$combinedFee,$actualTotal,ARK_WALLET_PROVIDER,$transactionId,$qr,$paymentUrl,'pending',$expiry,date('Y-m-d H:i:s'),date('Y-m-d H:i:s')]);
        if (!$insert['ok']) {
            error_log('ark_wallet_create_deposit insert failed: ' . $insert['error']);
            ark_wallet_compensate_provider_invoice($transactionId,$invoiceCode,'local persistence failed');
            return ['ok'=>false,'status'=>'database_error','message'=>'Invoice QRIS tidak dapat disimpan. Coba lagi.'];
        }
        if ($status==='paid') {
            $settlement=ark_wallet_settle_deposit_paid($conn,$invoiceCode,$actualTotal,$transactionId,'create_response');
            if (empty($settlement['ok'])) return ['ok'=>false,'status'=>$settlement['status']??'failed','message'=>$settlement['message']??'Pembayaran terdeteksi tetapi saldo belum terverifikasi.','invoice_code'=>$invoiceCode];
        }
        return ['ok'=>true,'status'=>$status,'message'=>'Invoice deposit berhasil dibuat.','invoice_code'=>$invoiceCode,'provider_ref'=>$transactionId,'amount'=>$calc['amount'],'fee'=>$combinedFee,'service_fee'=>$calc['fee'],'provider_fee'=>$providerFeeAmount,'total_pay'=>$actualTotal,'qr_payload'=>$qr,'payment_url'=>$paymentUrl,'expires_at'=>$expiry,'callback_url'=>$callbackUrl];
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
        if (empty($pg['ok'])) return ['ok'=>false,'status'=>'provider_error','message'=>'Status QRIS belum dapat diperiksa. Coba lagi.'];
        $data = is_array($pg['data'] ?? null) ? $pg['data'] : [];
        $providerStatus = function_exists('shopee_status_norm') ? shopee_status_norm($data['status'] ?? 'pending') : 'pending';
        if ($providerStatus === 'paid') {
            $reported = $data['amount'] ?? ($data['totalAmount'] ?? null);
            if (!is_numeric($reported)) return ['ok'=>false,'status'=>'amount_unverified','message'=>'Nominal pembayaran belum dapat diverifikasi dari PG.'];
            if (isset($deposit['total_pay']) && abs((float)$deposit['total_pay'] - (float)$reported) > 0.001) {
                ark_log_webhook('shopee', $invoiceCode, (float)$reported, 'amount_mismatch', ['signature_valid'=>true,'http_code'=>200,'reason'=>'Nominal status PG tidak cocok dengan total invoice deposit.','payload'=>['status'=>$data['status']??'','amount'=>(float)$reported]]);
                return ['ok'=>false,'status'=>'amount_mismatch','message'=>'Nominal pembayaran tidak cocok.','deposit'=>$deposit];
            }
            $settle = ark_wallet_settle_deposit_paid($conn, $invoiceCode, (float)$reported, (string)$deposit['provider_ref'], 'status_poll');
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
