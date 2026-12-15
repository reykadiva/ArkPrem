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
     */
    function arb_rows_from($data, array $keys = ['data', 'products', 'items', 'result']) {
        $node = $data;
        $list = null;
        for ($depth = 0; $depth < 3; $depth++) {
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
    function arb_sync_products(array $sources = ['topup']) {
        $c = arb_cfg();
        $result = [];

        foreach ($sources as $source) {
            $rows = [];
            $message = '';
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
                        $rows[] = [
                            'ext_id' => (string)($p['sku'] ?? $p['id'] ?? ''),
                            'variant' => '',
                            'name' => (string)($p['product_name'] ?? $p['name'] ?? ''),
                            'category' => (string)($p['category'] ?? ($p['sub_category'] ?? ($p['type'] ?? ($p['product_type'] ?? '')))),
                            'brand' => (string)($p['brand'] ?? ''),
                            'image' => '',
                            'price' => (float)($p['price'] ?? $p['price_seller'] ?? 0),
                            'stock' => 0,
                            'status' => (!isset($p['seller_product_status']) || !empty($p['seller_product_status']))
                                && (!isset($p['buyer_product_status']) || !empty($p['buyer_product_status'])) ? 1 : 0,
                            'note' => (string)($p['desc'] ?? $p['description'] ?? ''),
                        ];
                    }
                } elseif ($r['ok']) {
                    $message = 'Balasan Arbakti tidak dikenali. Kunci teratas: ' . arb_shape_hint($r['data']);
                } else {
                    $message = $r['error'];
                }
            } else {
                $message = 'Sumber ' . $source . ' belum diaktifkan.';
            }

            $ins = 0;
            $upd = 0;
            $skipped = 0;
            foreach ($rows as $row) {
                if ($row['ext_id'] === '') continue;
                if ($source === 'topup' && arb_brand_blocked($row['brand'] ?? '', $row['name'] ?? '') !== '') {
                    $skipped++;
                    continue;
                }
                if ($source === 'topup' && !arb_brand_allowed($row['brand'] ?? '', $row['name'] ?? '')) {
                    $skipped++;
                    continue;
                }
                $saved = arb_product_save($source, $row, $c['markup']);
                if ($saved === 'insert') $ins++;
                elseif ($saved === 'update') $upd++;
            }

            $ok = $message === '';
            $total = count($rows) - $skipped;
            if ($ok && $skipped > 0) $message = 'Sinkron selesai, ' . $skipped . ' produk diblokir dilewati.';
            if ($source === 'topup' && $ok) {
                $purged = arb_purge_blocked();
                $purged += arb_purge_disallowed();
                if ($purged > 0) {
                    $message = trim($message . ' ' . $purged . ' produk lama dibersihkan.');
                }
            }
            arb_sync_log($source, $total, $ins, $upd, $ok, $ok ? ($message !== '' ? $message : 'Sinkron selesai') : $message);
            $result[$source] = ['ok' => $ok, 'error' => $ok && $skipped > 0 ? $message : ($ok ? '' : $message), 'total' => $total, 'inserted' => $ins, 'updated' => $upd, 'skipped' => $skipped];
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

if (!function_exists('arb_sync_log')) {    function arb_sync_log($source, $total, $inserted, $updated, $ok, $message = '') {
        global $conn;
        if (!$conn) return;
        $src = mysqli_real_escape_string($conn, (string)$source);
        $msg = mysqli_real_escape_string($conn, mb_substr((string)$message, 0, 255));
        mysqli_query($conn, "INSERT INTO arbakti_syncs (source, total, inserted, updated, ok, message)
                             VALUES ('$src', " . (int)$total . ", " . (int)$inserted . ", " . (int)$updated . ", "
            . ($ok ? 1 : 0) . ", '$msg')");
    }
}