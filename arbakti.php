<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI (supplier + payment gateway)
 * ====================================================================
 * Pustaka integrasi ke Arbakti. Dimuat setelah config.php dan core.php.
 * Semua perubahan database bersifat aditif.
 *
 * Dua kunci dipakai terpisah:
 *   - kunci produk & order  -> header x-apikey
 *   - kunci payment gateway -> header x-api-key
 * ====================================================================
 */

if (!defined('ARB_LIB_LOADED')) {
    define('ARB_LIB_LOADED', true);
    define('ARB_SCHEMA_VERSION', '2');
    define('ARB_DEFAULT_BASE', 'https://arbakti.id');
    define('ARB_LOG_FILE', __DIR__ . '/storage/arbakti.log');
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

        ark_add_column('services', 'arb_product_id', "INT NULL DEFAULT NULL");
        ark_add_column('services', 'arb_source', "VARCHAR(16) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_ext_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('services', 'arb_variant', "VARCHAR(96) NULL DEFAULT NULL");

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

        $ch = curl_init($url);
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

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $c['timeout']);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $c['verify_ssl']);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $c['verify_ssl'] ? 2 : 0);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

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
                $out['error'] = (string)($json['msg'] ?? 'Permintaan ditolak.');
            } elseif (isset($json['success']) && $json['success'] === false) {
                $out['error'] = (string)($json['message'] ?? 'Permintaan ditolak.');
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
// PRODUK
// ============================================================
if (!function_exists('arb_sync_products')) {
    /**
     * Tarik katalog dari Arbakti lalu simpan ke arbakti_products.
     * Sumber: topup, premium, otp, sosmed (opsional lewat $sources).
     */
    function arb_sync_products(array $sources = ['topup', 'premium']) {
        $c = arb_cfg();
        $result = [];

        foreach ($sources as $source) {
            $rows = [];
            $message = '';
            if ($source === 'topup') {
                $r = arb_get('/api/v1/products');
                if ($r['ok'] && isset($r['data']['data']) && is_array($r['data']['data'])) {
                    foreach ($r['data']['data'] as $p) {
                        $rows[] = [
                            'ext_id' => (string)($p['sku'] ?? ''),
                            'variant' => '',
                            'name' => (string)($p['product_name'] ?? ''),
                            'category' => (string)($p['category'] ?? ''),
                            'brand' => (string)($p['brand'] ?? ''),
                            'image' => '',
                            'price' => (float)($p['price'] ?? 0),
                            'stock' => 0,
                            'status' => (!empty($p['seller_product_status']) && !empty($p['buyer_product_status'])) ? 1 : 0,
                            'note' => (string)($p['desc'] ?? ''),
                        ];
                    }
                } else {
                    $message = $r['error'];
                }
            } elseif ($source === 'premium') {
                $r = arb_get('/api/v1/premium/products');
                if ($r['ok'] && isset($r['data']['data']) && is_array($r['data']['data'])) {
                    foreach ($r['data']['data'] as $p) {
                        $variants = is_array($p['variants'] ?? null) ? $p['variants'] : [];
                        $image = (string)($p['image'] ?? '');
                        if ($image !== '' && strpos($image, 'http') !== 0) {
                            $image = $c['base'] . '/' . ltrim($image, '/');
                        }
                        $desc = trim((string)($p['description'] ?? ''));
                        if (empty($variants)) {
                            $rows[] = [
                                'ext_id' => (string)($p['id'] ?? ''),
                                'variant' => '',
                                'name' => (string)($p['name'] ?? ''),
                                'category' => 'Premium',
                                'brand' => (string)($p['name'] ?? ''),
                                'image' => $image,
                                'price' => 0,
                                'stock' => 0,
                                'status' => 0,
                                'note' => $desc,
                            ];
                        }
                        foreach ($variants as $v) {
                            $rows[] = [
                                'ext_id' => (string)($p['id'] ?? ''),
                                'variant' => (string)($v['label'] ?? ''),
                                'name' => trim((string)($p['name'] ?? '') . ' ' . (string)($v['label'] ?? '')),
                                'category' => 'Premium',
                                'brand' => (string)($p['name'] ?? ''),
                                'image' => $image,
                                'price' => (float)($v['price'] ?? 0),
                                'stock' => (int)($v['stock'] ?? 0),
                                'status' => ((int)($v['stock'] ?? 0) > 0) ? 1 : 0,
                                'note' => $desc,
                            ];
                        }
                    }
                } else {
                    $message = $r['error'];
                }
            } else {
                $message = 'Sumber belum didukung.';
            }

            $ins = 0;
            $upd = 0;
            foreach ($rows as $row) {
                if ($row['ext_id'] === '') continue;
                $saved = arb_product_save($source, $row, $c['markup']);
                if ($saved === 'insert') $ins++;
                elseif ($saved === 'update') $upd++;
            }

            $ok = $message === '';
            global $conn;
            $src = mysqli_real_escape_string($conn, $source);
            $msg = mysqli_real_escape_string($conn, mb_substr($ok ? 'Sinkron selesai' : $message, 0, 255));
            $total = count($rows);
            mysqli_query($conn, "INSERT INTO arbakti_syncs (source, total, inserted, updated, ok, message)
                                 VALUES ('$src', $total, $ins, $upd, " . ($ok ? 1 : 0) . ", '$msg')");
            $result[$source] = ['ok' => $ok, 'error' => $message, 'total' => $total, 'inserted' => $ins, 'updated' => $upd];
        }

        if (!empty($result)) arb_sync_price_overrides();
        return $result;
    }
}

if (!function_exists('arb_price_for')) {
    function arb_price_for($modal, $markup = null) {
        $modal = (float)$modal;
        if ($markup === null) {
            $c = arb_cfg();
            $markup = $c['markup'];
        }
        if ($markup <= 0) return $modal;
        // markup 0.3 atau 50 (persen) sama-sama diterima
        $rate = $markup > 1 ? ($markup / 100) : $markup;
        return ceil($modal * (1 + $rate));
    }
}

if (!function_exists('arb_product_save')) {
    function arb_product_save($source, array $row, $markup = null) {
        global $conn;
        $src = mysqli_real_escape_string($conn, $source);
        $ext = mysqli_real_escape_string($conn, mb_substr((string)$row['ext_id'], 0, 96));
        $var = mysqli_real_escape_string($conn, mb_substr((string)($row['variant'] ?? ''), 0, 96));
        $name = mysqli_real_escape_string($conn, mb_substr((string)($row['name'] ?? ''), 0, 190));
        $cat = mysqli_real_escape_string($conn, mb_substr((string)($row['category'] ?? ''), 0, 96));
        $brand = mysqli_real_escape_string($conn, mb_substr((string)($row['brand'] ?? ''), 0, 96));
        $img = mysqli_real_escape_string($conn, mb_substr((string)($row['image'] ?? ''), 0, 255));
        $modal = (float)($row['price'] ?? 0);
        $buyer = arb_price_for($modal, $markup);
        $c = arb_cfg();
        $reseller = arb_price_for($modal, $c['markup_reseller']);
        $stock = (int)($row['stock'] ?? 0);
        $status = !empty($row['status']) ? 1 : 0;
        $note = mysqli_real_escape_string($conn, mb_substr((string)($row['note'] ?? ''), 0, 255));

        $exists = mysqli_query($conn, "SELECT id FROM arbakti_products WHERE source='$src' AND ext_id='$ext' AND variant='$var' LIMIT 1");
        $has = $exists && mysqli_num_rows($exists) > 0;

        if ($has) {
            $id = (int)mysqli_fetch_assoc($exists)['id'];
            mysqli_query($conn, "UPDATE arbakti_products SET name='$name', category='$cat', brand='$brand', image='$img',
                                 price_modal=$modal, price_buyer=$buyer, price_reseller=$reseller, stock=$stock,
                                 status=$status, note='$note' WHERE id=$id LIMIT 1");
            return 'update';
        }

        mysqli_query($conn, "INSERT INTO arbakti_products (source, ext_id, variant, name, category, brand, image,
                             price_modal, price_buyer, price_reseller, stock, status, note)
                             VALUES ('$src','$ext','$var','$name','$cat','$brand','$img',$modal,$buyer,$reseller,$stock,$status,'$note')
                             ON DUPLICATE KEY UPDATE name=VALUES(name), price_modal=VALUES(price_modal),
                             price_buyer=VALUES(price_buyer), price_reseller=VALUES(price_reseller),
                             stock=VALUES(stock), status=VALUES(status), note=VALUES(note)");
        return mysqli_affected_rows($conn) === 1 ? 'insert' : 'update';
    }
}

if (!function_exists('arb_sync_price_overrides')) {
    /**
     * Harga jual yang sudah diatur admin di tabel services tidak boleh ditimpa sinkronisasi.
     * Fungsi ini hanya memastikan price_modal ikut harga Arbakti terbaru.
     */
    function arb_sync_price_overrides() {
        global $conn;
        try {
            mysqli_query($conn, "UPDATE services s
                                 JOIN arbakti_products p ON p.id = s.arb_product_id
                                 SET s.price_modal = p.price_modal
                                 WHERE s.arb_product_id IS NOT NULL");
        } catch (Throwable $e) {
            // kolom arb_product_id belum ada pada pemasangan lama
        }
    }
}

if (!function_exists('arb_products')) {
    function arb_products($source = null, $onlyActive = true, $limit = 500) {
        global $conn;
        $where = [];
        if ($source !== null) $where[] = "source='" . mysqli_real_escape_string($conn, $source) . "'";
        if ($onlyActive) $where[] = "status=1";
        $sql = "SELECT * FROM arbakti_products" . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . " ORDER BY brand ASC, price_buyer ASC LIMIT " . (int)$limit;
        $rows = [];
        $q = mysqli_query($conn, $sql);
        if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
        return $rows;
    }
}

// ============================================================
// TRANSAKSI LOKAL
// ============================================================
if (!function_exists('arb_trx_by_ref')) {
    function arb_trx_by_ref($ref) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $q = mysqli_query($conn, "SELECT * FROM transactions WHERE trx_local='$r' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_trx_by_inv')) {
    function arb_trx_by_inv($invOrder) {
        global $conn;
        $v = mysqli_real_escape_string($conn, (string)$invOrder);
        if ($v === '') return null;
        $q = mysqli_query($conn, "SELECT * FROM transactions WHERE inv_order='$v' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_trx_set_status')) {
    function arb_trx_set_status($ref, $status, $accountData = null, $supplierStatus = null) {
        global $conn;
        $allowed = ['WAITING', 'PAID', 'PROCESSING', 'COMPLETED', 'FAILED'];
        $status = strtoupper((string)$status);
        if (!in_array($status, $allowed, true)) return false;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $st = mysqli_real_escape_string($conn, $status);
        $sets = ["status='$st'"];
        if ($accountData !== null) {
            $ad = mysqli_real_escape_string($conn, (string)$accountData);
            $sets[] = "account_data='$ad'";
        }
        if ($supplierStatus !== null) {
            $ss = mysqli_real_escape_string($conn, mb_substr((string)$supplierStatus, 0, 32));
            $sets[] = "supplier_status='$ss'";
        }
        if ($status === 'PAID') $sets[] = "paid_at=IFNULL(paid_at, NOW())";
        return mysqli_query($conn, "UPDATE transactions SET " . implode(', ', $sets) . " WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_trx_set_inv')) {
    function arb_trx_set_inv($ref, $invOrder) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $v = mysqli_real_escape_string($conn, mb_substr((string)$invOrder, 0, 50));
        if ($v === '') return false;
        return mysqli_query($conn, "UPDATE transactions SET inv_order='$v' WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_trx_append_account')) {
    function arb_trx_append_account($ref, $text) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $t = mysqli_real_escape_string($conn, (string)$text);
        if (trim((string)$text) === '') return false;
        $q = mysqli_query($conn, "SELECT account_data FROM transactions WHERE trx_local='$r' LIMIT 1");
        $old = $q ? (string)(mysqli_fetch_assoc($q)['account_data'] ?? '') : '';
        $new = $old === '' ? $t : rtrim($old) . "\n" . $t;
        return mysqli_query($conn, "UPDATE transactions SET account_data='$new' WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_status_map')) {
    function arb_status_map($supplierStatus) {
        $s = strtolower(trim((string)$supplierStatus));
        if (in_array($s, ['sukses', 'success', 'completed'], true)) return 'COMPLETED';
        if (in_array($s, ['gagal', 'failed', 'cancel', 'canceled', 'cancelled'], true)) return 'FAILED';
        return 'PROCESSING';
    }
}

// ============================================================
// PESANAN KE SUPPLIER
// ============================================================
if (!function_exists('arb_place_order')) {
    /**
     * Kirim pesanan ke Arbakti sesuai sumber produk transaksi.
     * $trx: baris transactions (butuh arb_source, arb_ext_id, arb_variant, arb_target, qty, trx_local).
     */
    function arb_place_order(array $trx) {
        $source = (string)($trx['arb_source'] ?? '');
        $ref = (string)($trx['trx_local'] ?? '');
        $qty = max(1, (int)($trx['qty'] ?? 1));
        $target = (string)($trx['arb_target'] ?? ($trx['target_wa'] ?? ''));

        if ($source === '' || $ref === '') {
            return ['ok' => false, 'error' => 'Transaksi belum dipetakan ke produk Arbakti.', 'ref' => '', 'data' => null];
        }

        if ($source === 'premium') {
            $body = ['product_id' => (string)$trx['arb_ext_id'], 'quantity' => $qty];
            if ((string)($trx['arb_variant'] ?? '') !== '') $body['variant'] = (string)$trx['arb_variant'];
            $r = arb_post('/api/v1/premium/order', $body);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            return ['ok' => true, 'error' => '', 'ref' => (string)($data['ref_id'] ?? ''), 'data' => $data];
        }

        if ($source === 'topup') {
            $r = arb_post('/api/v1/transaction', [
                'sku' => (string)$trx['arb_ext_id'],
                'target' => $target,
                'ref_id' => $ref,
            ]);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            return ['ok' => true, 'error' => '', 'ref' => (string)($data['ref_id'] ?? $ref), 'data' => $data];
        }

        if ($source === 'otp') {
            $meta = json_decode((string)($trx['arb_variant'] ?? ''), true);
            $body = [
                'service_id' => (int)($meta['service_id'] ?? 0),
                'number_id' => (int)($meta['number_id'] ?? 0),
                'provider_id' => (string)($meta['provider_id'] ?? ''),
                'operator_id' => (int)($meta['operator_id'] ?? 1),
                'ref_id' => $ref,
            ];
            $r = arb_post('/api/v1/otp/order', $body);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            return ['ok' => true, 'error' => '', 'ref' => (string)($data['ref_id'] ?? $ref), 'data' => $data];
        }

        if ($source === 'sosmed') {
            $meta = json_decode((string)($trx['arb_variant'] ?? ''), true);
            $body = [
                'service' => (int)($meta['service'] ?? 0),
                'target' => $target,
                'quantity' => $qty,
                'ref_id' => $ref,
            ];
            if (!empty($meta['comments'])) $body['comments'] = $meta['comments'];
            $r = arb_post('/api/v1/sosmed/order', $body);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            return ['ok' => true, 'error' => '', 'ref' => (string)($data['ref_id'] ?? $ref), 'data' => $data];
        }

        return ['ok' => false, 'error' => 'Sumber produk tidak dikenal: ' . $source, 'ref' => '', 'data' => null];
    }
}

if (!function_exists('arb_order_items_text')) {
    function arb_order_items_text(array $data) {
        $items = $data['items'] ?? [];
        if (!is_array($items)) $items = [$items];
        $lines = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item !== '') $lines[] = $item;
        }
        return implode("\n", $lines);
    }
}
