<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: nomor kosong (OTP)
 * ====================================================================
 * Katalog layanan disimpan di arbakti_products sumber 'otp'.
 * Daftar negara dan operator di-cache di arbakti_cache.
 * Jalur endpoint bisa diubah lewat setting arbakti_otp_path_<jenis>.
 * ====================================================================
 */

if (!function_exists('arb_otp_path')) {
    function arb_otp_path($kind) {
        $defaults = [
            'services' => '/api/v1/otp/services',
            'countries' => '/api/v1/otp/countries',
            'operators' => '/api/v1/otp/operators',
            'order' => '/api/v1/otp/order',
        ];
        $default = $defaults[$kind] ?? ('/api/v1/otp/' . $kind);
        $saved = trim((string)ark_setting('arbakti_otp_path_' . $kind, ''));
        return $saved !== '' ? $saved : $default;
    }
}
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

        $paths = [arb_otp_path('services')];
        foreach (['/api/v1/otp/service', '/api/v1/otp/products', '/api/v1/otp/list'] as $alt) {
            if (!in_array($alt, $paths, true)) $paths[] = $alt;
        }

        $items = [];
        $tried = [];
        $hint = '';
        foreach ($paths as $path) {
            $r = arb_get($path);
            if (!$r['ok']) {
                $tried[] = $path . ' (' . $r['error'] . ')';
                continue;
            }
            $rows = arb_rows_from($r['data'], ['data', 'services', 'items', 'result']);
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $id = (int)($row['service_code'] ?? $row['id'] ?? $row['service_id'] ?? 0);
                if ($id <= 0) continue;
                $items[] = [
                    'id' => $id,
                    'name' => (string)($row['service_name'] ?? $row['name'] ?? $row['service'] ?? ('Layanan ' . $id)),
                    'price' => (int)($row['price'] ?? $row['price_seller'] ?? 0),
                    'stock' => (int)($row['stock'] ?? 0),
                    'image' => (string)($row['service_img'] ?? ''),
                    'note' => (string)($row['desc'] ?? $row['description'] ?? ''),
                ];
            }
            if (!empty($items)) {
                ark_save_setting('arbakti_otp_path_services', $path);
                break;
            }
            $tried[] = $path . ' -> ' . mb_substr((string)json_encode($r['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 150);
            $hint = arb_shape_hint($r['data']);
        }

        if (empty($items)) {
            return ['ok' => false, 'error' => mb_substr('Layanan OTP kosong. Dicoba: ' . implode('; ', $tried), 0, 250), 'items' => []];
        }
        arb_cache_set($key, $items, 900);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_otp_countries')) {
    function arb_otp_countries($serviceId, $refresh = false) {
        $serviceId = (int)$serviceId;
        $key = 'otp_countries_v3_' . $serviceId;
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get(arb_otp_path('countries'), ['service_id' => $serviceId]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Daftar negara tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'countries', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['number_id'] ?? $row['id'] ?? $row['country_id'] ?? $row['code'] ?? 0);
            if ($id <= 0) continue;
            $providers = [];
            $plist = is_array($row['pricelist'] ?? null) ? $row['pricelist'] : [];
            foreach ($plist as $prow) {
                if (!is_array($prow)) continue;
                $pid = (string)($prow['provider_id'] ?? '');
                if ($pid === '') continue;
                $srv = (int)($prow['server_id'] ?? $prow['server'] ?? 0);
                $providers[] = [
                    'provider_id' => $pid,
                    'operator_id' => $srv > 0 ? $srv : 1,
                    'name' => $srv > 0 ? 'Server ' . $srv : $pid,
                    'price' => (int)($prow['price'] ?? $prow['rate'] ?? 0),
                    'stock' => (int)($prow['stock'] ?? 0),
                    'available' => !isset($prow['available']) || !empty($prow['available']),
                ];
            }
            $items[] = [
                'id' => $id,
                'name' => (string)($row['country_name'] ?? $row['name'] ?? $row['country'] ?? $row['label'] ?? ('Negara ' . $id)),
                'price' => (int)($row['price'] ?? $row['cost'] ?? 0),
                'stock' => (int)($row['stock_total'] ?? $row['stock'] ?? 0),
                'providers' => $providers,
                'country' => (string)($row['iso_code'] ?? $row['country'] ?? $row['country_code'] ?? $row['code'] ?? ''),
                'raw' => $row,
            ];
        }
        arb_cache_set($key, $items, 900);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_otp_country_label')) {
    /** Nama negara huruf kecil untuk parameter country, mis. indonesia. */
    function arb_otp_country_label($serviceId, $numberId) {
        $res = arb_otp_countries((int)$serviceId);
        foreach ($res['items'] as $item) {
            if ((int)$item['id'] === (int)$numberId) return strtolower(trim((string)$item['name']));
        }
        return '';
    }
}

if (!function_exists('arb_otp_operators')) {
    /**
     * Daftar operator Arbakti. Endpoint resmi memakai country (nama negara
     * huruf kecil) dan provider_id dari pricelist, bukan service_id.
     */
    function arb_otp_operators($serviceId, $numberId, $refresh = false, $country = '', $providerId = '') {
        $serviceId = (int)$serviceId;
        $numberId = (int)$numberId;
        $country = strtolower(trim((string)$country));
        $providerId = trim((string)$providerId);
        $key = 'otp_ops_v3_' . $serviceId . '_' . $numberId . '_' . md5($country . '|' . $providerId);
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }

        if ($country === '') $country = arb_otp_country_label($serviceId, $numberId);
        if ($country === '') {
            return ['ok' => false, 'error' => 'Nama negara tidak dikenal, pakai daftar operator dari pricelist.', 'items' => []];
        }

        $query = ['country' => $country];
        if ($providerId !== '') $query['provider_id'] = $providerId;
        $r = arb_get(arb_otp_path('operators'), $query);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Daftar operator tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'operators', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $opId = (int)($row['id'] ?? $row['operator_id'] ?? 0);
            if ($opId <= 0) continue;
            $items[] = [
                'provider_id' => $providerId !== '' ? $providerId : (string)($row['provider_id'] ?? ''),
                'operator_id' => $opId,
                'name' => (string)($row['name'] ?? $row['operator_name'] ?? ('Operator ' . $opId)),
                'price' => 0,
                'stock' => 0,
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

if (!function_exists('arb_otp_providers')) {
    /**
     * Daftar operator untuk satu negara. Arbakti menaruh pricelist
     * (provider, stok, harga) langsung di baris negara, jadi tidak
     * perlu endpoint operator terpisah.
     */
    function arb_otp_providers($serviceId, $numberId) {
        $numberId = (int)$numberId;
        $res = arb_otp_countries((int)$serviceId);
        foreach ($res['items'] as $item) {
            if ((int)$item['id'] === $numberId) {
                return ['ok' => true, 'error' => '', 'items' => $item['providers'] ?? []];
            }
        }
        return ['ok' => false, 'error' => 'Negara tidak ditemukan pada layanan ini.', 'items' => []];
    }
}