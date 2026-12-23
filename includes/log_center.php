<?php
/**
 * ====================================================================
 * ArkPrem - LOG CENTER (Auth, Webhook, Audit, Anomaly Logging)
 * ====================================================================
 * Fail-safe logging: semua insert dibungkus try/catch agar tidak
 * crash login, order, atau webhook bila table belum ada atau insert gagal.
 *
 * Catatan:
 * - File ini hanya mendefinisikan fungsi. Tidak ada cleanup otomatis di sini.
 *   ark_log_cleanup() dipanggil HANYA dari includes/admin_logs_tab.php.
 * - IP diambil dari $_SERVER['REMOTE_ADDR'] (tidak mempercayai X-Forwarded-For).
 * ====================================================================
 */

if (!function_exists('ark_log_client_ip')) {
    /** IP pengirim dari REMOTE_ADDR; header proxy tidak dipercaya tanpa trusted proxy. */
    function ark_log_client_ip(): string {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return mb_substr(trim($ip), 0, 64);
    }
}

if (!function_exists('ark_is_sensitive_key')) {
    /** Deteksi nama field/parameter yang sensitif. */
    function ark_is_sensitive_key($key): bool {
        $norm = strtolower((string)$key);
        $norm = (string)preg_replace('/[^a-z0-9]/', '', $norm);
        if ($norm === '') return false;
        foreach (['apikey', 'secret', 'token', 'signature', 'password', 'passwd', 'authorization', 'cookie', 'credential', 'privatekey', 'session'] as $needle) {
            if (strpos($norm, $needle) !== false) return true;
        }
        return in_array($norm, ['sign', 'key', 'pwd', 'pass', 'auth'], true);
    }
}

if (!function_exists('ark_log_auth')) {
    /**
     * Catat percobaan login Admin & Reseller.
     * Tidak pernah menyimpan password; hanya panjang karakter (password_length).
     * @param string $channel 'admin' | 'reseller'
     * @param string $username username yang dicoba
     * @param string $status 'success' | 'password_wrong' | 'account_not_found' | 'blocked' | 'logout'
     * @param array $ctx ['ip' => '', 'user_agent' => '', 'password_length' => 0, 'attempts' => '3/8']
     */
    function ark_log_auth(string $channel, string $username, string $status, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $ip = mb_substr((string)($ctx['ip'] ?? ark_log_client_ip()), 0, 64);
            $ua = mb_substr((string)($ctx['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
            $pw_len = max(0, (int)($ctx['password_length'] ?? 0));
            $attempts = mb_substr((string)($ctx['attempts'] ?? ''), 0, 16);
            $username = mb_substr($username, 0, 100);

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
     * Catat callback webhook pembayaran. Payload selalu disensor sebelum disimpan.
     * @param string $provider 'shopee' | 'arbakti'
     * @param string $invoice trx_local / invoice / ref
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
            $ip = mb_substr((string)($ctx['ip'] ?? ark_log_client_ip()), 0, 64);
            $provider = mb_substr($provider, 0, 32);
            $invoice = mb_substr($invoice, 0, 96);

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

if (!function_exists('ark_censor_text')) {
    /** Sensor pasangan key: value / key=value sensitif di teks bebas. */
    function ark_censor_text(string $text): string {
        if ($text === '') return '';
        $redacted = preg_replace(
            '/((?:api[_-]?key|apikey|secret|token|signature|password|passwd|authorization|auth|sign|key)\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1[REDACTED]',
            $text
        );
        return $redacted === null ? '[REDACTED]' : $redacted;
    }
}

if (!function_exists('ark_log_audit')) {
    /**
     * Catat aktivitas admin & reseller di panel.
     * @param string $actor 'admin' | 'reseller'
     * @param string $actor_id username atau ID
     * @param string $module 'products' | 'manual' | 'coupons' | 'settings' | 'resellers'
     * @param string $action 'create' | 'update' | 'delete' | 'reset' | 'change_status' | 'reset_password'
     * @param string $target target ID atau nama item
     * @param array $ctx ['before' => string|null, 'after' => string|null, 'ip' => '']
     */
    function ark_log_audit(string $actor, string $actor_id, string $module, string $action, string $target, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $before = $ctx['before'] ?? null;
            $after = $ctx['after'] ?? null;
            $before = $before === null ? null : mb_substr(ark_censor_text((string)$before), 0, 4000);
            $after = $after === null ? null : mb_substr(ark_censor_text((string)$after), 0, 4000);
            $ip = mb_substr((string)($ctx['ip'] ?? ark_log_client_ip()), 0, 64);
            $actor = mb_substr($actor, 0, 16);
            $actor_id = mb_substr($actor_id, 0, 100);
            $module = mb_substr($module, 0, 64);
            $action = mb_substr($action, 0, 64);
            $target = mb_substr($target, 0, 190);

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
     * Anti-flood: duplikat IP + type + endpoint yang sama dalam 60 detik ditahan.
     * @param string $type 'voucher' | 'rate_limit' | 'spam'
     * @param string $endpoint endpoint atau kode voucher
     * @param string $result 'success' | 'failed' | 'blocked' | 'expired' | 'quota_exceeded' | 'min_order_not_met' | ...
     * @param array $ctx ['reason' => '', 'ip' => '', 'user_agent' => '', 'hit_count' => '12/10']
     */
    function ark_log_anomaly(string $type, string $endpoint, string $result, array $ctx = []): void {
        global $conn;
        if (!$conn) return;
        try {
            $reason = mb_substr((string)($ctx['reason'] ?? ''), 0, 500);
            $ip = mb_substr((string)($ctx['ip'] ?? ark_log_client_ip()), 0, 64);
            $ua = mb_substr((string)($ctx['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
            $hits = mb_substr((string)($ctx['hit_count'] ?? ''), 0, 16);
            $type = mb_substr($type, 0, 32);
            $endpoint = mb_substr($endpoint, 0, 190);
            $result = mb_substr($result, 0, 64);

            // --- Anti-flood / dedup ringan: kunci IP + type + endpoint, jendela 60 detik ---
            static $localSeen = [];
            $dedupKey = $type . '|' . $endpoint . '|' . $ip;
            if (isset($localSeen[$dedupKey])) return;
            $dedupBlocked = false;
            $nowTs = time();
            $dedupDir = rtrim(sys_get_temp_dir(), '/\\') . '/arkprem-log-dedup';
            if ((is_dir($dedupDir) || @mkdir($dedupDir, 0700, true)) && is_writable($dedupDir)) {
                $dedupFile = $dedupDir . '/' . hash('sha256', $dedupKey);
                $fh = @fopen($dedupFile, 'c+');
                if ($fh) {
                    if (@flock($fh, LOCK_EX)) {
                        $rawTs = stream_get_contents($fh);
                        $lastTs = (int)trim((string)$rawTs);
                        if ($lastTs > 0 && ($nowTs - $lastTs) < 60 && ($nowTs - $lastTs) >= 0) {
                            $dedupBlocked = true;
                        } else {
                            ftruncate($fh, 0);
                            rewind($fh);
                            fwrite($fh, (string)$nowTs);
                            fflush($fh);
                        }
                        @flock($fh, LOCK_UN);
                    }
                    fclose($fh);
                }
            }
            if ($dedupBlocked) {
                $localSeen[$dedupKey] = true;
                return;
            }
            $localSeen[$dedupKey] = true;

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
     * - Field password: SELALU [REDACTED] penuh.
     * - Field sensitif lain (secret/token/signature/api_key/authorization/...):
     *   nilai pendek (<= 8 karakter) -> [REDACTED] penuh;
     *   nilai panjang -> '••••' + 4 karakter terakhir.
     */
    function ark_censor_sensitive(array $data): array {
        $result = [];
        foreach ($data as $k => $v) {
            if (ark_is_sensitive_key($k)) {
                $str = is_scalar($v) ? (string)$v : (is_array($v) ? (string)json_encode($v) : '');
                $isPassword = stripos((string)$k, 'pass') !== false || stripos((string)$k, 'pwd') !== false;
                if ($isPassword || strlen($str) <= 8 || $str === '') {
                    $result[$k] = '[REDACTED]';
                } else {
                    $result[$k] = '••••' . substr($str, -4);
                }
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
     * Retensi: 60 hari untuk auth/webhook/audit/error, 30 hari untuk anomaly.
     * HANYA boleh dipanggil dari includes/admin_logs_tab.php (tab logs admin).
     * $force = true dipakai tombol bersihkan manual (berproteksi CSRF).
     */
    function ark_log_cleanup(bool $force = false): void {
        global $conn;
        if (!$conn) return;

        // Probabilistic: hanya 1% chance berjalan saat tab logs dibuka.
        if (!$force && mt_rand(1, 100) !== 1) return;

        $retain_60 = date('Y-m-d H:i:s', strtotime('-60 days'));
        $retain_30 = date('Y-m-d H:i:s', strtotime('-30 days'));

        $jobs = [
            ['auth_logs', $retain_60],
            ['webhook_logs', $retain_60],
            ['audit_logs', $retain_60],
            ['system_logs', $retain_60],
            ['anomaly_logs', $retain_30],
        ];
        foreach ($jobs as $job) {
            try {
                $stmt = mysqli_prepare($conn, "DELETE FROM {$job[0]} WHERE created_at < ? LIMIT 1000");
                if ($stmt) {
                    mysqli_stmt_bind_param($stmt, 's', $job[1]);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                }
            } catch (Throwable $e) {
                error_log('ark_log_cleanup ' . $job[0] . ' skipped: ' . $e->getMessage());
            }
        }
    }
}
