<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: nomor kosong (OTP)
 * ====================================================================
 * Katalog layanan disimpan di arbakti_products sumber 'otp'.
 * Daftar negara dan operator di-cache di arbakti_cache.
 * ====================================================================
 */

if (!function_exists('arb_otp_services')) {
    /**
     * Tarik layanan OTP dari Arbakti. $refresh memaksa lewat cache.
     */
    function arb_otp_services($refresh = false) {
        $key = 'otp_services';
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get('/api/v1/otp/services');
        if (!$r['ok']) {
            $cached = arb_cache_get($key, true);
            return ['ok' => false, 'error' => $r['error'] ?: 'Layanan OTP tidak terbaca.', 'items' => is_array($cached) ? $cached : []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'services', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['id'] ?? $row['service_id'] ?? 0);
            if ($id <= 0) continue;
            $items[] = [
                'id' => $id,
                'name' => (string)($row['name'] ?? $row['service'] ?? ('Layanan ' . $id)),
                'price' => (int)($row['price'] ?? $row['price_seller'] ?? 0),
                'stock' => (int)($row['stock'] ?? 0),
                'note' => (string)($row['desc'] ?? $row['description'] ?? ''),
            ];
        }
        arb_cache_set($key, $items, 900);
        if (empty($items)) {
            return ['ok' => false, 'error' => 'Layanan OTP kosong. Bentuk balasan: ' . arb_shape_hint($r['data']), 'items' => []];
        }
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_otp_countries')) {
    function arb_otp_countries($serviceId, $refresh = false) {
        $serviceId = (int)$serviceId;
        $key = 'otp_countries_' . $serviceId;
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get('/api/v1/otp/countries', ['service_id' => $serviceId]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Daftar negara tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'countries', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['id'] ?? $row['number_id'] ?? 0);
            if ($id <= 0) continue;
            $items[] = [
                'id' => $id,
                'name' => (string)($row['name'] ?? $row['country'] ?? $row['label'] ?? ('Negara ' . $id)),
                'price' => (int)($row['price'] ?? 0),
                'stock' => (int)($row['stock'] ?? 0),
            ];
        }
        arb_cache_set($key, $items, 900);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_otp_operators')) {
    function arb_otp_operators($serviceId, $numberId, $refresh = false) {
        $serviceId = (int)$serviceId;
        $numberId = (int)$numberId;
        $key = 'otp_ops_' . $serviceId . '_' . $numberId;
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get('/api/v1/otp/operators', ['service_id' => $serviceId, 'number_id' => $numberId]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Daftar operator tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'operators', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $pid = (string)($row['provider_id'] ?? $row['id'] ?? '');
            if ($pid === '') continue;
            $items[] = [
                'provider_id' => $pid,
                'operator_id' => (int)($row['operator_id'] ?? $row['id'] ?? 1),
                'name' => (string)($row['name'] ?? $row['operator'] ?? ('Operator ' . $pid)),
                'price' => (int)($row['price'] ?? 0),
                'stock' => (int)($row['stock'] ?? 0),
            ];
        }
        arb_cache_set($key, $items, 600);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_otp_sync')) {
    /**
     * Simpan layanan OTP ke arbakti_products supaya bisa tampil di toko.
     */
    function arb_otp_sync() {
        $res = arb_otp_services(true);
        if (empty($res['ok'])) {
            arb_sync_log('otp', 0, 0, 0, false, $res['error']);
            return ['ok' => false, 'error' => $res['error'], 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }
        $c = arb_cfg();
        $ins = 0;
        $upd = 0;
        foreach ($res['items'] as $item) {
            $row = [
                'ext_id' => (string)$item['id'],
                'variant' => '',
                'name' => $item['name'],
                'category' => 'Nomor Kosong',
                'brand' => $item['name'],
                'image' => '',
                'price' => (float)$item['price'],
                'stock' => (int)$item['stock'],
                'status' => 1,
                'note' => (string)$item['note'],
            ];
            $saved = arb_product_save('otp', $row, $c['markup']);
            if ($saved === 'insert') $ins++;
            elseif ($saved === 'update') $upd++;
        }
        arb_sync_log('otp', count($res['items']), $ins, $upd, true, 'Sinkron selesai');
        return ['ok' => true, 'error' => '', 'total' => count($res['items']), 'inserted' => $ins, 'updated' => $upd];
    }
}

if (!function_exists('arb_otp_pick')) {
    /** Ambil satu layanan OTP langsung dari tabel. */
    function arb_otp_pick($productId) {
        global $conn;
        $productId = (int)$productId;
        if ($productId <= 0 || !$conn) return null;
        $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$productId AND source='otp' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}
