<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: sosmed booster
 * ====================================================================
 * Katalog layanan disimpan di arbakti_products sumber 'sosmed'.
 * Harga Arbakti dihitung per 1000 unit, jadi modal =
 * ceil(harga_per_1000 * jumlah / 1000).
 * ====================================================================
 */

if (!function_exists('arb_sosmed_services')) {
    function arb_sosmed_services($refresh = false) {
        $key = 'sosmed_services';
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get('/api/v1/sosmed/services');
        if (!$r['ok']) {
            $cached = arb_cache_get($key, true);
            return ['ok' => false, 'error' => $r['error'] ?: 'Layanan sosmed tidak terbaca.', 'items' => is_array($cached) ? $cached : []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'services', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['id'] ?? $row['service'] ?? 0);
            if ($id <= 0) continue;
            $items[] = [
                'id' => $id,
                'name' => (string)($row['name'] ?? $row['service_name'] ?? ('Layanan ' . $id)),
                'price' => (float)($row['price'] ?? $row['rate'] ?? 0),
                'min' => (int)($row['min'] ?? $row['min_order'] ?? 1),
                'max' => (int)($row['max'] ?? $row['max_order'] ?? 0),
                'platform' => (string)($row['platform'] ?? $row['category'] ?? ''),
                'note' => (string)($row['desc'] ?? $row['description'] ?? ''),
            ];
        }
        arb_cache_set($key, $items, 1800);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_sosmed_sync')) {
    function arb_sosmed_sync() {
        $res = arb_sosmed_services(true);
        if (empty($res['ok'])) {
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
                'category' => $item['platform'] !== '' ? $item['platform'] : 'Sosmed',
                'brand' => $item['platform'] !== '' ? $item['platform'] : 'Sosmed',
                'image' => '',
                'price' => (float)$item['price'],
                'stock' => 0,
                'status' => 1,
                'note' => trim(($item['min'] ? 'min ' . $item['min'] : '') . ($item['max'] ? ' maks ' . $item['max'] : '') . ' ' . $item['note']),
            ];
            $saved = arb_product_save('sosmed', $row, $c['markup']);
            if ($saved === 'insert') $ins++;
            elseif ($saved === 'update') $upd++;
        }
        arb_sync_log('sosmed', count($res['items']), $ins, $upd, true, 'Sinkron selesai');
        return ['ok' => true, 'error' => '', 'total' => count($res['items']), 'inserted' => $ins, 'updated' => $upd];
    }
}

if (!function_exists('arb_sosmed_pick')) {
    function arb_sosmed_pick($productId) {
        $productId = (int)$productId;
        if ($productId <= 0) return null;
        foreach (arb_products('sosmed', true) as $row) {
            if ((int)$row['id'] === $productId) return $row;
        }
        return null;
    }
}
