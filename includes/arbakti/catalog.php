<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: katalog, blokir merek, harga jual
 * ====================================================================
 */

// ============================================================
// PRODUK
// ============================================================
if (!function_exists('arb_rows_from')) {
    /**
     * Ambil daftar baris dari balasan JSON apa pun bentuk pembungkusnya.
     * Menerima {data:[...]}, {data:{data:[...]}}, {products:[...]}, atau larik langsung.
     * Mendukung wrapper hingga 5 level dan array asosiatif berisi objek layanan.
     */
    function arb_rows_from($data, array $keys = ['data', 'services', 'products', 'items', 'result', 'payload', 'list', 'response']) {
        $node = $data;
        $list = null;
        for ($depth = 0; $depth < 5; $depth++) {
            if (!is_array($node)) return [];
            if (isset($node[0]) && is_array($node[0])) { $list = $node; break; }
            $next = null;
            foreach ($keys as $k) {
                if (isset($node[$k]) && is_array($node[$k])) { $next = $node[$k]; break; }
            }
            if ($next === null) break;
            $node = $next;
        }
        if (!is_array($list)) {
            // kunci berupa peta id => ambil nilainya
            if (is_array($node) && !empty($node)) {
                $allArrays = true;
                foreach ($node as $v) { if (!is_array($v)) { $allArrays = false; break; } }
                if ($allArrays) $list = array_values($node);
            }
        }
        if (!is_array($list)) return [];

        $flat = [];
        foreach ($list as $row) {
            if (!is_array($row)) continue;
            if (isset($row['products']) && is_array($row['products']) && isset($row['products'][0])) {
                foreach ($row['products'] as $sub) {
                    if (!is_array($sub)) continue;
                    foreach (['brand', 'category', 'image'] as $carry) {
                        if (!isset($sub[$carry]) && isset($row[$carry])) $sub[$carry] = $row[$carry];
                    }
                    $flat[] = $sub;
                }
                continue;
            }
            $flat[] = $row;
        }
        return $flat;
    }
}

if (!function_exists('arb_shape_hint')) {
    /** Ringkasan bentuk balasan supaya admin tahu kenapa nol baris. */
    function arb_shape_hint($data) {
        if (!is_array($data)) return is_scalar($data) ? substr((string)$data, 0, 120) : 'kosong';
        $keys = array_slice(array_keys($data), 0, 6);
        $hint = json_encode($keys, JSON_UNESCAPED_SLASHES);
        $first = reset($data);
        if (is_array($first)) {
            $hint .= ' → ' . json_encode(array_slice(array_keys($first), 0, 6), JSON_UNESCAPED_SLASHES);
        } elseif (is_scalar($first)) {
            $hint .= ' → ' . substr((string)$first, 0, 80);
        }
        return substr($hint, 0, 220);
    }
}

if (!function_exists('arb_sync_products')) {
    /**
     * Tarik katalog dari Arbakti lalu simpan ke arbakti_products.
     * Sumber: topup, otp, sosmed (opsional lewat $sources).
     */
    function arb_sync_products(array $sources = ['topup', 'sosmed']) {
        global $conn;
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        @ignore_user_abort(true);

        arb_cfg();
        $result = [];
        if (!$conn) {
            foreach ($sources as $src) {
                $result[$src] = ['ok' => false, 'error' => 'Database tidak siap.', 'total' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0];
            }
            return $result;
        }

        foreach ($sources as $source) {
            $message = '';
            $prepared = [];
            $skipped = 0;

            // Ambil override manual yang ada dalam 1 query agar tidak N+1
            $srcEsc = mysqli_real_escape_string($conn, $source);
            $existing = [];
            $qEx = mysqli_query($conn, "SELECT ext_id, variant, price_manual_reseller, price_manual_buyer FROM arbakti_products WHERE source='$srcEsc'");
            if ($qEx) {
                while ($er = mysqli_fetch_assoc($qEx)) {
                    $k = (string)$er['ext_id'] . "\0" . (string)$er['variant'];
                    $existing[$k] = [
                        'reseller' => $er['price_manual_reseller'] !== null ? (float)$er['price_manual_reseller'] : null,
                        'buyer' => $er['price_manual_buyer'] !== null ? (float)$er['price_manual_buyer'] : null,
                    ];
                }
            }

            if ($source === 'topup') {
                $r = arb_get('/api/v1/products');
                $list = $r['ok'] ? arb_rows_from($r['data'], ['data', 'products', 'items', 'result']) : [];
                if (!$list) {
                    // Sebagian instalasi Arbakti memakai endpoint topup khusus.
                    $rTopup = arb_get('/api/v1/topup/products');
                    $listTopup = $rTopup['ok'] ? arb_rows_from($rTopup['data'], ['data', 'products', 'items', 'result']) : [];
                    if ($listTopup) { $r = $rTopup; $list = $listTopup; }
                }
                if ($list) {
                    foreach ($list as $p) {
                        if (!is_array($p)) continue;
                        $extId = mb_substr((string)($p['sku'] ?? $p['id'] ?? ''), 0, 96);
                        if ($extId === '') continue;
                        $name = mb_substr((string)($p['product_name'] ?? $p['name'] ?? ''), 0, 190);
                        $brand = mb_substr((string)($p['brand'] ?? ''), 0, 96);
                        if (arb_brand_blocked($brand, $name) !== '' || !arb_brand_allowed($brand, $name)) {
                            $skipped++;
                            continue;
                        }
                        $modal = (float)($p['price'] ?? $p['price_seller'] ?? 0);
                        $k = $extId . "\0";
                        $over = $existing[$k] ?? ['reseller' => null, 'buyer' => null];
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
                        $prepared[$k] = [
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
                            'note' => mb_substr((string)($p['desc'] ?? $p['description'] ?? ''), 0, 255),
                            'min_qty' => 1,
                            'max_qty' => 0,
                            'sosmed_server' => '',
                            'sosmed_category' => '',
                        ];
                    }
                } elseif ($r['ok']) {
                    $message = 'Balasan Arbakti tidak dikenali. Kunci teratas: ' . arb_shape_hint($r['data']);
                } else {
                    $message = $r['error'];
                }
            } elseif ($source === 'sosmed') {
                $res = function_exists('arb_sosmed_services') ? arb_sosmed_services(true) : ['ok' => false, 'error' => 'Modul sosmed belum dimuat.', 'items' => []];
                if (!empty($res['ok']) && !empty($res['items'])) {
                    foreach ($res['items'] as $item) {
                        $platform = arb_sosmed_allowed($item['platform'] ?? '');
                        if ($platform === '') {
                            $skipped++;
                            continue;
                        }
                        $extId = mb_substr((string)$item['id'], 0, 96);
                        if ($extId === '') continue;
                        $bits = [];
                        if (($item['min'] ?? 0) > 0) $bits[] = 'min ' . (int)$item['min'];
                        if (($item['max'] ?? 0) > 0 && (int)$item['max'] <= 100000000) $bits[] = 'maks ' . (int)$item['max'];
                        if (!empty($item['refill'])) $bits[] = 'garansi refill';
                        if (($item['note'] ?? '') !== '') $bits[] = $item['note'];

                        $modal = (float)($item['price'] ?? 0);
                        $k = $extId . "\0";
                        $over = $existing[$k] ?? ['reseller' => null, 'buyer' => null];
                        if ($over['reseller'] !== null && $over['reseller'] < $modal) $over['reseller'] = null;
                        if ($over['buyer'] !== null && $over['buyer'] < $modal) $over['buyer'] = null;

                        $prices = ark_arbakti_prices('sosmed', $platform, $modal, $over);
                        $buyer = round((float)$prices['buyer']);
                        $reseller = round((float)$prices['reseller']);
                        if ($reseller < $modal) $reseller = ceil($modal * 1.05);
                        if ($buyer < $modal) $buyer = ceil($modal * 1.10);
                        if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);

                        $prepared[$k] = [
                            'ext_id' => $extId,
                            'variant' => '',
                            'name' => mb_substr((string)($item['name'] ?? ''), 0, 190),
                            'category' => $platform,
                            'brand' => $platform,
                            'image' => '',
                            'price_modal' => $modal,
                            'price_buyer' => $buyer,
                            'price_reseller' => $reseller,
                            'stock' => 0,
                            'status' => 1,
                            'note' => mb_substr(implode(' · ', $bits), 0, 255),
                            'min_qty' => max(1, (int)($item['min'] ?? 1)),
                            'max_qty' => function_exists('arb_sosmed_max') ? arb_sosmed_max($item['max'] ?? 0) : max(0, (int)($item['max'] ?? 0)),
                            'sosmed_server' => mb_substr((string)($item['server'] ?? 'Utama'), 0, 64),
                            'sosmed_category' => mb_substr((string)($item['category'] ?? 'Lainnya'), 0, 64),
                        ];
                    }
                    if (empty($prepared) && $message === '') {
                        $message = 'Tidak ada layanan sosmed yang cocok dengan daftar platform.';
                    }
                } else {
                    $message = (string)($res['error'] ?? 'Layanan sosmed tidak terbaca.');
                }
            } else {
                $message = 'Sumber ' . $source . ' belum diaktifkan.';
            }

            $ins = 0;
            $upd = 0;
            $total = count($prepared);
            if ($message === '' && $total > 0) {
                foreach (array_chunk(array_values($prepared), 500) as $chunk) {
                    $values = [];
                    foreach ($chunk as $row) {
                        $ext = mysqli_real_escape_string($conn, $row['ext_id']);
                        $var = mysqli_real_escape_string($conn, $row['variant']);
                        $name = mysqli_real_escape_string($conn, $row['name']);
                        $cat = mysqli_real_escape_string($conn, $row['category']);
                        $brand = mysqli_real_escape_string($conn, $row['brand']);
                        $img = mysqli_real_escape_string($conn, $row['image']);
                        $note = mysqli_real_escape_string($conn, $row['note']);
                        $srv = mysqli_real_escape_string($conn, $row['sosmed_server']);
                        $scat = mysqli_real_escape_string($conn, $row['sosmed_category']);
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
                        if (!mysqli_query($conn, $sql)) {
                            throw new RuntimeException(mysqli_error($conn));
                        }
                        mysqli_commit($conn);
                    } catch (Throwable $e) {
                        mysqli_rollback($conn);
                        $message = 'Gagal menulis batch: ' . $e->getMessage();
                        break;
                    }
                    foreach ($chunk as $row) {
                        $k = $row['ext_id'] . "\0" . $row['variant'];
                        if (isset($existing[$k])) {
                            $upd++;
                        } else {
                            $ins++;
                            $existing[$k] = ['reseller' => null, 'buyer' => null];
                        }
                    }
                }
            }

            $ok = $message === '';
            if ($ok && $skipped > 0) $message = 'Sinkron selesai, ' . $skipped . ' produk diblokir dilewati.';
            if ($source === 'topup' && $ok) {
                $purged = arb_purge_blocked();
                $purged += arb_purge_disallowed();
                if ($purged > 0) {
                    $message = trim($message . ' ' . $purged . ' produk lama dibersihkan.');
                }
            } elseif ($source === 'sosmed' && $ok && function_exists('arb_sosmed_purge_extra')) {
                try {
                    $purged = arb_sosmed_purge_extra();
                    if ($purged > 0) {
                        $message = trim($message . ' ' . $purged . ' layanan di luar daftar dibersihkan.');
                    }
                } catch (Throwable $e) {}
            }
            arb_sync_log($source, $total, $ins, $upd, $ok, $ok ? ($message !== '' ? $message : 'Sinkron selesai') : $message);
            $result[$source] = ['ok' => $ok, 'error' => $ok && $skipped > 0 ? $message : ($ok ? '' : $message), 'total' => $total, 'inserted' => $ins, 'updated' => $upd, 'skipped' => $skipped];
        }

        if (!empty($result)) arb_sync_price_overrides();
        return $result;
    }
}

if (!function_exists('arb_sync_if_stale')) {
    /**
     * Auto-sync on-demand saat halaman katalog dibuka jika sinkronisasi terakhir
     * sudah lewat $maxAgeSec detik dan tidak sedang terkunci proses sync lain.
     */
    function arb_sync_if_stale($maxAgeSec = 600) {
        global $conn;
        if (!$conn || !arb_ready()) return;
        $maxAgeSec = max(60, (int)$maxAgeSec);
        $sources = ['topup', 'sosmed'];
        $last = [];
        $q = @mysqli_query($conn, "SELECT source, MAX(created_at) AS last_sync FROM arbakti_syncs WHERE ok=1 AND source IN ('topup','sosmed') GROUP BY source");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $last[(string)$r['source']] = (string)$r['last_sync'];
            }
        }
        $now = time();
        $stale = [];
        foreach ($sources as $src) {
            if (empty($last[$src]) || ($now - strtotime($last[$src])) >= $maxAgeSec) {
                $stale[] = $src;
            }
        }
        if (empty($stale)) return;

        $lockQ = @mysqli_query($conn, "SELECT GET_LOCK('arkprem_arbakti_sync', 0) AS got");
        $got = $lockQ ? (int)(mysqli_fetch_assoc($lockQ)['got'] ?? 0) : 0;
        if ($got !== 1) return;

        try {
            $last2 = [];
            $q2 = @mysqli_query($conn, "SELECT source, MAX(created_at) AS last_sync FROM arbakti_syncs WHERE ok=1 AND source IN ('topup','sosmed') GROUP BY source");
            if ($q2) {
                while ($r = mysqli_fetch_assoc($q2)) {
                    $last2[(string)$r['source']] = (string)$r['last_sync'];
                }
            }
            $now2 = time();
            $stale2 = [];
            foreach ($stale as $src) {
                if (empty($last2[$src]) || ($now2 - strtotime($last2[$src])) >= $maxAgeSec) {
                    $stale2[] = $src;
                }
            }
            if (!empty($stale2)) {
                @set_time_limit(120);
                arb_sync_products($stale2);
            }
        } finally {
            @mysqli_query($conn, "SELECT RELEASE_LOCK('arkprem_arbakti_sync')");
        }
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
        $over = ['reseller' => null, 'buyer' => null];
        $ovq = mysqli_query($conn, "SELECT price_manual_reseller, price_manual_buyer FROM arbakti_products
                                    WHERE source='$src' AND ext_id='$ext' AND variant='$var' LIMIT 1");
        if ($ovq && ($ovr = mysqli_fetch_assoc($ovq))) {
            $over['reseller'] = $ovr['price_manual_reseller'] !== null ? (float)$ovr['price_manual_reseller'] : null;
            $over['buyer'] = $ovr['price_manual_buyer'] !== null ? (float)$ovr['price_manual_buyer'] : null;
        }
        $prices = ark_arbakti_prices($source, (string)($row['brand'] ?? ''), $modal, $over);
        $buyer = round((float)$prices['buyer']);
        $reseller = round((float)$prices['reseller']);

        // Final safeguard: harga jual tidak boleh di bawah modal
        if ($reseller < $modal) $reseller = ceil($modal * 1.05);
        if ($buyer < $modal) $buyer = ceil($modal * 1.10);
        if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
        $stock = (int)($row['stock'] ?? 0);
        $status = !empty($row['status']) ? 1 : 0;
        $note = mysqli_real_escape_string($conn, mb_substr((string)($row['note'] ?? ''), 0, 255));
        $min = max(1, (int)($row['min'] ?? 1));
        $max = max(0, (int)($row['max'] ?? 0));

        $exists = mysqli_query($conn, "SELECT id FROM arbakti_products WHERE source='$src' AND ext_id='$ext' AND variant='$var' LIMIT 1");
        $has = $exists && mysqli_num_rows($exists) > 0;

        if ($has) {
            $id = (int)mysqli_fetch_assoc($exists)['id'];
            mysqli_query($conn, "UPDATE arbakti_products SET name='$name', category='$cat', brand='$brand', image='$img',
                                 price_modal=$modal, price_buyer=$buyer, price_reseller=$reseller, stock=$stock,
                                 status=$status, note='$note', min_qty=$min, max_qty=$max WHERE id=$id LIMIT 1");
            return 'update';
        }

        mysqli_query($conn, "INSERT INTO arbakti_products (source, ext_id, variant, name, category, brand, image,
                             price_modal, price_buyer, price_reseller, stock, status, note, min_qty, max_qty)
                             VALUES ('$src','$ext','$var','$name','$cat','$brand','$img',$modal,$buyer,$reseller,$stock,$status,'$note',$min,$max)
                             ON DUPLICATE KEY UPDATE name=VALUES(name), price_modal=VALUES(price_modal),
                             price_buyer=VALUES(price_buyer), price_reseller=VALUES(price_reseller),
                             stock=VALUES(stock), status=VALUES(status), note=VALUES(note),
                             min_qty=VALUES(min_qty), max_qty=VALUES(max_qty)");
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
// BLOKIR MEREK
// ============================================================
if (!function_exists('arb_default_block_brands')) {
    /**
     * Merek yang tidak dijual di ArkPrem. Arbakti tetap mengirimnya saat
     * sinkron, tapi baris ini dibuang sebelum masuk katalog toko.
     */
    function arb_default_block_brands() {
        return [
            'ALFAMART VOUCHER', 'AXIS', 'BPJS KESEHATAN', 'BY.U', 'BPJS KETENAGAKERJAAN',
            'DANA', 'DIGI', 'eSIM', 'E-MONEY', 'GAS NEGARA', 'GO PAY', 'GOOGLE PLAY INDONESIA',
            'INDOMARET', 'INDOSAT', 'LifeAfter Credits', 'M1', 'OVO', 'PDAM', 'PLN PASCABAYAR',
            'PLN', 'SHOPEE PAY', 'SMARTFREN', 'SPOTIFY', 'STARHUB', 'TELKOMSEL', 'Tokopedia',
            'Touch N Go', 'TV PASCABAYAR', 'TRI', 'Transvision', 'Unipin Voucher', 'Vidio',
            'Viu', 'WeTV', 'XL',
        ];
    }
}

if (!function_exists('arb_brand_norm')) {
    function arb_brand_norm($brand) {
        $b = strtoupper(trim((string)$brand));
        $b = preg_replace('/[^A-Z0-9]+/', ' ', $b);
        $b = trim((string)preg_replace('/\s+/', ' ', $b));
        if (strpos($b, 'TOP UP ') === 0) $b = trim(substr($b, 7));
        return $b;
    }
}

if (!function_exists('arb_block_brands')) {
    /** Daftar merek terblokir, sudah dinormalisasi. */
    function arb_block_brands() {
        $raw = (string)ark_setting('arbakti_block_brands', '');
        $list = [];
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $list = $json;
            } else {
                $list = preg_split('/[\r\n,;]+/', $raw) ?: [];
            }
        }
        if (empty($list)) $list = arb_default_block_brands();
        $out = [];
        foreach ($list as $item) {
            $n = arb_brand_norm($item);
            if ($n !== '') $out[$n] = true;
        }
        return array_keys($out);
    }
}

if (!function_exists('arb_brand_blocked')) {
    /**
     * @return string nama merek yang memblokir, atau '' kalau lolos.
     */
    function arb_brand_blocked($brand, $name = '') {
        $b = arb_brand_norm($brand);
        if ($b === '') $b = arb_brand_norm($name);
        if ($b === '') return '';
        foreach (arb_block_brands() as $blocked) {
            if ($b === $blocked) return $blocked;
            if (strpos($b, $blocked . ' ') === 0) return $blocked;
        }
        return '';
    }
}

if (!function_exists('arb_purge_blocked')) {
    /**
     * Buang produk top up yang mereknya terblokir, termasuk sisa sinkron lama.
     * @return int jumlah baris yang dihapus
     */
    function arb_purge_blocked() {
        global $conn;
        if (!$conn) return 0;
        $blocked = [];
        foreach (arb_block_brands() as $b) $blocked[$b] = true;
        if (empty($blocked)) return 0;

        $ids = [];
        $q = mysqli_query($conn, "SELECT id, brand, name FROM arbakti_products WHERE source='topup'");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                if (arb_brand_blocked($r['brand'], $r['name']) !== '') $ids[] = (int)$r['id'];
            }
        }
        if (empty($ids)) return 0;
        $chunks = array_chunk($ids, 500);
        $deleted = 0;
        foreach ($chunks as $chunk) {
            $list = implode(',', $chunk);
            if (mysqli_query($conn, "DELETE FROM arbakti_products WHERE id IN ($list)")) {
                $deleted += count($chunk);
            }
        }
        return $deleted;
    }
}

// ============================================================
// MEREK YANG DIJUAL
// ============================================================
if (!function_exists('arb_default_allow_brands')) {
    /** Game yang memang dijual Arbakti dan dipakai di toko ini. */
    function arb_default_allow_brands() {
        return [
            'MOBILE LEGENDS', 'FREE FIRE', 'MAGIC CHESS', 'PUBG MOBILE', 'Genshin Impact',
            'Call of Duty MOBILE', 'Blood Strike', 'Zepeto', 'Zenless Zone Zero', 'Super Sus',
            'Growtopia', 'Wuthering Waves', 'Honor of Kings', 'Sausage Man', 'Valorant',
            'Tom and Jerry : Chase', 'Aniimo', 'HAGO', 'Honkai Star Rail', 'Where Winds Meet',
            'Metal Slug Awakening', 'Arena Breakout',
        ];
    }
}

if (!function_exists('arb_allow_brands')) {
    /** Daftar merek yang boleh masuk katalog, sudah dinormalisasi. */
    function arb_allow_brands() {
        $raw = (string)ark_setting('arbakti_allow_brands', '');
        $list = [];
        if ($raw !== '') {
            $json = json_decode($raw, true);
            $list = is_array($json) ? $json : (preg_split('/[\r\n,;]+/', $raw) ?: []);
        }
        if (empty($list)) $list = arb_default_allow_brands();
        $out = [];
        foreach ($list as $item) {
            $n = arb_brand_norm($item);
            if ($n !== '') $out[$n] = true;
        }
        return array_keys($out);
    }
}

if (!function_exists('arb_brand_allowed')) {
    /** Daftar kosong berarti semua merek boleh. */
    function arb_brand_allowed($brand, $name = '') {
        $allow = arb_allow_brands();
        if (empty($allow)) return true;
        $b = arb_brand_norm($brand);
        if ($b === '') $b = arb_brand_norm($name);
        if ($b === '') return false;
        foreach ($allow as $a) {
            if ($b === $a) return true;
        }
        return false;
    }
}

if (!function_exists('arb_purge_disallowed')) {
    /** Buang produk top up yang mereknya tidak ada di daftar jual. */
    function arb_purge_disallowed() {
        global $conn;
        if (!$conn) return 0;
        if (empty(arb_allow_brands())) return 0;
        $ids = [];
        $q = mysqli_query($conn, "SELECT id, brand, name FROM arbakti_products WHERE source='topup'");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                if (!arb_brand_allowed($r['brand'], $r['name'])) $ids[] = (int)$r['id'];
            }
        }
        if (empty($ids)) return 0;
        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $list = implode(',', $chunk);
            if (mysqli_query($conn, "DELETE FROM arbakti_products WHERE id IN ($list)")) $deleted += count($chunk);
        }
        return $deleted;
    }
}

// ============================================================
// GAMBAR GAME
// ============================================================
if (!function_exists('arb_game_cover_map')) {
    /** Merek katalog ke nama berkas gambar di assets/games. */
    function arb_game_cover_map() {
        return [
            'MOBILE LEGENDS' => 'mobile-legends',
            'FREE FIRE' => 'free-fire',
            'MAGIC CHESS' => 'magic-chess',
            'PUBG MOBILE' => 'pubg-mobile',
            'GENSHIN IMPACT' => 'genshin-impact',
            'CALL OF DUTY MOBILE' => 'call-of-duty-mobile',
            'BLOOD STRIKE' => 'blood-strike',
            'ZEPETO' => 'zepeto',
            'ZENLESS ZONE ZERO' => 'zenless-zone-zero',
            'SUPER SUS' => 'super-sus',
            'GROWTOPIA' => 'growtopia',
            'WUTHERING WAVES' => 'wuthering-waves',
            'HONOR OF KINGS' => 'honor-of-kings',
            'SAUSAGE MAN' => 'sausage-man',
            'VALORANT' => 'valorant',
            'TOM AND JERRY CHASE' => 'tom-and-jerry-chase',
            'ANIIMO' => 'aniimo',
            'HAGO' => 'hago',
            'HONKAI STAR RAIL' => 'honkai-star-rail',
            'WHERE WINDS MEET' => 'where-winds-meet',
            'METAL SLUG AWAKENING' => 'metal-slug-awakening',
            'ARENA BREAKOUT' => 'arena-breakout',
        ];
    }
}

if (!function_exists('arb_game_cover')) {
    /** Path gambar game relatif ke root web, atau '' kalau tidak ada. */
    function arb_game_cover($brand) {
        $key = arb_brand_norm($brand);
        $map = arb_game_cover_map();
        $slug = $map[$key] ?? '';
        if ($slug === '') return '';
        $rel = 'assets/games/' . $slug . '.webp';
        return is_file(ARB_ROOT . '/' . $rel) ? $rel : '';
    }
}

if (!function_exists('arb_sync_log')) {
    function arb_sync_log($source, $total, $inserted, $updated, $ok, $message = '') {
        global $conn;
        if (!$conn) return;
        $src = mysqli_real_escape_string($conn, (string)$source);
        $msg = mysqli_real_escape_string($conn, mb_substr((string)$message, 0, 255));
        mysqli_query($conn, "INSERT INTO arbakti_syncs (source, total, inserted, updated, ok, message)
                             VALUES ('$src', " . (int)$total . ", " . (int)$inserted . ", " . (int)$updated . ", "
            . ($ok ? 1 : 0) . ", '$msg')");
    }
}

if (!function_exists('arb_sync_prepare')) {
    function arb_sync_prepare() {
        global $conn;
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');
        arb_cfg();

        if (!$conn) {
            return ['ok' => false, 'error' => 'Database tidak siap.'];
        }

        $startTime = microtime(true);

        $existing = [];
        $q = mysqli_query($conn, "SELECT ext_id, variant, price_manual_reseller, price_manual_buyer, source FROM arbakti_products");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $k = (string)$r['source'] . "\0" . (string)$r['ext_id'] . "\0" . (string)$r['variant'];
                $existing[$k] = [
                    'reseller' => $r['price_manual_reseller'] !== null ? (float)$r['price_manual_reseller'] : null,
                    'buyer' => $r['price_manual_buyer'] !== null ? (float)$r['price_manual_buyer'] : null,
                ];
            }
        }

        $allItems = [];
        $topupCount = 0;
        $sosmedCount = 0;
        $skippedTopup = 0;
        $skippedSosmed = 0;
        $rawTopup = 0;
        $rawSosmed = 0;
        $errors = [];

        $apiStartTopup = microtime(true);
        $rTopup = arb_get('/api/v1/products');
        $listTopup = $rTopup['ok'] ? arb_rows_from($rTopup['data'], ['data', 'products', 'items', 'result', 'payload', 'list', 'response']) : [];
        if (!$listTopup) {
            $rTopup2 = arb_get('/api/v1/topup/products');
            $listTopup2 = $rTopup2['ok'] ? arb_rows_from($rTopup2['data'], ['data', 'products', 'items', 'result', 'payload', 'list', 'response']) : [];
            if ($listTopup2) { $rTopup = $rTopup2; $listTopup = $listTopup2; }
        }
        $apiTimeTopup = round(microtime(true) - $apiStartTopup, 2);

        if ($listTopup) {
            $rawTopup = count($listTopup);
            foreach ($listTopup as $p) {
                if (!is_array($p)) continue;
                $extId = mb_substr((string)($p['sku'] ?? $p['id'] ?? ''), 0, 96);
                if ($extId === '') continue;
                $name = mb_substr((string)($p['product_name'] ?? $p['name'] ?? ''), 0, 190);
                $brand = mb_substr((string)($p['brand'] ?? ''), 0, 96);
                if (arb_brand_blocked($brand, $name) !== '' || !arb_brand_allowed($brand, $name)) {
                    $skippedTopup++;
                    continue;
                }
                $modal = (float)($p['price'] ?? $p['price_seller'] ?? 0);
                $k = 'topup' . "\0" . $extId . "\0";
                $over = $existing[$k] ?? ['reseller' => null, 'buyer' => null];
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
                $allItems[] = [
                    'source' => 'topup',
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
                    'note' => mb_substr((string)($p['desc'] ?? $p['description'] ?? ''), 0, 255),
                    'min_qty' => 1,
                    'max_qty' => 0,
                    'sosmed_server' => '',
                    'sosmed_category' => '',
                ];
                $topupCount++;
            }
        } elseif ($rTopup['ok']) {
            $errors[] = 'Top Up: struktur tidak dikenali - ' . arb_shape_hint($rTopup['data']);
        } else {
            $errors[] = 'Top Up: ' . $rTopup['error'];
        }

        $apiStartSosmed = microtime(true);
        $resSosmed = function_exists('arb_sosmed_services') ? arb_sosmed_services(true) : ['ok' => false, 'error' => 'Modul sosmed belum dimuat.', 'items' => []];
        $apiTimeSosmed = round(microtime(true) - $apiStartSosmed, 2);

        if (!empty($resSosmed['ok']) && !empty($resSosmed['items'])) {
            $rawSosmed = count($resSosmed['items']);
            foreach ($resSosmed['items'] as $item) {
                $platform = arb_sosmed_allowed($item['platform'] ?? '');
                if ($platform === '') {
                    $skippedSosmed++;
                    continue;
                }
                $extId = mb_substr((string)$item['id'], 0, 96);
                if ($extId === '') continue;
                $bits = [];
                if (($item['min'] ?? 0) > 0) $bits[] = 'min ' . (int)$item['min'];
                if (($item['max'] ?? 0) > 0 && (int)$item['max'] <= 100000000) $bits[] = 'maks ' . (int)$item['max'];
                if (!empty($item['refill'])) $bits[] = 'garansi refill';
                if (($item['note'] ?? '') !== '') $bits[] = $item['note'];
                $modal = (float)($item['price'] ?? 0);
                $k = 'sosmed' . "\0" . $extId . "\0";
                $over = $existing[$k] ?? ['reseller' => null, 'buyer' => null];
                if ($over['reseller'] !== null && $over['reseller'] < $modal) $over['reseller'] = null;
                if ($over['buyer'] !== null && $over['buyer'] < $modal) $over['buyer'] = null;
                $prices = ark_arbakti_prices('sosmed', $platform, $modal, $over);
                $buyer = round((float)$prices['buyer']);
                $reseller = round((float)$prices['reseller']);
                if ($reseller < $modal) $reseller = ceil($modal * 1.05);
                if ($buyer < $modal) $buyer = ceil($modal * 1.10);
                if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
                $allItems[] = [
                    'source' => 'sosmed',
                    'ext_id' => $extId,
                    'variant' => '',
                    'name' => mb_substr((string)($item['name'] ?? ''), 0, 190),
                    'category' => $platform,
                    'brand' => $platform,
                    'image' => '',
                    'price_modal' => $modal,
                    'price_buyer' => $buyer,
                    'price_reseller' => $reseller,
                    'stock' => 0,
                    'status' => 1,
                    'note' => mb_substr(implode(' · ', $bits), 0, 255),
                    'min_qty' => max(1, (int)($item['min'] ?? 1)),
                    'max_qty' => function_exists('arb_sosmed_max') ? arb_sosmed_max($item['max'] ?? 0) : max(0, (int)($item['max'] ?? 0)),
                    'sosmed_server' => mb_substr((string)($item['server'] ?? 'Utama'), 0, 64),
                    'sosmed_category' => mb_substr((string)($item['category'] ?? 'Lainnya'), 0, 64),
                ];
                $sosmedCount++;
            }
        } else {
            $errors[] = 'Sosmed: ' . (string)($resSosmed['error'] ?? 'balasan tidak dikenal');
        }

        if (empty($allItems)) {
            return ['ok' => false, 'error' => implode('; ', $errors)];
        }

        $queueFile = ARB_ROOT . '/storage/arbakti_sync_queue.json';
        $written = @file_put_contents($queueFile, json_encode($allItems, JSON_UNESCAPED_UNICODE));
        if ($written === false) {
            return ['ok' => false, 'error' => 'Gagal menyimpan antrian ke storage/arbakti_sync_queue.json'];
        }

        $batchSize = 2000;
        $totalBatches = (int)ceil(count($allItems) / $batchSize);
        $prepareTime = round(microtime(true) - $startTime, 2);

        return [
            'ok' => true,
            'total' => count($allItems),
            'topup' => $topupCount,
            'sosmed' => $sosmedCount,
            'raw_topup' => $rawTopup,
            'raw_sosmed' => $rawSosmed,
            'skipped_topup' => $skippedTopup,
            'skipped_sosmed' => $skippedSosmed,
            'batches' => $totalBatches,
            'batch_size' => $batchSize,
            'errors' => $errors,
            'api_time_topup' => $apiTimeTopup,
            'api_time_sosmed' => $apiTimeSosmed,
            'prepare_time' => $prepareTime,
        ];
    }
}

if (!function_exists('arb_sync_batch')) {
    function arb_sync_batch($batchIndex) {
        global $conn;
        @set_time_limit(60);
        @ini_set('memory_limit', '256M');

        if (!$conn) {
            return ['ok' => false, 'error' => 'Database tidak siap.'];
        }

        $queueFile = ARB_ROOT . '/storage/arbakti_sync_queue.json';
        if (!is_file($queueFile)) {
            return ['ok' => false, 'error' => 'File antrian tidak ditemukan. Jalankan prepare terlebih dahulu.'];
        }

        $allItems = json_decode(file_get_contents($queueFile), true);
        if (!is_array($allItems)) {
            return ['ok' => false, 'error' => 'File antrian tidak valid.'];
        }

        $batchSize = 2000;
        $offset = $batchIndex * $batchSize;
        $chunk = array_slice($allItems, $offset, $batchSize);

        if (empty($chunk)) {
            return ['ok' => false, 'error' => 'Batch kosong.'];
        }

        $existing = [];
        $q = mysqli_query($conn, "SELECT ext_id, variant, source FROM arbakti_products");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $k = (string)$r['source'] . "\0" . (string)$r['ext_id'] . "\0" . (string)$r['variant'];
                $existing[$k] = true;
            }
        }

        $values = [];
        foreach ($chunk as $row) {
            $src = mysqli_real_escape_string($conn, $row['source']);
            $ext = mysqli_real_escape_string($conn, $row['ext_id']);
            $var = mysqli_real_escape_string($conn, $row['variant']);
            $name = mysqli_real_escape_string($conn, $row['name']);
            $cat = mysqli_real_escape_string($conn, $row['category']);
            $brand = mysqli_real_escape_string($conn, $row['brand']);
            $img = mysqli_real_escape_string($conn, $row['image']);
            $note = mysqli_real_escape_string($conn, $row['note']);
            $srv = mysqli_real_escape_string($conn, $row['sosmed_server']);
            $scat = mysqli_real_escape_string($conn, $row['sosmed_category']);
            $values[] = "('$src','$ext','$var','$name','$cat','$brand','$img',"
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
            if (!mysqli_query($conn, $sql)) {
                throw new RuntimeException(mysqli_error($conn));
            }
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ['ok' => false, 'error' => 'Gagal menulis batch: ' . $e->getMessage()];
        }

        $ins = 0;
        $upd = 0;
        foreach ($chunk as $row) {
            $k = $row['source'] . "\0" . $row['ext_id'] . "\0" . $row['variant'];
            if (isset($existing[$k])) {
                $upd++;
            } else {
                $ins++;
                $existing[$k] = true;
            }
        }

        $isLast = ($offset + $batchSize) >= count($allItems);
        $overridesCleaned = 0;
        $purged = 0;

        if ($isLast) {
            @unlink($queueFile);

            mysqli_query($conn, "UPDATE arbakti_products
                                SET price_manual_reseller = NULL, price_manual_buyer = NULL
                                WHERE price_manual_reseller < price_modal OR price_manual_buyer < price_modal");
            $overridesCleaned = mysqli_affected_rows($conn);

            $topupPurged = function_exists('arb_purge_blocked') ? arb_purge_blocked() : 0;
            $topupPurged += function_exists('arb_purge_disallowed') ? arb_purge_disallowed() : 0;
            $sosmedPurged = function_exists('arb_sosmed_purge_extra') ? arb_sosmed_purge_extra() : 0;
            $purged = $topupPurged + $sosmedPurged;

            arb_sync_log('combined', count($allItems), $ins, $upd, true, 'Sinkronisasi bertahap selesai');
        }

        return [
            'ok' => true,
            'inserted' => $ins,
            'updated' => $upd,
            'is_last' => $isLast,
            'overrides_cleaned' => $overridesCleaned,
            'purged' => $purged,
        ];
    }
}