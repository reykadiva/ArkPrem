<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: inti (konfigurasi, log, migrasi, HTTP, keamanan)
 * ====================================================================
 */

if (!defined('ARB_LIB_LOADED')) {
    define('ARB_LIB_LOADED', true);
    define('ARB_SCHEMA_VERSION', '11');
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
            $legacyKey = trim((string)ark_setting('arbakti_api_key', ''));
            $topupKey = trim((string)ark_setting('arbakti_api_key_topup', ''));
            $sosmedKey = trim((string)ark_setting('arbakti_api_key_sosmed', ''));
            $cfg = [
                'base'      => $base,
                'api_key'   => $legacyKey,
                'api_key_topup_new' => $topupKey,
                'api_key_sosmed_new' => $sosmedKey,
                'api_key_topup' => $topupKey !== '' ? $topupKey : $legacyKey,
                'api_key_sosmed' => $sosmedKey !== '' ? $sosmedKey : $legacyKey,
                'secret'    => trim((string)ark_setting('arbakti_secret', '')),
                'enabled'   => ark_setting('arbakti_enabled', '0') === '1',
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
        return $c['enabled'] && ($c['api_key_topup'] !== '' || $c['api_key_sosmed'] !== '');
    }
}

if (!function_exists('arb_key_scope')) {
    /** Scope kunci produk & order: topup atau sosmed. */
    function arb_key_scope($scope) {
        return strtolower(trim((string)$scope)) === 'sosmed' ? 'sosmed' : 'topup';
    }
}

if (!function_exists('arb_api_key_info')) {
    /**
     * Kunci efektif per scope beserta sumbernya. Key lama tidak pernah
     * ditampilkan ke form, hanya menjadi fallback backend saat key baru kosong.
     *
     * @return array{key:string,source:string,status:string,scope:string}
     */
    function arb_api_key_info($scope = 'topup') {
        $scope = arb_key_scope($scope);
        $c = arb_cfg();
        $newKey = $scope === 'sosmed' ? (string)$c['api_key_sosmed_new'] : (string)$c['api_key_topup_new'];
        $legacyKey = (string)$c['api_key'];
        if ($newKey !== '') {
            return ['key' => $newKey, 'source' => 'new', 'status' => 'installed', 'scope' => $scope];
        }
        if ($legacyKey !== '') {
            return ['key' => $legacyKey, 'source' => 'legacy', 'status' => 'fallback', 'scope' => $scope];
        }
        return ['key' => '', 'source' => 'none', 'status' => 'empty', 'scope' => $scope];
    }
}

if (!function_exists('arb_key_status_label')) {
    function arb_key_status_label(array $info) {
        $status = (string)($info['status'] ?? '');
        if ($status === 'installed') return 'Terpasang';
        if ($status === 'fallback') return 'Fallback key lama';
        return 'Kosong';
    }
}

if (!function_exists('arb_key_status_pill')) {
    function arb_key_status_pill(array $info) {
        $status = (string)($info['status'] ?? '');
        if ($status === 'installed') return 'pill-ok';
        if ($status === 'fallback') return 'pill-warn';
        return 'pill-bad';
    }
}

if (!function_exists('arb_apply_store_keys_post')) {
    /**
     * Terapkan dua key toko dari POST admin. Key lama sengaja tidak disentuh.
     * Field kosong berarti nilai tersimpan dipertahankan.
     */
    function arb_apply_store_keys_post(array $post) {
        $saved = [];
        $map = [
            'topup_api_key' => ['arbakti_api_key_topup', 'clear_topup_api'],
            'sosmed_api_key' => ['arbakti_api_key_sosmed', 'clear_sosmed_api'],
        ];
        foreach ($map as $field => $target) {
            [$setting, $clearField] = $target;
            $value = trim((string)($post[$field] ?? ''));
            if ($value !== '') {
                ark_save_setting($setting, $value);
                $saved[$field] = 'updated';
            }
            if (!empty($post[$clearField])) {
                ark_save_setting($setting, '');
                $saved[$field] = 'cleared';
            }
        }
        arb_cfg(true);
        return $saved;
    }
}

if (!function_exists('arb_render_store_key_inputs')) {
    /**
     * Dua input key toko untuk form Integrasi Arbakti. Nilai tersimpan tidak
     * pernah dicetak ke HTML; placeholder hanya memberi tahu statusnya.
     */
    function arb_render_store_key_inputs() {
        $fields = [
            'topup_api_key' => [
                'label' => 'API Key Toko - Produk & Order (Topup Game)',
                'scope' => 'topup',
                'clear' => 'clear_topup_api',
                'clear_label' => 'Kosongkan API Key Toko - Produk & Order (Topup Game)',
            ],
            'sosmed_api_key' => [
                'label' => 'API Key Toko - Produk & Order (Sosmed Booster)',
                'scope' => 'sosmed',
                'clear' => 'clear_sosmed_api',
                'clear_label' => 'Kosongkan API Key Toko - Produk & Order (Sosmed Booster)',
            ],
        ];
        $html = '';
        foreach ($fields as $name => $f) {
            $info = arb_api_key_info($f['scope']);
            $isSet = ($info['key'] ?? '') !== '';
            $placeholder = $isSet ? 'Terpasang, kosongkan jika tidak ingin mengubah' : 'Belum diisi';
            $inputId = 'field-' . $name;
            $html .= '<div class="mt-3">'
                . '<label for="' . $inputId . '" class="text-[10px] font-bold text-[#9A9AA4]">' . $f['label'] . '</label>'
                . '<div class="flex gap-2 mt-1">'
                . '<input id="' . $inputId . '" class="field cred-input" type="password" name="' . $name . '" data-field="' . $name . '"'
                . ' value="" placeholder="' . htmlspecialchars($placeholder, ENT_QUOTES) . '" autocomplete="new-password">'
                . '<button type="button" class="btn btn-ghost !px-2.5 cred-toggle" data-target="' . $name . '" aria-label="Tampilkan ' . htmlspecialchars($f['label'], ENT_QUOTES) . '">'
                . '<i class="fa-solid fa-eye text-[11px]"></i></button>'
                . '</div>'
                . '<label class="flex items-center gap-2 mt-2 text-[10.5px] text-[#9A9AA4]"><input type="checkbox" name="' . $f['clear'] . '" value="1"> ' . $f['clear_label'] . '</label>'
                . '</div>';
        }
        return $html;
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
        } catch (Throwable $e) {
            error_log('arb_migrate tables: ' . $e->getMessage());
        }

        ark_add_column('transactions', 'arb_source', "VARCHAR(16) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_ext_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_variant', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_target', "TEXT NULL DEFAULT NULL");
        @mysqli_query($conn, "ALTER TABLE transactions MODIFY COLUMN arb_target TEXT NULL DEFAULT NULL");
        ark_add_column('transactions', 'arb_bill', "VARCHAR(80) NULL DEFAULT NULL");
        ark_add_column('transactions', 'paid_at', "DATETIME NULL DEFAULT NULL");
        ark_add_column('transactions', 'supplier_status', "VARCHAR(32) NULL DEFAULT NULL");
        // Modal dan profit dibekukan saat order supaya riwayat cuan tetap akurat
        // walau harga pusat berubah kemudian.
        ark_add_column('transactions', 'cost_modal', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('transactions', 'profit_net', "DOUBLE NULL DEFAULT NULL");
        // Catatan pesanan: daftar komentar layanan sosmed tidak muat di arb_variant.
        ark_add_column('transactions', 'arb_note', "TEXT NULL DEFAULT NULL");
        // Batas percobaan retry untuk mencegah loop tanpa henti.
        ark_add_column('transactions', 'retry_count', "INT NOT NULL DEFAULT 0");

        ark_add_column('arbakti_products', 'min_qty', "INT NOT NULL DEFAULT 1");
        ark_add_column('arbakti_products', 'max_qty', "INT NOT NULL DEFAULT 0");
        // Override harga manual per item dari panel admin (lapis 3).
        ark_add_column('arbakti_products', 'price_manual_reseller', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('arbakti_products', 'price_manual_buyer', "DOUBLE NULL DEFAULT NULL");

        // Index untuk filter katalog 40 ribu baris di panel admin.
        $idxQ = mysqli_query($conn, "SHOW INDEX FROM arbakti_products WHERE Key_name='idx_arb_source_brand'");
        if ($idxQ && mysqli_num_rows($idxQ) === 0) {
            mysqli_query($conn, "ALTER TABLE arbakti_products ADD INDEX idx_arb_source_brand (source, brand), ADD INDEX idx_arb_source_status (source, status)");
        }
        ark_add_column('arbakti_products', 'sosmed_server', "VARCHAR(64) NOT NULL DEFAULT ''");
        ark_add_column('arbakti_products', 'sosmed_category', "VARCHAR(64) NOT NULL DEFAULT ''");

        ark_add_column('services', 'arb_product_id', "INT NULL DEFAULT NULL");
        ark_add_column('services', 'arb_source', "VARCHAR(16) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_ext_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_variant', "VARCHAR(96) NULL DEFAULT NULL");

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
     * @param string $auth   'topup'|'api' untuk Topup Game/ID game, 'sosmed' untuk Sosmed Booster
     * @param array $options attempts (1-3), dipakai sync agar tidak memperbanyak request kuota
     * @return array{ok:bool,status:int,data:mixed,error:string,raw:string,request_id:string}
     */
    function arb_request($method, $path, $body = null, $auth = 'api', array $query = [], $timeoutOverride = null, array $options = []) {
        $c = arb_cfg();
        $authNorm = strtolower(trim((string)$auth));
        if ($authNorm === 'sosmed') {
            $keyInfo = arb_api_key_info('sosmed');
        } elseif ($authNorm === 'topup' || $authNorm === 'api') {
            $keyInfo = arb_api_key_info('topup');
        } else {
            // Kompatibilitas pemanggil lama. Alur PG ShopeePay berada di includes/shopee.php.
            $keyInfo = ['key' => (string)$c['api_key'], 'source' => 'legacy', 'status' => (string)$c['api_key'] !== '' ? 'fallback' : 'empty', 'scope' => $authNorm];
        }
        $key = (string)($keyInfo['key'] ?? '');
        $reqTimeout = $timeoutOverride !== null ? max(5, min(120, (int)$timeoutOverride)) : (int)$c['timeout'];
        $out = ['ok' => false, 'status' => 0, 'data' => null, 'error' => '', 'raw' => '', 'request_id' => ''];

        if ($key === '') {
            $label = ($keyInfo['scope'] ?? 'topup') === 'sosmed' ? 'Sosmed Booster' : 'Topup Game';
            $out['error'] = 'API Key Toko - Produk & Order (' . $label . ') belum diisi.';
            return $out;
        }
        $maxAttempts = max(1, min(3, (int)($options['attempts'] ?? 3)));

        $url = $c['base'] . $path;
        if (!empty($query)) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);

        $headers = [
            'x-apikey: ' . $key,
            'Accept: application/json',
            'User-Agent: ArkPrem/1.0 (+https://arkprem.web.id)',
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }

        // Rate limit Arbakti dihitung per akun. Kiriman yang ditolak 429 atau
        // 5xx diulang sebentar dengan jeda naik, kecuali timeout cURL.
        $raw = false;
        $status = 0;
        $curlErr = '';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
            if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_ENCODING, '');
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, $reqTimeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $c['verify_ssl']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $c['verify_ssl'] ? 2 : 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_COOKIEFILE, '');
            curl_setopt($ch, CURLOPT_COOKIEJAR, '');

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrno = curl_errno($ch);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $timedOut = ($curlErrno === CURLE_OPERATION_TIMEDOUT);
            $worthRetry = !$timedOut && ($raw === false || $raw === '' || $status === 429 || $status >= 500);
            if (!$worthRetry || $attempt === $maxAttempts) break;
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
        if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
            $jsonErr = json_last_error_msg();
            $out['error'] = 'Gagal parsing JSON: ' . $jsonErr . ' (HTTP ' . $status . ')';
            arb_log('http', $method . ' ' . $path . ' json_decode gagal', [
                'status' => $status,
                'json_error' => $jsonErr,
                'json_error_code' => json_last_error(),
                'raw_size' => strlen($raw),
                'raw_preview' => substr($raw, 0, 200)
            ]);
            return $out;
        }
        $out['data'] = $json;
        if (is_array($json)) {
            $out['request_id'] = (string)($json['request_id'] ?? '');
            if (isset($json['error']) && is_array($json['error'])) {
                $out['error'] = (string)($json['error']['message'] ?? $json['error']['code'] ?? 'Kesalahan Arbakti.');
            } elseif (isset($json['status']) && $json['status'] === false) {
                $msg = $json['msg'] ?? ($json['message'] ?? ($json['detail'] ?? null));
                if ($msg === null && isset($json['error']) && is_scalar($json['error'])) $msg = $json['error'];
                $out['error'] = is_scalar($msg) && trim((string)$msg) !== '' ? (string)$msg : 'Permintaan ditolak.';
            } elseif (isset($json['success']) && $json['success'] === false) {
                $out['error'] = (string)($json['message'] ?? $json['msg'] ?? $json['detail'] ?? 'Permintaan ditolak.');
            } elseif (isset($json['error']) && is_scalar($json['error']) && trim((string)$json['error']) !== '') {
                $out['error'] = (string)$json['error'];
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
    function arb_get($path, array $query = [], $auth = 'api', $timeoutOverride = null, array $options = []) { return arb_request('GET', $path, null, $auth, $query, $timeoutOverride, $options); }
}
if (!function_exists('arb_post')) {
    function arb_post($path, array $body = [], $auth = 'api', array $options = []) { return arb_request('POST', $path, $body, $auth, [], null, $options); }
}

if (!function_exists('arb_cron_lock_acquire')) {
    /** Lock file non-blocking untuk mencegah dua proses cron/pekerja berjalan bersamaan. */
    function arb_cron_lock_acquire($path) {
        $dir = dirname((string)$path);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen((string)$path, 'c');
        if (!$fp) return false;
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return false;
        }
        return $fp;
    }
}

if (!function_exists('arb_cron_lock_release')) {
    function arb_cron_lock_release($fp) {
        if (!is_resource($fp)) return;
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

if (!function_exists('arb_censor_error_text')) {
    /** Sensor token/secret dari pesan error sebelum disimpan ke status/log ringkas. */
    function arb_censor_error_text($text, $limit = 300) {
        $text = trim((string)$text);
        if ($text === '') return '';
        $text = preg_replace('/[\r\n\t]+/', ' ', $text);
        $text = (string)preg_replace(
            '/((?:x[-_]?apikey|x[-_]?api[-_]?key|api[_-]?key|apikey|secret|token|signature|password|authorization)\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1[REDACTED]',
            $text
        );
        $text = (string)preg_replace('/\b(?:ARB-[A-Za-z0-9_-]{8,})\b/', '[REDACTED]', $text);
        $text = trim($text);
        return function_exists('mb_substr') ? mb_substr($text, 0, $limit) : substr($text, 0, $limit);
    }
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
