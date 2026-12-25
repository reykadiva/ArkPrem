<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: sinkron katalog aman, rekonsiliasi, status & kuota
 * ====================================================================
 * Aturan utama:
 * - Hanya Top Up Game dan Sosmed Booster yang disinkronkan.
 * - Nokos/OTP tidak pernah dikirim ke API maupun masuk upsert.
 * - Produk yang hilang hanya dinonaktifkan setelah respons lengkap, valid,
 *   HTTP 200, dan tidak terindikasi terpotong. Tidak ada hard-delete.
 * - Satu proses sinkron memakai lock file; request dibatasi kuota harian.
 * ====================================================================
 */

if (!defined('ARB_SYNC_BATCH_DEFAULT')) define('ARB_SYNC_BATCH_DEFAULT', 500);
if (!defined('ARB_SYNC_INTERVAL_DEFAULT')) define('ARB_SYNC_INTERVAL_DEFAULT', 43200); // 12 jam = 2x sehari
if (!defined('ARB_SYNC_DAILY_LIMIT_DEFAULT')) define('ARB_SYNC_DAILY_LIMIT_DEFAULT', 8);
if (!defined('ARB_RECONCILE_MIN_BASELINE')) define('ARB_RECONCILE_MIN_BASELINE', 20);
if (!defined('ARB_RECONCILE_DROP_RATIO')) define('ARB_RECONCILE_DROP_RATIO', 0.5);

if (!function_exists('arb_sync_label')) {
    function arb_sync_label($source) {
        return strtolower((string)$source) === 'sosmed' ? 'Sosmed Booster' : 'Top Up Game';
    }
}

if (!function_exists('arb_sync_endpoint')) {
    function arb_sync_endpoint($source) {
        return strtolower((string)$source) === 'sosmed' ? '/api/v1/sosmed/services' : '/api/v1/products';
    }
}

if (!function_exists('arb_sync_batch_size')) {
    function arb_sync_batch_size() {
        $n = (int)ark_setting('arbakti_sync_batch_size', (string)ARB_SYNC_BATCH_DEFAULT);
        return max(1, min(1000, $n > 0 ? $n : ARB_SYNC_BATCH_DEFAULT));
    }
}

if (!function_exists('arb_sync_interval_seconds')) {
    function arb_sync_interval_seconds() {
        $n = (int)ark_setting('arbakti_sync_interval', (string)ARB_SYNC_INTERVAL_DEFAULT);
        return max(1800, min(86400, $n > 0 ? $n : ARB_SYNC_INTERVAL_DEFAULT));
    }
}

if (!function_exists('arb_sync_daily_limit')) {
    function arb_sync_daily_limit() {
        $n = (int)ark_setting('arbakti_sync_daily_limit', (string)ARB_SYNC_DAILY_LIMIT_DEFAULT);
        return max(1, min(10, $n > 0 ? $n : ARB_SYNC_DAILY_LIMIT_DEFAULT));
    }
}

if (!function_exists('arb_sync_quota_state')) {
    function arb_sync_quota_state() {
        $today = date('Y-m-d');
        $raw = (string)ark_setting('arbakti_sync_quota', '');
        $state = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($state) || (string)($state['date'] ?? '') !== $today) {
            $state = ['date' => $today, 'total' => 0, 'sources' => ['topup' => 0, 'sosmed' => 0]];
        }
        $state['total'] = max(0, (int)($state['total'] ?? 0));
        if (!isset($state['sources']) || !is_array($state['sources'])) $state['sources'] = [];
        foreach (['topup', 'sosmed'] as $s) $state['sources'][$s] = max(0, (int)($state['sources'][$s] ?? 0));
        return $state;
    }
}

if (!function_exists('arb_sync_quota_peek')) {
    function arb_sync_quota_peek() {
        $state = arb_sync_quota_state();
        $state['limit'] = arb_sync_daily_limit();
        $state['remaining'] = max(0, $state['limit'] - (int)$state['total']);
        return $state;
    }
}

if (!function_exists('arb_sync_quota_take')) {
    /** Ambil satu jatah request sinkron harian sebelum memanggil API. */
    function arb_sync_quota_take($source) {
        $source = strtolower((string)$source) === 'sosmed' ? 'sosmed' : 'topup';
        $state = arb_sync_quota_state();
        $limit = arb_sync_daily_limit();
        if ((int)$state['total'] >= $limit) return false;
        $state['total'] = (int)$state['total'] + 1;
        $state['sources'][$source] = (int)($state['sources'][$source] ?? 0) + 1;
        $state['updated_at'] = date('Y-m-d H:i:s');
        ark_save_setting('arbakti_sync_quota', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return true;
    }
}

if (!function_exists('arb_sync_status_all')) {
    function arb_sync_status_all() {
        $raw = (string)ark_setting('arbakti_sync_status', '');
        $data = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }
}

if (!function_exists('arb_sync_status_get')) {
    function arb_sync_status_get($source = null) {
        $all = arb_sync_status_all();
        if ($source === null) return $all;
        $row = $all[(string)$source] ?? null;
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('arb_sync_status_set')) {
    function arb_sync_status_set($source, array $status) {
        $all = arb_sync_status_all();
        $status['source'] = (string)$source;
        $status['label'] = arb_sync_label($source);
        $all[(string)$source] = $status;
        ark_save_setting('arbakti_sync_status', json_encode($all, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

if (!function_exists('arb_cron_status_get')) {
    function arb_cron_status_get() {
        $raw = (string)ark_setting('arbakti_cron_status', '');
        $data = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }
}

if (!function_exists('arb_cron_status_set')) {
    function arb_cron_status_set(array $status) {
        ark_save_setting('arbakti_cron_status', json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

if (!function_exists('arb_sync_lock_acquire')) {
    /** Lock file + kedalaman re-entrant untuk satu proses PHP. */
    function arb_sync_lock_acquire() {
        if (!isset($GLOBALS['arb_sync_lock_depth'])) $GLOBALS['arb_sync_lock_depth'] = 0;
        if ($GLOBALS['arb_sync_lock_depth'] > 0) {
            $GLOBALS['arb_sync_lock_depth']++;
            return true;
        }
        $handle = arb_cron_lock_acquire(ARB_ROOT . '/storage/arbakti_sync.lock');
        if (!$handle) return false;
        $GLOBALS['arb_sync_lock_handle'] = $handle;
        $GLOBALS['arb_sync_lock_depth'] = 1;
        return true;
    }
}

if (!function_exists('arb_sync_lock_release')) {
    function arb_sync_lock_release() {
        $depth = (int)($GLOBALS['arb_sync_lock_depth'] ?? 0);
        if ($depth <= 0) return;
        $depth--;
        $GLOBALS['arb_sync_lock_depth'] = $depth;
        if ($depth === 0 && !empty($GLOBALS['arb_sync_lock_handle']) && is_resource($GLOBALS['arb_sync_lock_handle'])) {
            arb_cron_lock_release($GLOBALS['arb_sync_lock_handle']);
            $GLOBALS['arb_sync_lock_handle'] = null;
        }
    }
}

if (!function_exists('arb_sync_meta_path')) {
    function arb_sync_meta_path($source, $token) {
        $source = preg_replace('/[^a-z]/', '', strtolower((string)$source));
        $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
        return ARB_ROOT . '/storage/arbakti_sync_' . $source . '_' . $token . '_meta.json';
    }
}

if (!function_exists('arb_sync_batch_path')) {
    function arb_sync_batch_path($source, $token, $index) {
        $base = arb_sync_meta_path($source, $token);
        return substr($base, 0, -strlen('_meta.json')) . '_batch_' . (int)$index . '.json';
    }
}

if (!function_exists('arb_sync_cleanup_queue')) {
    function arb_sync_cleanup_queue($source, $token) {
        $source = preg_replace('/[^a-z]/', '', strtolower((string)$source));
        $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
        if ($source === '' || $token === '') return;
        $pattern = ARB_ROOT . '/storage/arbakti_sync_' . $source . '_' . $token . '_*';
        foreach ((array)glob($pattern) as $file) {
            if (is_file($file)) @unlink($file);
        }
    }
}

if (!function_exists('arb_sync_active_get')) {
    function arb_sync_active_get() {
        $raw = (string)ark_setting('arbakti_sync_active', '');
        $data = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['source']) || empty($data['token'])) return null;
        $started = (int)($data['started_ts'] ?? 0);
        if ($started > 0 && (time() - $started) > 900) {
            arb_sync_cleanup_queue((string)$data['source'], (string)$data['token']);
            ark_save_setting('arbakti_sync_active', '');
            return null;
        }
        return $data;
    }
}

if (!function_exists('arb_sync_active_set')) {
    function arb_sync_active_set(array $data) {
        ark_save_setting('arbakti_sync_active', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

if (!function_exists('arb_sync_active_clear')) {
    function arb_sync_active_clear($token = null) {
        $active = arb_sync_active_get();
        if ($active && $token !== null && (string)$active['token'] !== (string)$token) return;
        ark_save_setting('arbakti_sync_active', '');
    }
}

if (!function_exists('arb_is_nokos_supplier_row')) {
    /** Deteksi produk Nokos/OTP dari berbagai bentuk field API sebelum upsert. */
    function arb_is_nokos_supplier_row($row, $source = '') {
        if (!is_array($row)) return false;
        $src = strtolower(trim((string)($source !== '' ? $source : ($row['source'] ?? ''))));
        if (in_array($src, ['otp', 'nokos', 'nomor-kosong', 'nomor_kosong', 'nomor kosong'], true)) return true;

        $categoryFields = ['category', 'sub_category', 'subcategory', 'type', 'product_type', 'category_name', 'service_category'];
        $nameFields = ['brand', 'name', 'product_name', 'service_name', 'label', 'slug', 'code'];
        foreach ($categoryFields as $f) {
            if (!isset($row[$f]) || !is_scalar($row[$f])) continue;
            $v = strtolower(trim((string)$row[$f]));
            if ($v === '') continue;
            if (preg_match('/\b(?:nokos|nomor\s+kosong|otp|virtual\s+(?:number|phone|nomor)|nomor\s+virtual)\b/i', $v)) return true;
        }
        foreach ($nameFields as $f) {
            if (!isset($row[$f]) || !is_scalar($row[$f])) continue;
            $v = strtolower(trim((string)$row[$f]));
            if ($v === '') continue;
            if (preg_match('/\b(?:nokos|nomor\s+kosong|virtual\s+(?:number|phone|nomor)|nomor\s+virtual)\b|\botp\b/i', $v)) return true;
        }
        return false;
    }
}

if (!function_exists('arb_nokos_local_stats')) {
    /** Hitung sisa data Nokos lokal untuk laporan admin (tidak menghapus apa pun). */
    function arb_nokos_local_stats() {
        global $conn;
        $empty = ['ok' => false, 'total' => 0, 'active' => 0];
        if (!$conn) return $empty;
        $sql = "SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN status=1 THEN 1 ELSE 0 END),0) AS active
                FROM arbakti_products
                WHERE source IN ('otp','nokos')
                   OR LOWER(COALESCE(category,'')) IN ('otp','nokos','nomor kosong')
                   OR LOWER(COALESCE(category,'')) LIKE '%nokos%'
                   OR LOWER(COALESCE(category,'')) LIKE '%nomor kosong%'
                   OR LOWER(COALESCE(name,'')) LIKE '%nokos%'
                   OR LOWER(COALESCE(name,'')) LIKE '%nomor kosong%'
                   OR LOWER(COALESCE(name,'')) LIKE 'otp %'
                   OR LOWER(COALESCE(name,'')) LIKE '% otp %'
                   OR LOWER(COALESCE(name,'')) LIKE '% otp'
                   OR LOWER(COALESCE(brand,'')) LIKE '%nokos%'
                   OR LOWER(COALESCE(brand,'')) LIKE '%nomor kosong%'";
        $q = @mysqli_query($conn, $sql);
        if (!$q) return $empty;
        $row = mysqli_fetch_assoc($q);
        return ['ok' => true, 'total' => (int)($row['total'] ?? 0), 'active' => (int)($row['active'] ?? 0)];
    }
}

if (!function_exists('arb_sync_guard_drop')) {
    /** Guard anti-wipe: turun >50% dari baseline sukses yang cukup besar dianggap tidak wajar. */
    function arb_sync_guard_drop($previousPulled, $pulled) {
        $previousPulled = (int)$previousPulled;
        $pulled = (int)$pulled;
        if ($previousPulled < ARB_RECONCILE_MIN_BASELINE) return '';
        $minimum = (int)ceil($previousPulled * ARB_RECONCILE_DROP_RATIO);
        if ($pulled < $minimum) {
            return 'Rekonsiliasi dibatalkan: jumlah item turun drastis (' . $pulled . ' dari ' . $previousPulled . ').';
        }
        return '';
    }
}

if (!function_exists('arb_sync_fetch_source')) {
    /** Satu request per kategori. Tidak ada fallback endpoint kedua dan tidak ada retry kuota. */
    function arb_sync_fetch_source($source) {
        $source = strtolower(trim((string)$source));
        $out = ['ok' => false, 'status' => 0, 'rows' => [], 'raw_count' => 0, 'error' => '', 'endpoint' => arb_sync_endpoint($source)];
        if (!in_array($source, ['topup', 'sosmed'], true)) {
            $out['error'] = 'Kategori Nokos tidak disinkronkan.';
            return $out;
        }
        $keyInfo = arb_api_key_info($source);
        if ((string)($keyInfo['key'] ?? '') === '') {
            $out['error'] = 'API Key Toko - Produk & Order (' . arb_sync_label($source) . ') belum diisi.';
            return $out;
        }
        if (!arb_sync_quota_take($source)) {
            $out['error'] = 'Batas harian request sinkron (' . arb_sync_daily_limit() . ') tercapai. Coba lagi besok.';
            return $out;
        }
        if ($source === 'topup') {
            $r = arb_get('/api/v1/products', [], 'topup', 120, ['attempts' => 1]);
            $out['status'] = (int)($r['status'] ?? 0);
            if (empty($r['ok'])) {
                $out['error'] = (string)($r['error'] ?? 'Respons katalog tidak valid.');
                return $out;
            }
            $payload = $r['data'] ?? null;
            unset($r);
            $rows = arb_rows_from($payload, ['data', 'products', 'items', 'result', 'payload', 'list', 'response']);
            unset($payload);
            if (empty($rows)) {
                $out['error'] = 'Respons katalog kosong atau struktur tidak dikenali.';
                return $out;
            }
            $out['ok'] = true;
            $out['rows'] = $rows;
            $out['raw_count'] = count($rows);
            return $out;
        }
        $res = function_exists('arb_sosmed_services') ? arb_sosmed_services(true) : ['ok' => false, 'error' => 'Modul sosmed belum dimuat.', 'items' => [], 'status' => 0, 'raw_count' => 0];
        $out['status'] = (int)($res['status'] ?? 0);
        if (empty($res['ok']) || empty($res['items'])) {
            $out['error'] = trim((string)($res['error'] ?? ''));
            if ($out['error'] === '') $out['error'] = 'Layanan sosmed kosong atau tidak terbaca.';
            return $out;
        }
        $out['ok'] = true;
        $out['rows'] = $res['items'];
        $out['raw_count'] = (int)($res['raw_count'] ?? count($res['items']));
        return $out;
    }
}

if (!function_exists('arb_sync_load_overrides')) {
    function arb_sync_load_overrides($source) {
        global $conn;
        $map = [];
        if (!$conn) return $map;
        $src = mysqli_real_escape_string($conn, (string)$source);
        $q = @mysqli_query($conn, "SELECT ext_id, variant, price_manual_reseller, price_manual_buyer
                                   FROM arbakti_products
                                   WHERE source='$src' AND (price_manual_reseller IS NOT NULL OR price_manual_buyer IS NOT NULL)");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $k = (string)$r['ext_id'] . "\0" . (string)$r['variant'];
                $map[$k] = [
                    'reseller' => $r['price_manual_reseller'] !== null ? (float)$r['price_manual_reseller'] : null,
                    'buyer' => $r['price_manual_buyer'] !== null ? (float)$r['price_manual_buyer'] : null,
                ];
            }
        }
        return $map;
    }
}

if (!function_exists('arb_sync_prepare_row')) {
    /**
     * @return array{kind:string,row:?array}
     * kind: nokos, filtered, invalid, row
     */
    function arb_sync_prepare_row($source, array $p, array $overrides = []) {
        if (arb_is_nokos_supplier_row($p, $source)) return ['kind' => 'nokos', 'row' => null];

        if ($source === 'topup') {
            $extId = mb_substr((string)($p['sku'] ?? ($p['id'] ?? '')), 0, 96);
            $name = mb_substr((string)($p['product_name'] ?? ($p['name'] ?? '')), 0, 190);
            $brand = mb_substr((string)($p['brand'] ?? ''), 0, 96);
            if (arb_brand_blocked($brand, $name) !== '' || !arb_brand_allowed($brand, $name)) {
                return ['kind' => 'filtered', 'row' => null];
            }
            if ($extId === '') return ['kind' => 'invalid', 'row' => null];
            $modal = (float)($p['price'] ?? ($p['price_seller'] ?? 0));
            $k = $extId . "\0";
            $over = $overrides[$k] ?? ['reseller' => null, 'buyer' => null];
            if ($over['reseller'] !== null && $over['reseller'] < $modal) $over['reseller'] = null;
            if ($over['buyer'] !== null && $over['buyer'] < $modal) $over['buyer'] = null;
            $prices = ark_arbakti_prices('topup', $brand, $modal, $over);
            $buyer = round((float)$prices['buyer']);
            $reseller = round((float)$prices['reseller']);
            if ($reseller < $modal) $reseller = ceil($modal * 1.05);
            if ($buyer < $modal) $buyer = ceil($modal * 1.10);
            if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
            $status = (!isset($p['seller_product_status']) || !empty($p['seller_product_status']))
                && (!isset($p['buyer_product_status']) || !empty($p['buyer_product_status'])) ? 1 : 0;
            return ['kind' => 'row', 'row' => [
                'ext_id' => $extId,
                'variant' => '',
                'name' => $name,
                'category' => mb_substr((string)($p['category'] ?? ($p['sub_category'] ?? ($p['type'] ?? ($p['product_type'] ?? '')))), 0, 96),
                'brand' => $brand,
                'image' => '',
                'price_modal' => $modal,
                'price_buyer' => $buyer,
                'price_reseller' => $reseller,
                'stock' => 0,
                'status' => $status,
                'note' => mb_substr((string)($p['desc'] ?? ($p['description'] ?? '')), 0, 255),
                'min_qty' => 1,
                'max_qty' => 0,
                'sosmed_server' => '',
                'sosmed_category' => '',
            ]];
        }

        if ($source === 'sosmed') {
            $platform = arb_sosmed_allowed($p['platform'] ?? '');
            if ($platform === '') return ['kind' => 'filtered', 'row' => null];
            $extId = mb_substr((string)($p['id'] ?? ''), 0, 96);
            if ($extId === '') return ['kind' => 'invalid', 'row' => null];
            $bits = [];
            if (($p['min'] ?? 0) > 0) $bits[] = 'min ' . (int)$p['min'];
            if (($p['max'] ?? 0) > 0 && (int)$p['max'] <= 100000000) $bits[] = 'maks ' . (int)$p['max'];
            if (!empty($p['refill'])) $bits[] = 'garansi refill';
            if (($p['note'] ?? '') !== '') $bits[] = $p['note'];
            $modal = (float)($p['price'] ?? 0);
            $k = $extId . "\0";
            $over = $overrides[$k] ?? ['reseller' => null, 'buyer' => null];
            if ($over['reseller'] !== null && $over['reseller'] < $modal) $over['reseller'] = null;
            if ($over['buyer'] !== null && $over['buyer'] < $modal) $over['buyer'] = null;
            $prices = ark_arbakti_prices('sosmed', $platform, $modal, $over);
            $buyer = round((float)$prices['buyer']);
            $reseller = round((float)$prices['reseller']);
            if ($reseller < $modal) $reseller = ceil($modal * 1.05);
            if ($buyer < $modal) $buyer = ceil($modal * 1.10);
            if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
            return ['kind' => 'row', 'row' => [
                'ext_id' => $extId,
                'variant' => '',
                'name' => mb_substr((string)($p['name'] ?? ''), 0, 190),
                'category' => $platform,
                'brand' => $platform,
                'image' => '',
                'price_modal' => $modal,
                'price_buyer' => $buyer,
                'price_reseller' => $reseller,
                'stock' => 0,
                'status' => 1,
                'note' => mb_substr(implode(' · ', $bits), 0, 255),
                'min_qty' => max(1, (int)($p['min'] ?? 1)),
                'max_qty' => function_exists('arb_sosmed_max') ? arb_sosmed_max($p['max'] ?? 0) : max(0, (int)($p['max'] ?? 0)),
                'sosmed_server' => mb_substr((string)($p['server'] ?? 'Utama'), 0, 64),
                'sosmed_category' => mb_substr((string)($p['category'] ?? 'Lainnya'), 0, 64),
            ]];
        }
        return ['kind' => 'invalid', 'row' => null];
    }
}

if (!function_exists('arb_sync_prepare')) {
    function arb_sync_prepare($source = 'topup', array $options = []) {
        if (!arb_sync_lock_acquire()) {
            return ['ok' => false, 'error' => 'Sinkron lain sedang berjalan.', 'http' => 0, 'pulled' => 0, 'prepared' => 0, 'source' => (string)$source];
        }
        try {
            return arb_sync_prepare_locked($source, $options);
        } finally {
            arb_sync_lock_release();
        }
    }
}

if (!function_exists('arb_sync_prepare_locked')) {
    function arb_sync_prepare_locked($source, array $options = []) {
        global $conn;
        $source = strtolower(trim((string)$source));
        $trigger = (string)($options['trigger'] ?? 'manual');
        if (!in_array($source, ['topup', 'sosmed'], true)) {
            return ['ok' => false, 'error' => 'Kategori Nokos tidak disinkronkan.', 'http' => 0, 'pulled' => 0, 'prepared' => 0, 'source' => $source];
        }
        if (!$conn) {
            return ['ok' => false, 'error' => 'Database tidak siap.', 'http' => 0, 'pulled' => 0, 'prepared' => 0, 'source' => $source];
        }
        $active = arb_sync_active_get();
        if ($active) {
            return ['ok' => false, 'error' => 'Sinkron ' . arb_sync_label((string)$active['source']) . ' masih berjalan. Tunggu sampai selesai.', 'http' => 0, 'pulled' => 0, 'prepared' => 0, 'source' => $source];
        }

        $previous = arb_sync_status_get($source);
        $lastGoodPulled = (int)($previous['last_good_pulled'] ?? (!empty($previous['ok']) ? ($previous['pulled'] ?? 0) : 0));
        $fetch = arb_sync_fetch_source($source);
        $http = (int)$fetch['status'];
        $pulled = (int)$fetch['raw_count'];
        if (empty($fetch['ok'])) {
            $error = arb_censor_error_text((string)$fetch['error']);
            $status = [
                'ok' => false, 'at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
                'http' => $http, 'pulled' => $pulled, 'prepared' => 0, 'inserted' => 0, 'updated' => 0,
                'deactivated' => 0, 'reconciled' => false, 'reconcile_allowed' => false,
                'nokos_skipped' => 0, 'filtered_skipped' => 0, 'invalid_skipped' => 0,
                'endpoint' => arb_sync_endpoint($source), 'error' => $error, 'warning' => '', 'message' => $error,
                'trigger' => $trigger, 'nokos_left' => 0, 'nokos_active' => 0,
                'last_good_pulled' => $lastGoodPulled,
            ];
            arb_sync_status_set($source, $status);
            arb_sync_log($source, 0, 0, 0, false, $error);
            return array_merge($status, ['ok' => false, 'error' => $error]);
        }

        $guardError = arb_sync_guard_drop($lastGoodPulled, $pulled);
        $batchSize = arb_sync_batch_size();
        $token = strtolower(bin2hex(random_bytes(4)));
        arb_sync_cleanup_queue($source, $token);

        $overrides = arb_sync_load_overrides($source);
        $batchRows = [];
        $batchIndex = 0;
        $prepared = 0;
        $nokos = 0;
        $filtered = 0;
        $invalid = 0;
        $written = [];
        $writeFailed = '';
        foreach ($fetch['rows'] as $rawRow) {
            if (!is_array($rawRow)) { $invalid++; continue; }
            $prep = arb_sync_prepare_row($source, $rawRow, $overrides);
            if ($prep['kind'] === 'nokos') { $nokos++; continue; }
            if ($prep['kind'] === 'filtered') { $filtered++; continue; }
            if ($prep['kind'] === 'invalid' || empty($prep['row'])) { $invalid++; continue; }
            $batchRows[] = $prep['row'];
            $prepared++;
            if (count($batchRows) >= $batchSize) {
                $path = arb_sync_batch_path($source, $token, $batchIndex);
                $json = json_encode($batchRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json === false || @file_put_contents($path, $json, LOCK_EX) === false) {
                    $writeFailed = 'Gagal menulis antrian sinkron ke storage.';
                    break;
                }
                $written[] = $path;
                $batchRows = [];
                $batchIndex++;
            }
        }
        if ($writeFailed === '' && !empty($batchRows)) {
            $path = arb_sync_batch_path($source, $token, $batchIndex);
            $json = json_encode($batchRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || @file_put_contents($path, $json, LOCK_EX) === false) {
                $writeFailed = 'Gagal menulis antrian sinkron ke storage.';
            } else {
                $written[] = $path;
                $batchIndex++;
            }
        }
        if ($writeFailed !== '') {
            arb_sync_cleanup_queue($source, $token);
            $status = [
                'ok' => false, 'at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
                'http' => $http, 'pulled' => $pulled, 'prepared' => 0, 'inserted' => 0, 'updated' => 0,
                'deactivated' => 0, 'reconciled' => false, 'reconcile_allowed' => false,
                'nokos_skipped' => $nokos, 'filtered_skipped' => $filtered, 'invalid_skipped' => $invalid,
                'endpoint' => arb_sync_endpoint($source), 'error' => $writeFailed, 'warning' => '', 'message' => $writeFailed,
                'trigger' => $trigger, 'nokos_left' => 0, 'nokos_active' => 0,
                'last_good_pulled' => $lastGoodPulled,
            ];
            arb_sync_status_set($source, $status);
            arb_sync_log($source, 0, 0, 0, false, $writeFailed);
            return array_merge($status, ['ok' => false, 'error' => $writeFailed]);
        }
        if ($prepared === 0) {
            arb_sync_cleanup_queue($source, $token);
            $error = 'Tidak ada produk yang lolos filter (' . $nokos . ' Nokos dilewati). Rekonsiliasi dibatalkan.';
            $status = [
                'ok' => false, 'at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
                'http' => $http, 'pulled' => $pulled, 'prepared' => 0, 'inserted' => 0, 'updated' => 0,
                'deactivated' => 0, 'reconciled' => false, 'reconcile_allowed' => false,
                'nokos_skipped' => $nokos, 'filtered_skipped' => $filtered, 'invalid_skipped' => $invalid,
                'endpoint' => arb_sync_endpoint($source), 'error' => $error, 'warning' => '', 'message' => $error,
                'trigger' => $trigger, 'nokos_left' => 0, 'nokos_active' => 0,
                'last_good_pulled' => $lastGoodPulled,
            ];
            arb_sync_status_set($source, $status);
            arb_sync_log($source, 0, 0, 0, false, $error);
            return array_merge($status, ['ok' => false, 'error' => $error]);
        }

        $meta = [
            'source' => $source,
            'token' => $token,
            'endpoint' => arb_sync_endpoint($source),
            'http' => $http,
            'pulled' => $pulled,
            'prepared' => $prepared,
            'nokos_skipped' => $nokos,
            'filtered_skipped' => $filtered,
            'invalid_skipped' => $invalid,
            'batch_size' => $batchSize,
            'batch_count' => count($written),
            'completed' => [],
            'inserted' => 0,
            'updated' => 0,
            'reconcile_allowed' => $guardError === '',
            'guard_error' => $guardError,
            'previous_pulled' => (int)($previous['pulled'] ?? 0),
            'trigger' => $trigger,
            'created_at' => date('Y-m-d H:i:s'),
            'started_ts' => time(),
            'started_at' => microtime(true),
        ];
        $metaPath = arb_sync_meta_path($source, $token);
        if (@file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            arb_sync_cleanup_queue($source, $token);
            $error = 'Gagal menyimpan metadata sinkron.';
            return ['ok' => false, 'error' => $error, 'http' => $http, 'pulled' => $pulled, 'prepared' => 0, 'source' => $source];
        }
        arb_sync_active_set(['source' => $source, 'token' => $token, 'started_ts' => time(), 'started_at' => date('Y-m-d H:i:s')]);

        return [
            'ok' => true,
            'source' => $source,
            'label' => arb_sync_label($source),
            'endpoint' => $meta['endpoint'],
            'token' => $token,
            'http' => $http,
            'pulled' => $pulled,
            'prepared' => $prepared,
            'nokos_skipped' => $nokos,
            'filtered_skipped' => $filtered,
            'invalid_skipped' => $invalid,
            'batch_size' => $batchSize,
            'batch_count' => count($written),
            'reconcile_allowed' => $guardError === '',
            'warning' => $guardError,
        ];
    }
}

if (!function_exists('arb_sync_batch')) {
    function arb_sync_batch($source, $token, $batchIndex) {
        if (!arb_sync_lock_acquire()) {
            return ['ok' => false, 'error' => 'Sinkron lain sedang berjalan.'];
        }
        try {
            return arb_sync_batch_locked($source, $token, $batchIndex);
        } finally {
            arb_sync_lock_release();
        }
    }
}

if (!function_exists('arb_sync_batch_locked')) {
    function arb_sync_batch_locked($source, $token, $batchIndex) {
        global $conn;
        $source = strtolower(trim((string)$source));
        $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
        $batchIndex = (int)$batchIndex;
        if (!in_array($source, ['topup', 'sosmed'], true) || $token === '') {
            return ['ok' => false, 'error' => 'Parameter sinkron tidak valid.'];
        }
        $metaPath = arb_sync_meta_path($source, $token);
        $meta = is_file($metaPath) ? json_decode((string)@file_get_contents($metaPath), true) : null;
        if (!is_array($meta) || (string)($meta['source'] ?? '') !== $source || (string)($meta['token'] ?? '') !== $token) {
            return ['ok' => false, 'error' => 'Antrian sinkron tidak ditemukan atau sudah selesai.'];
        }
        $active = arb_sync_active_get();
        if (!$active || (string)$active['token'] !== $token) {
            return ['ok' => false, 'error' => 'Antrian sinkron tidak aktif.'];
        }
        $totalBatches = (int)($meta['batch_count'] ?? 0);
        if ($batchIndex < 0 || $batchIndex >= $totalBatches) {
            return ['ok' => false, 'error' => 'Indeks batch di luar rentang.'];
        }
        if (isset($meta['completed'][(string)$batchIndex])) {
            $done = count($meta['completed']);
            return [
                'ok' => true, 'source' => $source, 'token' => $token, 'batch' => $batchIndex,
                'batch_inserted' => 0, 'batch_updated' => 0, 'already_processed' => true,
                'completed' => $done, 'total_batches' => $totalBatches, 'is_last' => false,
            ];
        }
        $batchPath = arb_sync_batch_path($source, $token, $batchIndex);
        $chunk = is_file($batchPath) ? json_decode((string)@file_get_contents($batchPath), true) : null;
        if (!is_array($chunk) || empty($chunk)) {
            return ['ok' => false, 'error' => 'File batch tidak ditemukan atau rusak.'];
        }

        $srcEsc = mysqli_real_escape_string($conn, $source);
        $extList = [];
        foreach ($chunk as $row) $extList[] = "'" . mysqli_real_escape_string($conn, (string)$row['ext_id']) . "'";
        $existingKeys = [];
        $qEx = @mysqli_query($conn, "SELECT ext_id, variant FROM arbakti_products WHERE source='$srcEsc' AND ext_id IN (" . implode(',', array_unique($extList)) . ")");
        if ($qEx) {
            while ($er = mysqli_fetch_assoc($qEx)) {
                $existingKeys[(string)$er['ext_id'] . "\0" . (string)$er['variant']] = true;
            }
        }
        $existingCount = 0;
        $values = [];
        foreach ($chunk as $row) {
            $key = (string)$row['ext_id'] . "\0" . (string)$row['variant'];
            if (isset($existingKeys[$key])) $existingCount++;
            $ext = mysqli_real_escape_string($conn, (string)$row['ext_id']);
            $var = mysqli_real_escape_string($conn, (string)$row['variant']);
            $name = mysqli_real_escape_string($conn, (string)$row['name']);
            $cat = mysqli_real_escape_string($conn, (string)$row['category']);
            $brand = mysqli_real_escape_string($conn, (string)$row['brand']);
            $img = mysqli_real_escape_string($conn, (string)$row['image']);
            $note = mysqli_real_escape_string($conn, (string)$row['note']);
            $srv = mysqli_real_escape_string($conn, (string)$row['sosmed_server']);
            $scat = mysqli_real_escape_string($conn, (string)$row['sosmed_category']);
            $values[] = "('$srcEsc','$ext','$var','$name','$cat','$brand','$img',"
                . (float)$row['price_modal'] . ',' . (float)$row['price_buyer'] . ',' . (float)$row['price_reseller'] . ','
                . (int)$row['stock'] . ',' . (int)$row['status'] . ",'$note',"
                . (int)$row['min_qty'] . ',' . (int)$row['max_qty'] . ",'$srv','$scat')";
        }
        $sql = "INSERT INTO arbakti_products
                (source, ext_id, variant, name, category, brand, image, price_modal, price_buyer, price_reseller,
                 stock, status, note, min_qty, max_qty, sosmed_server, sosmed_category)
                VALUES " . implode(',', $values) . "
                ON DUPLICATE KEY UPDATE
                 name=VALUES(name), category=VALUES(category), brand=VALUES(brand), image=VALUES(image),
                 price_modal=VALUES(price_modal),
                 price_manual_reseller=IF(price_manual_reseller IS NOT NULL AND price_manual_reseller < VALUES(price_modal), NULL, price_manual_reseller),
                 price_manual_buyer=IF(price_manual_buyer IS NOT NULL AND price_manual_buyer < VALUES(price_modal), NULL, price_manual_buyer),
                 price_buyer=VALUES(price_buyer), price_reseller=VALUES(price_reseller),
                 stock=VALUES(stock), status=VALUES(status), note=VALUES(note),
                 min_qty=VALUES(min_qty), max_qty=VALUES(max_qty),
                 sosmed_server=VALUES(sosmed_server), sosmed_category=VALUES(sosmed_category)";

        mysqli_begin_transaction($conn);
        try {
            if (!mysqli_query($conn, $sql)) throw new RuntimeException(mysqli_error($conn));
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $error = arb_censor_error_text('Gagal menulis batch: ' . $e->getMessage());
            $prevNow = arb_sync_status_get($source);
            $prevGood = is_array($prevNow) ? (int)($prevNow['last_good_pulled'] ?? 0) : 0;
            $status = [
                'ok' => false, 'at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
                'http' => (int)($meta['http'] ?? 0), 'pulled' => (int)($meta['pulled'] ?? 0), 'prepared' => (int)($meta['prepared'] ?? 0),
                'inserted' => (int)($meta['inserted'] ?? 0), 'updated' => (int)($meta['updated'] ?? 0), 'deactivated' => 0,
                'reconciled' => false, 'reconcile_allowed' => !empty($meta['reconcile_allowed']),
                'nokos_skipped' => (int)($meta['nokos_skipped'] ?? 0), 'filtered_skipped' => (int)($meta['filtered_skipped'] ?? 0),
                'invalid_skipped' => (int)($meta['invalid_skipped'] ?? 0), 'endpoint' => (string)($meta['endpoint'] ?? ''),
                'error' => $error, 'warning' => '', 'message' => $error, 'trigger' => (string)($meta['trigger'] ?? 'manual'),
                'nokos_left' => 0, 'nokos_active' => 0,
                'last_good_pulled' => $prevGood,
            ];
            arb_sync_status_set($source, $status);
            arb_sync_log($source, (int)($meta['prepared'] ?? 0), (int)($meta['inserted'] ?? 0), (int)($meta['updated'] ?? 0), false, $error);
            arb_sync_cleanup_queue($source, $token);
            arb_sync_active_clear($token);
            return ['ok' => false, 'error' => $error];
        }

        $ins = max(0, count($chunk) - $existingCount);
        $upd = $existingCount;
        $meta['completed'][(string)$batchIndex] = ['inserted' => $ins, 'updated' => $upd];
        $meta['inserted'] = (int)($meta['inserted'] ?? 0) + $ins;
        $meta['updated'] = (int)($meta['updated'] ?? 0) + $upd;
        @file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        $doneCount = count($meta['completed']);
        if ($doneCount < $totalBatches) {
            return [
                'ok' => true, 'source' => $source, 'token' => $token, 'batch' => $batchIndex,
                'batch_inserted' => $ins, 'batch_updated' => $upd, 'is_last' => false,
                'completed' => $doneCount, 'total_batches' => $totalBatches,
            ];
        }

        try {
            $final = arb_sync_finalize_locked($source, $meta);
        } catch (Throwable $e) {
            $error = arb_censor_error_text('Gagal finalisasi sinkron: ' . $e->getMessage());
            $prevNow = arb_sync_status_get($source);
            $prevGood = is_array($prevNow) ? (int)($prevNow['last_good_pulled'] ?? 0) : 0;
            arb_sync_status_set($source, [
                'ok' => false, 'at' => date('Y-m-d H:i:s'), 'http' => (int)($meta['http'] ?? 0),
                'pulled' => (int)($meta['pulled'] ?? 0), 'prepared' => (int)($meta['prepared'] ?? 0),
                'inserted' => (int)($meta['inserted'] ?? 0), 'updated' => (int)($meta['updated'] ?? 0),
                'deactivated' => 0, 'reconciled' => false, 'reconcile_allowed' => !empty($meta['reconcile_allowed']),
                'nokos_skipped' => (int)($meta['nokos_skipped'] ?? 0), 'endpoint' => (string)($meta['endpoint'] ?? ''),
                'error' => $error, 'warning' => '', 'message' => $error, 'trigger' => (string)($meta['trigger'] ?? 'manual'),
                'last_good_pulled' => $prevGood,
            ]);
            arb_sync_cleanup_queue($source, $token);
            arb_sync_active_clear($token);
            return ['ok' => false, 'error' => $error];
        }
        arb_sync_cleanup_queue($source, $token);
        arb_sync_active_clear($token);
        return [
            'ok' => true, 'source' => $source, 'token' => $token, 'batch' => $batchIndex,
            'batch_inserted' => $ins, 'batch_updated' => $upd, 'is_last' => true, 'done' => true,
            'completed' => $doneCount, 'total_batches' => $totalBatches, 'final' => $final,
        ];
    }
}

if (!function_exists('arb_sync_finalize_locked')) {
    function arb_sync_finalize_locked($source, array $meta) {
        global $conn;
        $srcEsc = mysqli_real_escape_string($conn, $source);
        $warning = (string)($meta['guard_error'] ?? '');
        $reconciled = false;
        $deactivated = 0;
        $accepted = [];
        $acceptedOk = true;
        $totalBatches = (int)($meta['batch_count'] ?? 0);
        for ($i = 0; $i < $totalBatches; $i++) {
            $batchPath = arb_sync_batch_path($source, (string)$meta['token'], $i);
            $rows = is_file($batchPath) ? json_decode((string)@file_get_contents($batchPath), true) : null;
            if (!is_array($rows)) { $acceptedOk = false; break; }
            foreach ($rows as $row) {
                $accepted[(string)$row['ext_id'] . "\0" . (string)$row['variant']] = true;
            }
        }
        if (empty($meta['reconcile_allowed'])) {
            if ($warning === '') $warning = 'Rekonsiliasi dibatalkan oleh guard.';
            $acceptedOk = false;
        }
        if (!$acceptedOk || empty($accepted)) {
            if ($warning === '') $warning = 'Rekonsiliasi dibatalkan: daftar produk lengkap tidak tersedia.';
        } else {
            $reconciled = true;
            $lastId = 0;
            while (true) {
                $q = @mysqli_query($conn, "SELECT id, ext_id, variant FROM arbakti_products
                                           WHERE source='$srcEsc' AND status=1 AND id > $lastId
                                           ORDER BY id ASC LIMIT 1000");
                if (!$q) {
                    $reconciled = false;
                    $warning = trim($warning . ' Rekonsiliasi terhenti saat membaca produk lokal.');
                    break;
                }
                $seen = 0;
                $disable = [];
                while ($row = mysqli_fetch_assoc($q)) {
                    $seen++;
                    $lastId = (int)$row['id'];
                    $key = (string)$row['ext_id'] . "\0" . (string)$row['variant'];
                    if (!isset($accepted[$key])) $disable[] = (int)$row['id'];
                }
                foreach (array_chunk($disable, 500) as $ids) {
                    $list = implode(',', $ids);
                    if (@mysqli_query($conn, "UPDATE arbakti_products SET status=0, stock=0 WHERE id IN ($list) AND status=1")) {
                        $deactivated += max(0, (int)mysqli_affected_rows($conn));
                    } else {
                        $reconciled = false;
                        $warning = trim($warning . ' Sebagian produk gagal dinonaktifkan.');
                    }
                }
                if ($seen < 1000) break;
            }
        }
        // Sisa data modul Nokos lama: nonaktifkan tanpa hard-delete.
        $nokosDisabled = 0;
        if (@mysqli_query($conn, "UPDATE arbakti_products SET status=0, stock=0 WHERE status=1 AND source IN ('otp','nokos')")) {
            $nokosDisabled = max(0, (int)mysqli_affected_rows($conn));
            $deactivated += $nokosDisabled;
        }
        $nokosStats = arb_nokos_local_stats();
        $inserted = (int)($meta['inserted'] ?? 0);
        $updated = (int)($meta['updated'] ?? 0);
        $prepared = (int)($meta['prepared'] ?? 0);
        $message = 'Sinkron ' . arb_sync_label($source) . ' selesai: ' . $prepared . ' diproses, ' . $inserted . ' baru, ' . $updated . ' diperbarui, ' . $deactivated . ' dinonaktifkan, ' . (int)($meta['nokos_skipped'] ?? 0) . ' Nokos dilewati.';
        if ($warning !== '') $message .= ' ' . $warning;
        $finishedTs = microtime(true);
        $status = [
            'ok' => true,
            'at' => date('Y-m-d H:i:s'),
            'started_at' => date('Y-m-d H:i:s', (int)($meta['started_ts'] ?? time())),
            'finished_at' => date('Y-m-d H:i:s'),
            'duration_ms' => max(0, (int)round(($finishedTs - (float)($meta['started_at'] ?? $finishedTs)) * 1000)),
            'http' => (int)($meta['http'] ?? 0),
            'pulled' => (int)($meta['pulled'] ?? 0),
            'prepared' => $prepared,
            'inserted' => $inserted,
            'updated' => $updated,
            'deactivated' => $deactivated,
            'reconciled' => $reconciled,
            'reconcile_allowed' => !empty($meta['reconcile_allowed']),
            'nokos_skipped' => (int)($meta['nokos_skipped'] ?? 0),
            'filtered_skipped' => (int)($meta['filtered_skipped'] ?? 0),
            'invalid_skipped' => (int)($meta['invalid_skipped'] ?? 0),
            'endpoint' => (string)($meta['endpoint'] ?? ''),
            'error' => '',
            'warning' => arb_censor_error_text($warning, 300),
            'message' => arb_censor_error_text($message, 500),
            'trigger' => (string)($meta['trigger'] ?? 'manual'),
            'nokos_left' => (int)($nokosStats['total'] ?? 0),
            'nokos_active' => (int)($nokosStats['active'] ?? 0),
            'last_good_pulled' => (int)($meta['pulled'] ?? 0),
        ];
        arb_sync_status_set($source, $status);
        arb_sync_log($source, $prepared, $inserted, $updated, true, $message);
        arb_log('sync', $message, [
            'source' => $source, 'http' => $status['http'], 'pulled' => $status['pulled'],
            'inserted' => $inserted, 'updated' => $updated, 'deactivated' => $deactivated,
            'reconciled' => $reconciled, 'warning' => $status['warning'], 'nokos_left' => $status['nokos_left'],
        ]);
        return $status;
    }
}

if (!function_exists('arb_sync_products')) {
    /**
     * Jalankan sinkron penuh untuk sumber yang diminta. Nokos/OTP ditolak
     * sebelum request. Proses upsert tetap dibatch per kategori.
     */
    function arb_sync_products(array $sources = ['topup', 'sosmed'], array $options = []) {
        $result = [];
        $valid = [];
        foreach ($sources as $src) {
            $src = strtolower(trim((string)$src));
            if (!in_array($src, ['topup', 'sosmed'], true)) {
                $result[$src] = ['ok' => false, 'error' => 'Kategori Nokos tidak disinkronkan.', 'total' => 0, 'inserted' => 0, 'updated' => 0, 'deactivated' => 0, 'http' => 0];
                continue;
            }
            $valid[] = $src;
        }
        if (empty($valid)) return $result;
        if (!arb_sync_lock_acquire()) {
            foreach ($valid as $src) $result[$src] = ['ok' => false, 'error' => 'Sinkron lain sedang berjalan.', 'total' => 0, 'inserted' => 0, 'updated' => 0, 'deactivated' => 0, 'http' => 0];
            return $result;
        }
        try {
            foreach ($valid as $src) {
                $prep = arb_sync_prepare_locked($src, $options);
                if (empty($prep['ok'])) {
                    $result[$src] = $prep;
                    continue;
                }
                $token = (string)$prep['token'];
                $batches = (int)$prep['batch_count'];
                $final = null;
                for ($i = 0; $i < $batches; $i++) {
                    $batch = arb_sync_batch_locked($src, $token, $i);
                    if (empty($batch['ok'])) {
                        $result[$src] = $batch;
                        $final = null;
                        break;
                    }
                    if (!empty($batch['final'])) $final = $batch['final'];
                }
                if ($final === null) {
                    if (!isset($result[$src])) $result[$src] = ['ok' => false, 'error' => 'Sinkron tidak selesai.', 'http' => (int)($prep['http'] ?? 0), 'pulled' => (int)($prep['pulled'] ?? 0), 'inserted' => 0, 'updated' => 0, 'deactivated' => 0];
                    continue;
                }
                $final['total'] = (int)($final['prepared'] ?? 0);
                $final['nokos_skipped'] = (int)($prep['nokos_skipped'] ?? 0);
                $final['prepared'] = (int)($prep['prepared'] ?? 0);
                $result[$src] = $final;
            }
        } finally {
            arb_sync_lock_release();
        }
        return $result;
    }
}

if (!function_exists('arb_sync_if_stale')) {
    /** Auto-sync opsional; hormati interval aman dan lock yang sama dengan cron/admin. */
    function arb_sync_if_stale($maxAgeSec = null) {
        global $conn;
        if (!$conn || !arb_ready()) return [];
        $age = $maxAgeSec !== null ? max(1800, (int)$maxAgeSec) : arb_sync_interval_seconds();
        $stale = [];
        foreach (['topup', 'sosmed'] as $src) {
            $srcEsc = mysqli_real_escape_string($conn, $src);
            $q = @mysqli_query($conn, "SELECT created_at FROM arbakti_syncs WHERE source='$srcEsc' AND ok=1 ORDER BY id DESC LIMIT 1");
            $last = $q ? (string)(mysqli_fetch_assoc($q)['created_at'] ?? '') : '';
            if ($last === '' || (time() - strtotime($last)) >= $age) $stale[] = $src;
        }
        if (empty($stale)) return [];
        return arb_sync_products($stale, ['trigger' => 'auto']);
    }
}

if (!function_exists('arb_price_recalc_batch')) {
    /**
     * Hitung ulang harga per potongan id. Hanya baris yang berubah yang
     * di-UPDATE; request admin hanya mengirim parameter skalar.
     */
    function arb_price_recalc_batch($afterId = 0, $limit = 200, $brand = '', $source = '') {
        global $conn;
        $afterId = max(0, (int)$afterId);
        $limit = max(1, min(500, (int)$limit));
        if (!$conn) return ['ok' => false, 'error' => 'Database tidak siap.', 'scanned' => 0, 'updated' => 0, 'next_id' => $afterId, 'done' => true];
        $source = strtolower(trim((string)$source));
        if ($source !== '' && !in_array($source, ['topup', 'sosmed'], true)) {
            return ['ok' => true, 'scanned' => 0, 'updated' => 0, 'next_id' => $afterId, 'done' => true];
        }
        $where = ['id > ' . $afterId, "source IN ('topup','sosmed')"];
        if (in_array($source, ['topup', 'sosmed'], true)) {
            $where[] = "source='" . mysqli_real_escape_string($conn, $source) . "'";
        }
        $brand = trim((string)$brand);
        if ($brand !== '') {
            $where[] = "UPPER(TRIM(brand))='" . mysqli_real_escape_string($conn, strtoupper($brand)) . "'";
        }
        $sql = "SELECT id, source, brand, price_modal, price_buyer, price_reseller, price_manual_reseller, price_manual_buyer
                FROM arbakti_products WHERE " . implode(' AND ', $where) . " ORDER BY id ASC LIMIT $limit";
        $q = @mysqli_query($conn, $sql);
        if (!$q) return ['ok' => false, 'error' => 'Query katalog gagal.', 'scanned' => 0, 'updated' => 0, 'next_id' => $afterId, 'done' => true];
        $scanned = 0;
        $updated = 0;
        $lastId = $afterId;
        while ($row = mysqli_fetch_assoc($q)) {
            $scanned++;
            $id = (int)$row['id'];
            $lastId = $id;
            $modal = (float)$row['price_modal'];
            $over = [
                'reseller' => $row['price_manual_reseller'] !== null ? (float)$row['price_manual_reseller'] : null,
                'buyer' => $row['price_manual_buyer'] !== null ? (float)$row['price_manual_buyer'] : null,
            ];
            $prices = ark_arbakti_prices((string)$row['source'], (string)$row['brand'], $modal, $over);
            $buy = (float)round((float)$prices['buyer']);
            $res = (float)round((float)$prices['reseller']);
            if ($buy < $modal) $buy = (float)ceil($modal * 1.10);
            if ($res < $modal) $res = (float)ceil($modal * 1.05);
            if ($buy < $res) $buy = (float)ceil($res * 1.05);
            if (abs($buy - (float)$row['price_buyer']) > 0.009 || abs($res - (float)$row['price_reseller']) > 0.009) {
                if (@mysqli_query($conn, "UPDATE arbakti_products SET price_buyer=$buy, price_reseller=$res WHERE id=$id LIMIT 1")) {
                    $updated++;
                }
            }
        }
        return ['ok' => true, 'scanned' => $scanned, 'updated' => $updated, 'next_id' => $lastId, 'done' => $scanned < $limit];
    }
}
