<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: inti (konfigurasi, log, migrasi, HTTP, keamanan)
 * ====================================================================
 */

if (!defined('ARB_LIB_LOADED')) {
    define('ARB_LIB_LOADED', true);
    define('ARB_SCHEMA_VERSION', '10');
    define('ARB_DEFAULT_BASE', 'https://arbakti.id');
    define('ARB_ROOT', dirname(__DIR__, 2));
    define('ARB_LOG_FILE', ARB_ROOT . '/storage/arbakti.log');
    define('ARB_LOG_MAX', 2097152);
}

// ============================================================
// KONFIGURASI
// ============================================================
if (!function_exists('arb_cfg')) {
    function arb_cfg($fresh = false) {
        static $cfg = null;
        if ($fresh || $cfg === null) {
            $base = rtrim((string)ark_setting('arbakti_base', ARB_DEFAULT_BASE), '/');
            if ($base === '') $base = ARB_DEFAULT_BASE;
            $cfg = [
                'base'      => $base,
                'api_key'   => trim((string)ark_setting('arbakti_api_key', '')),
                'pg_key'    => trim((string)ark_setting('arbakti_pg_key', '')),
                'secret'    => trim((string)ark_setting('arbakti_secret', '')),
                'enabled'   => ark_setting('arbakti_enabled', '0') === '1',
                'channel'   => strtoupper((string)ark_setting('arbakti_channel', 'QRIS')),
                'bank'      => strtoupper((string)ark_setting('arbakti_bank', '')),
                'expiry'    => max(1, min(720, (int)ark_setting('arbakti_expiry_hours', '24'))),
                'markup'    => (float)ark_setting('arbakti_markup', (string)PROFIT_MARKUP),
                'markup_reseller' => (float)ark_setting('arbakti_markup_reseller', '15'),
                'timeout'   => max(5, min(60, (int)ark_setting('arbakti_timeout', '25'))),
                'verify_ssl'=> stripos($base, 'https://') === 0,
            ];
        }
        return $cfg;
    }
}

if (!function_exists('arb_ready')) {
    function arb_ready() {
        $c = arb_cfg();
        return $c['enabled'] && $c['api_key'] !== '';
    }
}

if (!function_exists('arb_pg_ready')) {
    function arb_pg_ready() {
        $c = arb_cfg();
        return $c['enabled'] && $c['pg_key'] !== '';
    }
}

// ============================================================
// LOG
// ============================================================
if (!function_exists('arb_log')) {
    function arb_log($tag, $message, array $context = []) {
        $line = '[' . date('Y-m-d H:i:s') . '] [' . $tag . '] ' . $message;
        if (!empty($context)) {
            $json = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json !== false) $line .= ' ' . (strlen($json) > 4000 ? substr($json, 0, 4000) . '…' : $json);
        }
        $line .= PHP_EOL;
        $dir = dirname(ARB_LOG_FILE);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (is_file(ARB_LOG_FILE) && filesize(ARB_LOG_FILE) > ARB_LOG_MAX) {
            @rename(ARB_LOG_FILE, ARB_LOG_FILE . '.1');
        }
        @file_put_contents(ARB_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    }
}

// ============================================================
// MIGRASI
// ============================================================
if (!function_exists('arb_migrate')) {
    function arb_migrate() {
        global $conn;
        if (!$conn) return;
        if (ark_setting('arb_schema_version', '0') === ARB_SCHEMA_VERSION) return;

        try {
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_products (
                id INT AUTO_INCREMENT PRIMARY KEY,
                source VARCHAR(16) NOT NULL,
                ext_id VARCHAR(96) NOT NULL,
                variant VARCHAR(96) NOT NULL DEFAULT '',
                name VARCHAR(190) NOT NULL,
                category VARCHAR(96) NOT NULL DEFAULT '',
                brand VARCHAR(96) NOT NULL DEFAULT '',
                image VARCHAR(255) NOT NULL DEFAULT '',
                price_modal DOUBLE NOT NULL DEFAULT 0,
                price_buyer DOUBLE NOT NULL DEFAULT 0,
                price_reseller DOUBLE NOT NULL DEFAULT 0,
                stock INT NOT NULL DEFAULT 0,
                status TINYINT NOT NULL DEFAULT 1,
                note VARCHAR(255) NOT NULL DEFAULT '',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_source_ext (source, ext_id, variant),
                INDEX idx_source (source),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                reference_id VARCHAR(80) NOT NULL,
                ext_id VARCHAR(64) NOT NULL DEFAULT '',
                trx_local VARCHAR(50) NOT NULL DEFAULT '',
                channel VARCHAR(32) NOT NULL DEFAULT '',
                channel_code VARCHAR(32) NOT NULL DEFAULT '',
                amount_gross INT NOT NULL DEFAULT 0,
                fee INT NOT NULL DEFAULT 0,
                amount_net INT NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                action TEXT NULL,
                expires_at DATETIME NULL,
                paid_at DATETIME NULL,
                settled_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_ref (reference_id),
                INDEX idx_trx (trx_local),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_events (
                id INT AUTO_INCREMENT PRIMARY KEY,
                fingerprint CHAR(40) NOT NULL,
                event VARCHAR(40) NOT NULL DEFAULT '',
                ref_id VARCHAR(96) NOT NULL DEFAULT '',
                verified TINYINT NOT NULL DEFAULT 0,
                handled TINYINT NOT NULL DEFAULT 0,
                note VARCHAR(255) NOT NULL DEFAULT '',
                payload MEDIUMTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_fp (fingerprint),
                INDEX idx_event (event),
                INDEX idx_ref (ref_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_syncs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                source VARCHAR(16) NOT NULL DEFAULT '',
                total INT NOT NULL DEFAULT 0,
                inserted INT NOT NULL DEFAULT 0,
                updated INT NOT NULL DEFAULT 0,
                ok TINYINT NOT NULL DEFAULT 0,
                message VARCHAR(255) NOT NULL DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_source (source)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_cache (
                cache_key VARCHAR(191) NOT NULL,
                payload MEDIUMTEXT NULL,
                expires_at DATETIME NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (cache_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS arbakti_withdrawals (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ext_id VARCHAR(64) NOT NULL DEFAULT '',
                amount INT NOT NULL DEFAULT 0,
                bank_code VARCHAR(32) NOT NULL DEFAULT '',
                account_number VARCHAR(64) NOT NULL DEFAULT '',
                account_name VARCHAR(96) NOT NULL DEFAULT '',
                status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
                note VARCHAR(255) NOT NULL DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ext (ext_id),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('arb_migrate tables: ' . $e->getMessage());
        }

        ark_add_column('transactions', 'arb_source', "VARCHAR(16) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_ext_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_variant', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_target', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_bill', "VARCHAR(80) NULL DEFAULT NULL");
        ark_add_column('transactions', 'paid_at', "DATETIME NULL DEFAULT NULL");
        ark_add_column('transactions', 'supplier_status', "VARCHAR(32) NULL DEFAULT NULL");
        // Modal dan profit dibekukan saat order supaya riwayat cuan tetap akurat
        // walau harga pusat berubah kemudian.
        ark_add_column('transactions', 'cost_modal', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('transactions', 'profit_net', "DOUBLE NULL DEFAULT NULL");
        // Catatan pesanan: daftar komentar layanan sosmed tidak muat di arb_variant.
        ark_add_column('transactions', 'arb_note', "TEXT NULL DEFAULT NULL");

        ark_add_column('arbakti_products', 'min_qty', "INT NOT NULL DEFAULT 1");
        ark_add_column('arbakti_products', 'max_qty', "INT NOT NULL DEFAULT 0");
        // Override harga manual per item dari panel admin (lapis 3).
        ark_add_column('arbakti_products', 'price_manual_reseller', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('arbakti_products', 'price_manual_buyer', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('arbakti_products', 'sosmed_server', "VARCHAR(64) NOT NULL DEFAULT ''");
        ark_add_column('arbakti_products', 'sosmed_category', "VARCHAR(64) NOT NULL DEFAULT ''");
        ark_add_column('arbakti_withdrawals', 'reference_id', "VARCHAR(80) NOT NULL DEFAULT ''");

        ark_add_column('services', 'arb_product_id', "INT NULL DEFAULT NULL");
        ark_add_column('services', 'arb_source', "VARCHAR(16) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_ext_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_variant', "VARCHAR(96) NULL DEFAULT NULL");

        // Backfill sekali: isi modal historis dari harga katalog saat ini.
        // Profit lama perkiraan terbaik; transaksi baru memakai modal beku.
        if (ark_setting('profit_backfill_v1', '0') !== '1') {
            try {
                mysqli_query($conn, "UPDATE transactions t
                    LEFT JOIN arbakti_products p ON p.ext_id = t.arb_ext_id AND p.source = t.arb_source
                    SET t.cost_modal = CASE WHEN t.arb_source='sosmed'
                            THEN CEIL(COALESCE(p.price_modal, 0) * t.qty / 1000)
                            ELSE COALESCE(p.price_modal, 0) * t.qty END
                    WHERE t.status='COMPLETED' AND t.cost_modal IS NULL AND t.arb_source IN ('topup','sosmed')
                    LIMIT 20000");
                mysqli_query($conn, "UPDATE transactions t
                    LEFT JOIN services s ON s.id = t.service_id
                    SET t.cost_modal = COALESCE(s.price_modal, 0) * t.qty
                    WHERE t.status='COMPLETED' AND t.cost_modal IS NULL AND (t.arb_source IS NULL OR t.arb_source='')
                    LIMIT 20000");
                mysqli_query($conn, "UPDATE transactions
                    SET profit_net = amount_pay - cost_modal
                    WHERE status='COMPLETED' AND profit_net IS NULL AND cost_modal IS NOT NULL
                    LIMIT 40000");
            } catch (Throwable $e) {
                error_log('backfill profit: ' . $e->getMessage());
            }
            ark_save_setting('profit_backfill_v1', '1');
        }

        // Isi kolom baru untuk data sosmed lama supaya hierarki langsung jalan
        // sebelum sinkron berikutnya. Kategori ditebak dari nama layanan.
        try {
            mysqli_query($conn, "UPDATE arbakti_products SET sosmed_server='Utama'
                                 WHERE source='sosmed' AND sosmed_server='' LIMIT 60000");
            mysqli_query($conn, "UPDATE arbakti_products SET sosmed_category = CASE
                    WHEN LOWER(name) REGEXP 'follower|subscriber|member|join' THEN 'Followers'
                    WHEN LOWER(name) REGEXP 'like|react' THEN 'Likes'
                    WHEN LOWER(name) REGEXP 'view|play|impression' THEN 'Views'
                    WHEN LOWER(name) REGEXP 'comment' THEN 'Comments'
                    WHEN LOWER(name) REGEXP 'share|retweet|repost' THEN 'Shares'
                    WHEN LOWER(name) REGEXP 'save|bookmark' THEN 'Saves'
                    WHEN LOWER(name) REGEXP 'live|stream|jam tayang' THEN 'Live'
                    ELSE 'Lainnya' END
                WHERE source='sosmed' AND sosmed_category='' LIMIT 60000");
        } catch (Throwable $e) {
            error_log('arb_migrate sosmed columns: ' . $e->getMessage());
        }

        if (ark_setting('arbakti_block_brands', '') === '') {
            ark_save_setting('arbakti_block_brands', json_encode(arb_default_block_brands(), JSON_UNESCAPED_SLASHES));
        }
        if (ark_setting('arbakti_allow_brands', '') === '') {
            ark_save_setting('arbakti_allow_brands', json_encode(arb_default_allow_brands(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        ark_save_setting('arb_schema_version', ARB_SCHEMA_VERSION);
    }
}

// ============================================================
// HTTP
// ============================================================
if (!function_exists('arb_request')) {
    /**
     * @param string $method GET|POST|PATCH|DELETE
     * @param string $path   path lengkap, mis. /api/v1/products
     * @param array|null $body
     * @param string $auth   'api' (x-apikey) atau 'pg' (x-api-key)
     * @return array{ok:bool,status:int,data:mixed,error:string,raw:string,request_id:string}
     */
    function arb_request($method, $path, $body = null, $auth = 'api', array $query = []) {
        $c = arb_cfg();
        $key = $auth === 'pg' ? $c['pg_key'] : $c['api_key'];
        $out = ['ok' => false, 'status' => 0, 'data' => null, 'error' => '', 'raw' => '', 'request_id' => ''];

        if ($key === '') {
            $out['error'] = ($auth === 'pg' ? 'Kunci Payment Gateway' : 'Kunci produk & order') . ' Arbakti belum diisi.';
            return $out;
        }

        $url = $c['base'] . $path;
        if (!empty($query)) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);

        $headers = [
            $auth === 'pg' ? 'x-api-key: ' . $key : 'x-apikey: ' . $key,
            'Accept: application/json',
            'User-Agent: ArkPrem/1.0 (+https://arkprem.web.id)',
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }

        // Rate limit Arbakti dihitung per akun. Kiriman yang ditolak 429 atau
        // 5xx diulang sebentar dengan jeda naik, bukan langsung menyerah.
        $raw = false;
        $status = 0;
        $curlErr = '';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
            if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, $c['timeout']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $c['verify_ssl']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $c['verify_ssl'] ? 2 : 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_COOKIEFILE, '');
            curl_setopt($ch, CURLOPT_COOKIEJAR, '');

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $worthRetry = ($raw === false || $raw === '' || $status === 429 || $status >= 500);
            if (!$worthRetry || $attempt === 3) break;
            arb_log('http', $method . ' ' . $path . ' diulang', ['attempt' => $attempt, 'status' => $status]);
            usleep(($status === 429 ? 900000 : 350000) * $attempt);
        }

        $out['status'] = $status;
        $out['raw'] = is_string($raw) ? $raw : '';
        if ($raw === false || $raw === null || $raw === '') {
            $out['error'] = $curlErr !== '' ? $curlErr : 'Balasan kosong dari Arbakti.';
            arb_log('http', $method . ' ' . $path . ' gagal', ['status' => $status, 'error' => $out['error']]);
            return $out;
        }

        $json = json_decode($raw, true);
        $out['data'] = $json;
        if (is_array($json)) {
            $out['request_id'] = (string)($json['request_id'] ?? '');
            if (isset($json['error']) && is_array($json['error'])) {
                $out['error'] = (string)($json['error']['message'] ?? $json['error']['code'] ?? 'Kesalahan Arbakti.');
            } elseif (isset($json['status']) && $json['status'] === false) {
                $msg = $json['msg'] ?? ($json['message'] ?? null);
                if ($msg === null && isset($json['error']) && is_scalar($json['error'])) $msg = $json['error'];
                $out['error'] = is_scalar($msg) && trim((string)$msg) !== '' ? (string)$msg : 'Permintaan ditolak.';
            } elseif (isset($json['success']) && $json['success'] === false) {
                $out['error'] = (string)($json['message'] ?? $json['msg'] ?? 'Permintaan ditolak.');
            }
        } else {
            $out['error'] = 'Balasan bukan JSON (HTTP ' . $status . ').';
        }

        $out['ok'] = $status >= 200 && $status < 300 && $out['error'] === '';
        if (!$out['ok']) {
            arb_log('http', $method . ' ' . $path . ' ditolak', [
                'status' => $status,
                'error' => $out['error'],
                'request_id' => $out['request_id'],
                'body' => is_string($raw) ? substr($raw, 0, 600) : '',
            ]);
        }
        return $out;
    }
}

if (!function_exists('arb_get')) {
    function arb_get($path, array $query = [], $auth = 'api') { return arb_request('GET', $path, null, $auth, $query); }
}
if (!function_exists('arb_post')) {
    function arb_post($path, array $body = [], $auth = 'api') { return arb_request('POST', $path, $body, $auth); }
}

// ============================================================
// WEBHOOK: SIGNATURE & IDEMPOTENSI
// ============================================================
if (!function_exists('arb_verify_signature')) {
    /**
     * X-Arbakti-Signature = "sha256=" + HMAC_SHA256(secret, timestamp + "." + raw body)
     */
    function arb_verify_signature($rawBody, $timestamp, $signature, $secret = null, $tolerance = 300) {
        $c = arb_cfg();
        $secret = $secret === null ? $c['secret'] : (string)$secret;
        if ($secret === '') return false;
        $timestamp = trim((string)$timestamp);
        $signature = trim((string)$signature);
        if ($timestamp === '' || $signature === '' || !ctype_digit($timestamp)) return false;

        $now = time();
        if (abs($now - (int)$timestamp) > $tolerance) return false;

        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        return hash_equals($expected, $signature);
    }
}

if (!function_exists('arb_legacy_sign')) {
    function arb_legacy_sign($refId, $status) {
        $c = arb_cfg();
        return md5($refId . $status . $c['api_key']);
    }
}

if (!function_exists('arb_event_fingerprint')) {
    function arb_event_fingerprint($event, $refId, $extra = '') {
        return sha1($event . '|' . $refId . '|' . $extra);
    }
}

if (!function_exists('arb_event_claim')) {
    /**
     * Simpan event; false kalau fingerprint sudah pernah diterima.
     */
    function arb_event_claim($fingerprint, $event, $refId, $verified, $payload, $note = '') {
        global $conn;
        $fp = mysqli_real_escape_string($conn, $fingerprint);
        $ev = mysqli_real_escape_string($conn, $event);
        $rf = mysqli_real_escape_string($conn, mb_substr($refId, 0, 96));
        $nt = mysqli_real_escape_string($conn, mb_substr($note, 0, 255));
        $pl = mysqli_real_escape_string($conn, (string)$payload);
        $vf = $verified ? 1 : 0;
        $ok = mysqli_query($conn, "INSERT IGNORE INTO arbakti_events (fingerprint, event, ref_id, verified, payload, note)
                                   VALUES ('$fp', '$ev', '$rf', $vf, '$pl', '$nt')");
        if (!$ok) return false;
        return mysqli_affected_rows($conn) === 1;
    }
}

if (!function_exists('arb_event_mark')) {
    function arb_event_mark($fingerprint, $handled, $note = '') {
        global $conn;
        $fp = mysqli_real_escape_string($conn, $fingerprint);
        $nt = mysqli_real_escape_string($conn, mb_substr($note, 0, 255));
        $h = $handled ? 1 : 0;
        mysqli_query($conn, "UPDATE arbakti_events SET handled=$h, note='$nt' WHERE fingerprint='$fp' LIMIT 1");
    }
}


// ============================================================
// CACHE RINGAN
// ============================================================
if (!function_exists('arb_cache_get')) {
    function arb_cache_get($key, $expiredToo = false) {
        global $conn;
        if (!$conn) return null;
        $k = mysqli_real_escape_string($conn, (string)$key);
        $q = mysqli_query($conn, "SELECT payload, expires_at FROM arbakti_cache WHERE cache_key='$k' LIMIT 1");
        if (!$q || mysqli_num_rows($q) === 0) return null;
        $row = mysqli_fetch_assoc($q);
        if (!$expiredToo && !empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
            return null;
        }
        $data = json_decode((string)$row['payload'], true);
        return is_array($data) ? $data : null;
    }
}

if (!function_exists('arb_cache_set')) {
    function arb_cache_set($key, $value, $ttl = 900) {
        global $conn;
        if (!$conn) return false;
        $k = mysqli_real_escape_string($conn, (string)$key);
        $p = mysqli_real_escape_string($conn, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $ttl = max(30, (int)$ttl);
        return (bool)mysqli_query($conn, "INSERT INTO arbakti_cache (cache_key, payload, expires_at)
            VALUES ('$k', '$p', DATE_ADD(NOW(), INTERVAL $ttl SECOND))
            ON DUPLICATE KEY UPDATE payload=VALUES(payload), expires_at=VALUES(expires_at)");
    }
}

if (!function_exists('arb_cache_forget')) {
    function arb_cache_forget($prefix) {
        global $conn;
        if (!$conn) return false;
        $p = mysqli_real_escape_string($conn, (string)$prefix);
        return (bool)mysqli_query($conn, "DELETE FROM arbakti_cache WHERE cache_key LIKE '$p%'");
    }
}