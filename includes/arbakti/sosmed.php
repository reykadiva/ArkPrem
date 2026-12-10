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
    /**
     * Tarik daftar layanan sosmed. Tidak di-cache karena isinya puluhan
     * ribu baris; katalog toko membaca tabel arbakti_products.
     */
    function arb_sosmed_services($refresh = false) {
        $r = arb_get('/api/v1/sosmed/services');
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Layanan sosmed tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'services', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['id'] ?? $row['service'] ?? 0);
            if ($id <= 0) continue;
            $name = (string)($row['service_name'] ?? $row['name'] ?? ('Layanan ' . $id));
            $platform = trim((string)($row['platform_name'] ?? ''));
            if ($platform === '') $platform = trim((string)($row['category_name'] ?? ''));
            if ($platform === '') $platform = trim((string)($row['platform'] ?? ''));
            if ($platform === '') $platform = trim((string)($row['category'] ?? ''));
            if ($platform === '') $platform = arb_sosmed_platform($name);
            $items[] = [
                'id' => $id,
                'name' => $name,
                'price' => (float)($row['price'] ?? $row['rate'] ?? 0),
                'min' => (int)($row['min'] ?? $row['min_order'] ?? 1),
                'max' => (int)($row['max'] ?? $row['max_order'] ?? 0),
                'platform' => $platform,
                'server' => (int)($row['server'] ?? 0),
                'type' => (string)($row['type'] ?? ''),
                'refill' => !empty($row['refill']),
                'note' => (string)($row['description'] ?? $row['desc'] ?? ''),
            ];
        }
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_sosmed_sync')) {
    function arb_sosmed_sync() {
        $res = arb_sosmed_services(true);
        if (empty($res['ok'])) {
            arb_sync_log('sosmed', 0, 0, 0, false, $res['error']);
            return ['ok' => false, 'error' => $res['error'], 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }
        $c = arb_cfg();
        $ins = 0;
        $upd = 0;
        foreach ($res['items'] as $item) {
            $bits = [];
            if ($item['min'] > 0) $bits[] = 'min ' . $item['min'];
            if ($item['max'] > 0) $bits[] = 'maks ' . $item['max'];
            if (!empty($item['refill'])) $bits[] = 'garansi refill';
            if ($item['note'] !== '') $bits[] = $item['note'];
            $row = [
                'ext_id' => (string)$item['id'],
                'variant' => '',
                'name' => $item['name'],
                'category' => $item['platform'] !== '' ? $item['platform'] : 'Lainnya',
                'brand' => $item['platform'] !== '' ? $item['platform'] : 'Lainnya',
                'image' => '',
                'price' => (float)$item['price'],
                'min' => (int)$item['min'],
                'max' => (int)$item['max'],
                'stock' => 0,
                'status' => 1,
                'note' => mb_substr(implode(' · ', $bits), 0, 250),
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
    /** Ambil satu layanan sosmed langsung dari tabel, tanpa batas daftar. */
    function arb_sosmed_pick($productId) {
        global $conn;
        $productId = (int)$productId;
        if ($productId <= 0 || !$conn) return null;
        $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$productId AND source='sosmed' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_sosmed_platform')) {
    /** Tebak platform dari nama layanan karena API tidak selalu mengirimnya. */
    function arb_sosmed_platform($name) {
        $n = ' ' . strtolower((string)$name) . ' ';
        $map = [
            'instagram' => 'Instagram', ' ig ' => 'Instagram',
            'tiktok' => 'TikTok', 'tik tok' => 'TikTok',
            'youtube' => 'YouTube', ' yout ' => 'YouTube',
            'facebook' => 'Facebook', ' fb ' => 'Facebook',
            'twitter' => 'Twitter', ' x/twitter' => 'Twitter',
            'telegram' => 'Telegram', 'spotify' => 'Spotify',
            'shopee' => 'Shopee', 'whatsapp' => 'WhatsApp', ' wa ' => 'WhatsApp',
            'threads' => 'Threads', 'linkedin' => 'LinkedIn',
            'soundcloud' => 'SoundCloud', 'likee' => 'Likee',
            'snack' => 'Snack Video', 'douyin' => 'Douyin',
            'google' => 'Google', 'maps' => 'Google Maps',
        ];
        foreach ($map as $needle => $label) {
            if (strpos($n, $needle) !== false) return $label;
        }
        return 'Lainnya';
    }
}