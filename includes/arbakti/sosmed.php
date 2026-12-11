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
            $serverRaw = $row['server'] ?? $row['server_name'] ?? $row['service_server'] ?? '';
            $serverLabel = arb_sosmed_server_label($serverRaw);
            $category = trim((string)($row['category_name'] ?? $row['service_category'] ?? ''));
            if ($category === '') $category = arb_sosmed_category($name);
            $items[] = [
                'id' => $id,
                'name' => $name,
                'price' => (float)($row['price'] ?? $row['rate'] ?? 0),
                'min' => (int)($row['min'] ?? $row['min_order'] ?? 1),
                'max' => arb_sosmed_max($row['max'] ?? $row['max_order'] ?? 0),
                'platform' => $platform,
                'server' => $serverLabel,
                'category' => $category,
                'type' => (string)($row['type'] ?? ''),
                'refill' => !empty($row['refill']),
                'note' => (string)($row['description'] ?? $row['desc'] ?? ''),
            ];
        }
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_sosmed_server_label')) {
    /** Server dari API bisa angka, teks kosong, atau nama. Semua jadi label rapi. */
    function arb_sosmed_server_label($raw) {
        if (is_array($raw)) $raw = reset($raw);
        $t = trim((string)$raw);
        if ($t === '' || $t === '0') return 'Utama';
        if (ctype_digit($t)) return 'Server ' . $t;
        return mb_substr($t, 0, 40);
    }
}

if (!function_exists('arb_sosmed_note')) {
    /** Catatan layanan: buang batas atas mustahil yang terlanjur tersimpan. */
    function arb_sosmed_note($note) {
        $t = trim((string)$note);
        if ($t === '') return '';
        $t = preg_replace('/\bmaks\s+\d{9,}/iu', '', $t);
        $t = preg_replace('/\s*·\s*·\s*/u', ' · ', (string)$t);
        return trim((string)$t, " ·,;\t\n");
    }
}

if (!function_exists('arb_sosmed_max')) {
    /** Batas atas dari API kadang berupa angka mustahil; anggap tak terbatas. */
    function arb_sosmed_max($raw) {
        $v = (int)$raw;
        return ($v <= 0 || $v > 100000000) ? 0 : $v;
    }
}

if (!function_exists('arb_sosmed_clean_name')) {
    /** Nama dari supplier kadang sudah mengandung entitas HTML ganda. */
    function arb_sosmed_clean_name($name) {
        $t = (string)$name;
        for ($i = 0; $i < 2; $i++) {
            $d = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($d === $t) break;
            $t = $d;
        }
        return trim($t);
    }
}

if (!function_exists('arb_sosmed_target_kind')) {
    /**
     * Jenis kolom target: komentar (link + daftar komentar), username tanpa @,
     * atau link postingan. Dipakai halaman form dan validasi pesanan.
     */
    function arb_sosmed_target_kind($name) {
        $n = mb_strtolower((string)$name);
        if (strpos($n, 'komentar') !== false || strpos($n, 'comment') !== false) return 'comments';
        foreach (['follower', 'subscriber', 'member', 'join', 'pelanggan'] as $needle) {
            if (strpos($n, $needle) !== false) return 'username';
        }
        return 'link';
    }
}

if (!function_exists('arb_sosmed_category')) {
    /** Tebak kategori layanan dari namanya kalau API tidak mengirim kategori. */
    function arb_sosmed_category($name) {
        $n = mb_strtolower((string)$name);
        $map = [
            'Comments' => ['komentar', 'comment'],
            'Followers' => ['follower', 'subscriber', 'member', 'join', 'pelanggan'],
            'Likes' => ['like', 'suka', 'react'],
            'Views' => ['view', 'tayangan', 'play', 'impression', 'stream'],
            'Shares' => ['share', 'bagikan', 'retweet', 'repost'],
            'Saves' => ['save', 'bookmark', 'simpan'],
            'Live' => ['live', 'jam tayang', 'streaming'],
        ];
        foreach ($map as $label => $needles) {
            foreach ($needles as $needle) {
                if (strpos($n, $needle) !== false) return $label;
            }
        }
        return 'Lainnya';
    }
}

if (!function_exists('arb_sosmed_platform_list')) {
    /** Platform yang dijual, sesuai urutan di halaman. */
    function arb_sosmed_platform_list() {
        return [
            'Instagram'  => ['asset' => 'instagram',  'aliases' => ['instagram', 'ig']],
            'TikTok'     => ['asset' => 'tiktok',     'aliases' => ['tiktok', 'tik tok']],
            'Facebook'   => ['asset' => 'facebook',   'aliases' => ['facebook', 'fb', 'meta']],
            'Telegram'   => ['asset' => 'telegram',   'aliases' => ['telegram', 'tg']],
            'Shopee'     => ['asset' => 'shopee',     'aliases' => ['shopee']],
            'Discord'    => ['asset' => 'discord',    'aliases' => ['discord']],
            'YouTube'    => ['asset' => 'youtube',    'aliases' => ['youtube', 'yt']],
            'Deezer'     => ['asset' => 'deezer',     'aliases' => ['deezer']],
            'Bilibili'   => ['asset' => 'bilibili',   'aliases' => ['bilibili', 'b station']],
            'Snack Video'=> ['asset' => 'snackvideo', 'aliases' => ['snack video', 'snackvideo', 'snack']],
            'Threads'    => ['asset' => 'threads',    'aliases' => ['threads']],
            'Twitter'    => ['asset' => 'twitter',    'aliases' => ['twitter', 'x', 'x/twitter', 'twitter/x']],
        ];
    }
}

if (!function_exists('arb_sosmed_allowed')) {
    /** Nama platform dari supplier menjadi nama baku, atau '' bila tidak dijual. */
    function arb_sosmed_allowed($label) {
        $key = strtolower(trim((string)$label));
        $key = preg_replace('/\s+/', ' ', $key);
        if ($key === '') return '';
        foreach (arb_sosmed_platform_list() as $canon => $info) {
            if ($key === strtolower($canon)) return $canon;
            if (in_array($key, $info['aliases'], true)) return $canon;
        }
        return '';
    }
}

if (!function_exists('arb_sosmed_asset')) {
    /** Gambar platform di assets/sosmed, atau '' bila belum ada. */
    function arb_sosmed_asset($canon) {
        $list = arb_sosmed_platform_list();
        $slug = $list[$canon]['asset'] ?? '';
        if ($slug === '') return '';
        foreach (['webp', 'png', 'jpg', 'jpeg'] as $ext) {
            $rel = 'assets/sosmed/' . $slug . '.' . $ext;
            if (is_file(ARB_ROOT . '/' . $rel)) return $rel;
        }
        return '';
    }
}

if (!function_exists('arb_sosmed_purge_extra')) {
    /** Hapus layanan sosmed yang platformnya tidak dijual. */
    function arb_sosmed_purge_extra() {
        global $conn;
        if (!$conn) return 0;
        $q = mysqli_query($conn, "SELECT id, brand FROM arbakti_products WHERE source='sosmed'");
        if (!$q) return 0;
        $ids = [];
        while ($r = mysqli_fetch_assoc($q)) {
            if (arb_sosmed_allowed($r['brand']) === '') $ids[] = (int)$r['id'];
        }
        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            mysqli_query($conn, "DELETE FROM arbakti_products WHERE id IN (" . implode(',', $chunk) . ")");
            $deleted += count($chunk);
        }
        return $deleted;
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
        $allowed = 0;
        foreach ($res['items'] as $item) {
            $platform = arb_sosmed_allowed($item['platform']);
            if ($platform === '') continue;
            $item['platform'] = $platform;
            $allowed++;
            $bits = [];
            if ($item['min'] > 0) $bits[] = 'min ' . $item['min'];
            if ($item['max'] > 0 && $item['max'] <= 100000000) $bits[] = 'maks ' . $item['max'];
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
            $ext = mysqli_real_escape_string($conn, (string)$item['id']);
            $srv = mysqli_real_escape_string($conn, (string)$item['server']);
            $cat = mysqli_real_escape_string($conn, (string)$item['category']);
            mysqli_query($conn, "UPDATE arbakti_products SET sosmed_server='$srv', sosmed_category='$cat'
                                 WHERE source='sosmed' AND ext_id='$ext' LIMIT 1");
        }
        $purged = arb_sosmed_purge_extra();
        $msg = 'Sinkron selesai';
        if ($purged > 0) $msg .= ', ' . $purged . ' layanan di luar daftar dibersihkan';
        arb_sync_log('sosmed', $allowed, $ins, $upd, true, $msg);
        return ['ok' => true, 'error' => '', 'total' => $allowed, 'inserted' => $ins, 'updated' => $upd];
    }
}

if (!function_exists('arb_sosmed_pick')) {
    /** Ambil satu layanan sosmed langsung dari tabel, tanpa batas daftar. */
    function arb_sosmed_pick($productId) {
        global $conn;
        $productId = (int)$productId;
        if ($productId <= 0 || !$conn) return null;
        $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$productId AND source='sosmed' LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        if ($row && arb_sosmed_allowed($row['brand']) === '') return null;
        return $row;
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