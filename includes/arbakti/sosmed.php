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
        @ini_set('memory_limit', '512M');

        // Satu request per sync. Retry berlapis di sini sempat melipatgandakan
        // pemakaian kuota ketika supplier membalas 429/5xx.
        $r = arb_get('/api/v1/sosmed/services', [], 'sosmed', 120, ['attempts' => 1]);

        if (empty($r['ok'])) {
            $errDetail = 'HTTP ' . ($r['status'] ?? 0) . ': ' . ($r['error'] ?: 'Layanan sosmed tidak terbaca.');
            if (!empty($r['raw'])) {
                $errDetail .= ' | Raw preview: ' . mb_substr($r['raw'], 0, 300);
            }
            arb_log('sosmed', 'arb_get failed', [
                'status' => $r['status'] ?? 0,
                'error' => $r['error'],
                'raw_size' => isset($r['raw']) ? strlen($r['raw']) : 0,
                'raw_preview' => isset($r['raw']) ? substr($r['raw'], 0, 500) : ''
            ]);
            return ['ok' => false, 'error' => $errDetail, 'items' => [], 'status' => (int)($r['status'] ?? 0), 'raw_count' => 0];
        }

        $dataPayload = $r['data'] ?? null;
        $rawPreviewSize = isset($r['raw']) ? strlen((string)$r['raw']) : 0;
        $status = (int)($r['status'] ?? 0);
        unset($r);
        $rows = arb_rows_from($dataPayload, ['data', 'services', 'items', 'result', 'payload', 'list', 'response']);
        $rawCount = count($rows);
        unset($dataPayload);

        // Log struktur saat rows kosong tetapi HTTP sukses
        if (empty($rows) && is_array($dataPayload)) {
            $hint = function_exists('arb_shape_hint') ? arb_shape_hint($dataPayload) : json_encode(array_keys($dataPayload));
            arb_log('sosmed', 'arb_rows_from return kosong, struktur tidak match', [
                'shape_hint' => $hint,
                'data_keys' => array_keys($dataPayload),
                'raw_size' => $rawPreviewSize
            ]);
            return ['ok' => false, 'error' => 'Struktur JSON tidak dikenali: ' . $hint . ' | HTTP ' . ($status ?: 200), 'items' => [], 'status' => $status, 'raw_count' => $rawCount];
        }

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
        unset($rows);
        return ['ok' => true, 'error' => '', 'items' => $items, 'status' => $status, 'raw_count' => $rawCount];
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
        // Ikon persegi lebih tajam untuk kartu; banner lama dipakai sebagai cadangan.
        foreach (['png', 'webp', 'svg'] as $ext) {
            $rel = 'assets/sosmed/sq/' . $slug . '.' . $ext;
            if (is_file(ARB_ROOT . '/' . $rel)) return $rel;
        }
        foreach (['webp', 'png', 'jpg', 'jpeg'] as $ext) {
            $rel = 'assets/sosmed/' . $slug . '.' . $ext;
            if (is_file(ARB_ROOT . '/' . $rel)) return $rel;
        }
        return '';
    }
}

if (!function_exists('arb_sosmed_purge_extra')) {
    /** Nonaktifkan layanan sosmed yang platformnya tidak dijual, tanpa hapus riwayat. */
    function arb_sosmed_purge_extra() {
        global $conn;
        if (!$conn) return 0;
        $q = mysqli_query($conn, "SELECT id, brand, status FROM arbakti_products WHERE source='sosmed'");
        if (!$q) return 0;
        $ids = [];
        while ($r = mysqli_fetch_assoc($q)) {
            if (arb_sosmed_allowed($r['brand']) === '' && (int)($r['status'] ?? 1) === 1) $ids[] = (int)$r['id'];
        }
        $disabled = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            if (mysqli_query($conn, "UPDATE arbakti_products SET status=0, stock=0 WHERE id IN (" . implode(',', $chunk) . ")")) {
                $disabled += count($chunk);
            }
        }
        return $disabled;
    }
}

if (!function_exists('arb_sosmed_sync')) {
    /**
     * Sinkron katalog sosmed. Puluhan ribu baris, jadi ditulis dengan upsert
     * borongan per 300 baris di dalam transaksi, bukan satu query per layanan.
     */
    function arb_sosmed_sync() {
        global $conn;
        if (function_exists('arb_sync_products')) {
            $res = arb_sync_products(['sosmed']);
            return $res['sosmed'] ?? ['ok' => false, 'error' => 'Sinkron sosmed gagal.', 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        @ignore_user_abort(true);

        $res = arb_sosmed_services(true);
        if (empty($res['ok'])) {
            arb_sync_log('sosmed', 0, 0, 0, false, $res['error']);
            return ['ok' => false, 'error' => $res['error'], 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }
        if (!$conn) {
            return ['ok' => false, 'error' => 'Database tidak siap.', 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }

        $c = arb_cfg();
        $existing = [];
        $q = mysqli_query($conn, "SELECT ext_id, price_manual_reseller, price_manual_buyer FROM arbakti_products WHERE source='sosmed'");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $existing[(string)$r['ext_id']] = [
                    'reseller' => $r['price_manual_reseller'] !== null ? (float)$r['price_manual_reseller'] : null,
                    'buyer' => $r['price_manual_buyer'] !== null ? (float)$r['price_manual_buyer'] : null,
                ];
            }
        }

        $rows = [];
        $allowed = 0;
        foreach ($res['items'] as $item) {
            $platform = arb_sosmed_allowed($item['platform'] ?? '');
            if ($platform === '') continue;
            $allowed++;
            $bits = [];
            if ($item['min'] > 0) $bits[] = 'min ' . $item['min'];
            if ($item['max'] > 0 && $item['max'] <= 100000000) $bits[] = 'maks ' . $item['max'];
            if (!empty($item['refill'])) $bits[] = 'garansi refill';
            if (($item['note'] ?? '') !== '') $bits[] = $item['note'];
            $modal = (float)($item['price'] ?? 0);
            $over = $existing[(string)$item['id']] ?? ['reseller' => null, 'buyer' => null];
            $prices = ark_arbakti_prices('sosmed', $platform, $modal, $over);
            $rows[] = [
                'ext_id' => (string)$item['id'],
                'name' => mb_substr((string)($item['name'] ?? ''), 0, 190),
                'brand' => $platform,
                'price_modal' => $modal,
                'price_buyer' => round((float)$prices['buyer']),
                'price_reseller' => round((float)$prices['reseller']),
                'min' => max(1, (int)($item['min'] ?? 1)),
                'max' => arb_sosmed_max($item['max'] ?? 0),
                'note' => mb_substr(implode(' · ', $bits), 0, 255),
                'server' => mb_substr((string)($item['server'] ?? 'Utama'), 0, 64),
                'category' => mb_substr((string)($item['category'] ?? 'Lainnya'), 0, 64),
            ];
        }

        if (empty($rows)) {
            arb_sync_log('sosmed', 0, 0, 0, false, 'Tidak ada layanan yang cocok dengan daftar platform.');
            return ['ok' => false, 'error' => 'Tidak ada layanan yang cocok dengan daftar platform.', 'total' => 0, 'inserted' => 0, 'updated' => 0];
        }

        $ins = 0;
        $upd = 0;
        $chunks = array_chunk($rows, 300);
        foreach ($chunks as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $ext = mysqli_real_escape_string($conn, $row['ext_id']);
                $name = mysqli_real_escape_string($conn, $row['name']);
                $brand = mysqli_real_escape_string($conn, $row['brand']);
                $note = mysqli_real_escape_string($conn, $row['note']);
                $srv = mysqli_real_escape_string($conn, $row['server']);
                $cat = mysqli_real_escape_string($conn, $row['category']);
                $values[] = "('sosmed','$ext','','$name','$brand','$brand','',"
                    . (float)$row['price_modal'] . ',' . (float)$row['price_buyer'] . ',' . (float)$row['price_reseller'] . ','
                    . "0,1,'$note'," . (int)$row['min'] . ',' . (int)$row['max'] . ",'$srv','$cat')";
            }
            $sql = "INSERT INTO arbakti_products
                    (source, ext_id, variant, name, category, brand, image, price_modal, price_buyer, price_reseller,
                     stock, status, note, min_qty, max_qty, sosmed_server, sosmed_category)
                    VALUES " . implode(',', $values) . "
                    ON DUPLICATE KEY UPDATE name=VALUES(name), category=VALUES(category), brand=VALUES(brand),
                     price_modal=VALUES(price_modal), price_buyer=VALUES(price_buyer), price_reseller=VALUES(price_reseller),
                     status=VALUES(status), note=VALUES(note), min_qty=VALUES(min_qty), max_qty=VALUES(max_qty),
                     sosmed_server=VALUES(sosmed_server), sosmed_category=VALUES(sosmed_category)";

            mysqli_begin_transaction($conn);
            try {
                if (!mysqli_query($conn, $sql)) {
                    throw new RuntimeException(mysqli_error($conn));
                }
                mysqli_commit($conn);
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                arb_sync_log('sosmed', $allowed, $ins, $upd, false, 'Gagal menulis batch: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Gagal menulis batch: ' . $e->getMessage(), 'total' => $allowed, 'inserted' => $ins, 'updated' => $upd];
            }
            foreach ($chunk as $row) {
                if (isset($existing[$row['ext_id']])) $upd++;
                else { $ins++; $existing[$row['ext_id']] = true; }
            }
        }

        try {
            $purged = arb_sosmed_purge_extra();
        } catch (Throwable $e) {
            $purged = 0;
        }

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
        $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$productId AND source='sosmed' AND status=1 LIMIT 1");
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
