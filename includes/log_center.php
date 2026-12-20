<?php
/**
 * ====================================================================
 * ArkPrem - LOG CENTER (Auth, Webhook, Audit, Anomaly Logging)
 * ====================================================================
 * Fail-safe logging: semua insert dibungkus try/catch agar tidak
 * crash login, order, atau webhook bila table belum ada atau insert gagal.
 * ====================================================================
 */

if (!function_exists('ark_log_auth')) {
    /**
     * Catat percobaan login Admin & Reseller.
     * @param string $channel 'admin' | 'reseller'
     * @param string $username username yang dicoba
     * @param string $status 'success' | 'password_wrong' | 'account_not_found' | 'blocked' | 'logout'
     * @param array $ctx ['ip' => '', 'user_agent' => '', 'password_length' => 0, 'attempts' => '3/5']
     */
    function ark_log_auth(string $channel, string $username, string $status, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $ip = mb_substr((string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 64);
            $ua = mb_substr((string)($ctx['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
            $pw_len = max(0, (int)($ctx['password_length'] ?? 0));
            $attempts = mb_substr((string)($ctx['attempts'] ?? ''), 0, 16);
            
            $stmt = mysqli_prepare($conn, "INSERT INTO auth_logs (channel, username, status, ip_address, user_agent, password_length, attempts, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'sssssis', $channel, $username, $status, $ip, $ua, $pw_len, $attempts);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
        } catch (Throwable $e) {
            error_log('ark_log_auth silent fail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ark_log_webhook')) {
    /**
     * Catat callback webhook pembayaran.
     * @param string $provider 'shopee' | 'arbakti'
     * @param string $invoice trx_local / invoice
     * @param float $amount nominal tagihan
     * @param string $status 'processed' | 'duplicate' | 'signature_invalid' | 'amount_mismatch' | 'invoice_not_found' | 'failed'
     * @param array $ctx ['signature_valid' => bool, 'http_code' => 200, 'reason' => '', 'payload' => [], 'ip' => '']
     */
    function ark_log_webhook(string $provider, string $invoice, float $amount, string $status, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $sig_valid = isset($ctx['signature_valid']) ? (int)(bool)$ctx['signature_valid'] : null;
            $http = (int)($ctx['http_code'] ?? 0);
            $reason = mb_substr((string)($ctx['reason'] ?? ''), 0, 500);
            $ip = mb_substr((string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 64);
            
            $payload = is_array($ctx['payload'] ?? null) ? $ctx['payload'] : [];
            $censored = ark_censor_sensitive($payload);
            $json = (string)json_encode($censored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            
            $stmt = mysqli_prepare($conn, "INSERT INTO webhook_logs (provider, invoice, amount, status, signature_valid, http_code, reason, payload, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ssdsiisss', $provider, $invoice, $amount, $status, $sig_valid, $http, $reason, $json, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
        } catch (Throwable $e) {
            error_log('ark_log_webhook silent fail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ark_log_audit')) {
    /**
     * Catat aktivitas admin & reseller di panel.
     * @param string $actor 'admin' | 'reseller'
     * @param string $actor_id username atau ID
     * @param string $module 'products' | 'manual' | 'coupons' | 'settings' | 'resellers'
     * @param string $action 'create' | 'update' | 'delete' | 'topup_balance' | 'change_status'
     * @param string $target target ID atau nama item
     * @param array $ctx ['before' => '', 'after' => '', 'ip' => '']
     */
    function ark_log_audit(string $actor, string $actor_id, string $module, string $action, string $target, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $before = mb_substr((string)($ctx['before'] ?? ''), 0, 500);
            $after = mb_substr((string)($ctx['after'] ?? ''), 0, 500);
            $ip = mb_substr((string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 64);
            
            // Sensor nilai sensitif di before/after
            $before = preg_replace('/(api.?key|secret|token|password)\s*[:=]\s*\S+/i', '$1: [REDACTED]', $before);
            $after = preg_replace('/(api.?key|secret|token|password)\s*[:=]\s*\S+/i', '$1: [REDACTED]', $after);
            
            $stmt = mysqli_prepare($conn, "INSERT INTO audit_logs (actor, actor_id, module, action, target, before_value, after_value, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ssssssss', $actor, $actor_id, $module, $action, $target, $before, $after, $ip);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
        } catch (Throwable $e) {
            error_log('ark_log_audit silent fail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ark_log_anomaly')) {
    /**
     * Catat voucher & traffic anomali (rate limit, spam, voucher abuse).
     * @param string $type 'voucher' | 'rate_limit' | 'spam'
     * @param string $endpoint endpoint atau kode voucher
     * @param string $result 'success' | 'failed' | 'blocked' | 'expired' | 'quota_exceeded' | 'min_order_not_met'
     * @param array $ctx ['reason' => '', 'ip' => '', 'user_agent' => '', 'hit_count' => '12/10']
     */
    function ark_log_anomaly(string $type, string $endpoint, string $result, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $reason = mb_substr((string)($ctx['reason'] ?? ''), 0, 500);
            $ip = mb_substr((string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 64);
            $ua = mb_substr((string)($ctx['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
            $hits = mb_substr((string)($ctx['hit_count'] ?? ''), 0, 16);
            
            $stmt = mysqli_prepare($conn, "INSERT INTO anomaly_logs (type, endpoint, result, reason, ip_address, user_agent, hit_count, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'sssssss', $type, $endpoint, $result, $reason, $ip, $ua, $hits);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }
        } catch (Throwable $e) {
            error_log('ark_log_anomaly silent fail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ark_censor_sensitive')) {
    /**
     * Sensor data sensitif di array payload (recursive).
     */
    function ark_censor_sensitive(array $data): array {
        $sensitive = ['api_key', 'apikey', 'secret', 'token', 'signature', 'password', 'authorization', 'auth'];
        $result = [];
        foreach ($data as $k => $v) {
            $key_lower = strtolower((string)$k);
            $is_sensitive = false;
            foreach ($sensitive as $pattern) {
                if (strpos($key_lower, $pattern) !== false) {
                    $is_sensitive = true;
                    break;
                }
            }
            if ($is_sensitive) {
                $str = (string)$v;
                $result[$k] = strlen($str) > 4 ? '••••' . substr($str, -4) : '••••';
            } elseif (is_array($v)) {
                $result[$k] = ark_censor_sensitive($v);
            } else {
                $result[$k] = mb_substr((string)$v, 0, 500);
            }
        }
        return $result;
    }
}

if (!function_exists('ark_parse_user_agent')) {
    /**
     * Parser UA ringkas: ekstrak OS & browser tanpa library.
     */
    function ark_parse_user_agent(string $ua): string {
        if ($ua === '') return 'Unknown';
        $os = 'Unknown OS';
        $browser = 'Unknown Browser';
        
        // OS detection
        if (preg_match('/Windows NT 10/i', $ua)) $os = 'Windows 10';
        elseif (preg_match('/Windows NT 11/i', $ua)) $os = 'Windows 11';
        elseif (preg_match('/Windows/i', $ua)) $os = 'Windows';
        elseif (preg_match('/Android ([0-9.]+)/i', $ua, $m)) $os = 'Android ' . $m[1];
        elseif (preg_match('/iPhone OS ([0-9_]+)/i', $ua, $m)) $os = 'iOS ' . str_replace('_', '.', $m[1]);
        elseif (preg_match('/Mac OS X ([0-9_]+)/i', $ua, $m)) $os = 'macOS';
        elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';
        
        // Browser detection
        if (preg_match('/Edg\/([0-9.]+)/i', $ua, $m)) $browser = 'Edge ' . explode('.', $m[1])[0];
        elseif (preg_match('/Chrome\/([0-9.]+)/i', $ua, $m)) $browser = 'Chrome ' . explode('.', $m[1])[0];
        elseif (preg_match('/Firefox\/([0-9.]+)/i', $ua, $m)) $browser = 'Firefox ' . explode('.', $m[1])[0];
        elseif (preg_match('/Safari\/([0-9.]+)/i', $ua, $m) && !preg_match('/Chrome/i', $ua)) $browser = 'Safari';
        elseif (preg_match('/Opera\/([0-9.]+)/i', $ua, $m)) $browser = 'Opera';
        
        return $os . ' · ' . $browser;
    }
}

if (!function_exists('ark_log_cleanup')) {
    /**
     * Pembersihan log lama (probabilistic, ringan).
     * Retensi: 60 hari untuk auth/webhook/audit, 30 hari untuk anomaly.
     * Hanya jalan 1% request (probabilistic cleanup).
     */
    function ark_log_cleanup(): void {
        global $conn;
        if (!$conn) return;
        
        // Probabilistic: hanya 1% chance berjalan
        if (mt_rand(1, 100) !== 1) return;
        
        try {
            $retain_60 = date('Y-m-d H:i:s', strtotime('-60 days'));
            $retain_30 = date('Y-m-d H:i:s', strtotime('-30 days'));
            
            mysqli_query($conn, "DELETE FROM auth_logs WHERE created_at < '$retain_60' LIMIT 1000");
            mysqli_query($conn, "DELETE FROM webhook_logs WHERE created_at < '$retain_60' LIMIT 1000");
            mysqli_query($conn, "DELETE FROM audit_logs WHERE created_at < '$retain_60' LIMIT 1000");
            mysqli_query($conn, "DELETE FROM anomaly_logs WHERE created_at < '$retain_30' LIMIT 1000");
            
            // Hapus old system_logs juga (60 hari)
            mysqli_query($conn, "DELETE FROM system_logs WHERE created_at < '$retain_60' LIMIT 1000");
        } catch (Throwable $e) {
            error_log('ark_log_cleanup silent fail: ' . $e->getMessage());
        }
    }
}

// Jalankan cleanup probabilistic saat file ini di-require
ark_log_cleanup();
