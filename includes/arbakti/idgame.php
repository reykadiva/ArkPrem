<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: cek ID game
 * ====================================================================
 * Alur resmi Arbakti: GET /api/v1/list-game untuk daftar slug, lalu
 * GET /api/v1/game/:slug?id=..&zone=.. untuk membaca nickname.
 *
 * Butuh cakupan 'idgame' pada kunci. Kalau kunci belum punya cakupan
 * itu, fungsi ini balik ok=false dan halaman tetap lanjut tanpa
 * validasi (fail-open), bukan menggagalkan pesanan pembeli.
 *
 * Pemetaan SKU ke slug bisa ditimpa manual lewat pengaturan
 * arbakti_idgame_map berisi JSON {"SKU atau MEREK": "slug"}.
 * ====================================================================
 */

if (!function_exists('arb_idgame_enabled')) {
    function arb_idgame_enabled() {
        return arb_ready() && ark_setting('arbakti_idgame', '0') === '1';
    }
}

if (!function_exists('arb_idgame_list_path')) {
    function arb_idgame_list_path() {
        $p = trim((string)ark_setting('arbakti_idgame_list_path', ''));
        return $p !== '' ? $p : '/api/v1/list-game';
    }
}

if (!function_exists('arb_idgame_norm')) {
    /** Huruf besar, tanpa tanda baca, untuk mencocokkan nama game. */
    function arb_idgame_norm($text) {
        $t = mb_strtoupper(trim((string)$text));
        $t = preg_replace('/[^A-Z0-9]+/u', ' ', $t);
        return trim(preg_replace('/\s+/', ' ', (string)$t));
    }
}

if (!function_exists('arb_idgame_words')) {
    function arb_idgame_words($text) {
        $stop = ['TOP', 'UP', 'GAME', 'DIAMOND', 'DIAMONDS', 'DM', 'UC', 'VOUCHER', 'PAKET', 'UNIT', 'GLOBAL', 'INDONESIA', 'ID', 'PROMO', 'MURAH'];
        $words = explode(' ', arb_idgame_norm($text));
        $out = [];
        foreach ($words as $w) {
            if (mb_strlen($w) < 2 || in_array($w, $stop, true)) continue;
            if (!in_array($w, $out, true)) $out[] = $w;
        }
        return $out;
    }
}

if (!function_exists('arb_idgame_map')) {
    /** Pemetaan manual dari panel: {"MLBB":"mobile-legends","FF":"free-fire-indonesia-gp"}. */
    function arb_idgame_map() {
        $raw = (string)ark_setting('arbakti_idgame_map', '');
        if ($raw === '') return [];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return [];
        $map = [];
        foreach ($decoded as $k => $v) {
            $key = arb_idgame_norm((string)$k);
            $slug = trim((string)$v);
            if ($key !== '' && $slug !== '') $map[$key] = $slug;
        }
        return $map;
    }
}

if (!function_exists('arb_idgame_games')) {
    /** Daftar game beserta slug, di-cache 6 jam. */
    function arb_idgame_games($refresh = false) {
        $key = 'idgame_games_v1';
        if (!$refresh) {
            $hit = arb_cache_get($key);
            if (is_array($hit)) return ['ok' => true, 'error' => '', 'items' => $hit];
        }
        $r = arb_get(arb_idgame_list_path(), [], 'topup');
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'] ?: 'Daftar game tidak terbaca.', 'items' => []];
        }
        $rows = arb_rows_from($r['data'], ['data', 'games', 'items', 'result']);
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $slug = trim((string)($row['slug'] ?? ''));
            if ($slug === '') continue;
            // Nama field daftar server berbeda antar versi API, jadi dibaca fleksibel.
            $zoneList = '';
            foreach (['listZoneId', 'list_zone_id', 'zoneList', 'zone_list', 'serverList', 'servers', 'listServerId'] as $zk) {
                $zv = $row[$zk] ?? null;
                if (is_string($zv) && trim($zv) !== '') { $zoneList = trim($zv); break; }
                if (is_array($zv) && $zv) { $zoneList = implode(',', array_map('strval', $zv)); break; }
            }
            $items[] = [
                'name' => (string)($row['name'] ?? $slug),
                'slug' => $slug,
                'endpoint' => (string)($row['endpoint'] ?? ('/api/v1/game/' . $slug)),
                'has_zone' => !empty($row['hasZoneId']),
                'zone_list' => $zoneList,
            ];
        }
        arb_cache_set($key, $items, 21600);
        return ['ok' => true, 'error' => '', 'items' => $items];
    }
}

if (!function_exists('arb_idgame_best')) {
    /**
     * Skor kecocokan satu merek/nama produk terhadap daftar game.
     * match: exact, prefix, contains, words, atau none.
     * @return array{slug:string,name:string,has_zone:bool,score:int,match:string}
     */
    function arb_idgame_best($brand, $name, array $games) {
        $bn = arb_idgame_norm($brand);
        $words = array_values(array_unique(array_merge(arb_idgame_words($brand), arb_idgame_words($name))));
        $best = ['slug' => '', 'name' => '', 'has_zone' => false, 'score' => 0, 'match' => 'none'];

        foreach ($games as $game) {
            $gn = arb_idgame_norm($game['name']);
            if ($gn === '') continue;

            $score = 0;
            foreach ($words as $w) {
                if (strpos($gn, $w) !== false) $score++;
            }

            $match = 'none';
            if ($bn !== '' && $gn === $bn) {
                $match = 'exact';
                $score += 6;
            } elseif ($bn !== '' && strpos($gn, $bn) === 0) {
                $match = 'prefix';
                $score += 4;
            } elseif ($bn !== '' && strpos($gn, $bn) !== false) {
                $match = 'contains';
                $score += 2;
            } elseif ($score >= 2) {
                $match = 'words';
            }

            if ($match === 'none') continue;
            if ($score > $best['score']) {
                $best = [
                    'slug' => (string)$game['slug'],
                    'name' => (string)$game['name'],
                    'has_zone' => !empty($game['has_zone']),
                    'score' => $score,
                    'match' => $match,
                ];
            }
        }
        return $best;
    }
}

if (!function_exists('arb_idgame_confident')) {
    /** Kecocokan dianggap aman kalau nama merek muncul utuh atau dua kata cocok. */
    function arb_idgame_confident(array $best) {
        if (($best['slug'] ?? '') === '') return false;
        if (in_array($best['match'] ?? 'none', ['exact', 'prefix', 'contains'], true)) return true;
        return (int)($best['score'] ?? 0) >= 3;
    }
}

if (!function_exists('arb_idgame_resolve')) {
    /**
     * Cari slug paling cocok dari SKU, merek, atau nama produk.
     * Pemetaan manual menang, lalu skor kata yang sama.
     */
    function arb_idgame_resolve($sku, $brand, $name, array $games) {
        $map = arb_idgame_map();
        $candidates = [arb_idgame_norm($sku), arb_idgame_norm($brand)];
        foreach ($candidates as $key) {
            if ($key !== '' && isset($map[$key])) return $map[$key];
        }
        $best = arb_idgame_best($brand, $name, $games);
        return arb_idgame_confident($best) ? $best['slug'] : '';
    }
}

if (!function_exists('arb_idgame_scan')) {
    /**
     * Pindai semua merek top up dan cocokkan dengan daftar game Arbakti.
     * Hasil lengkap disimpan sementara di arbakti_cache untuk panel.
     */
    function arb_idgame_scan() {
        global $conn;
        if (!$conn) return ['ok' => false, 'error' => 'Database tidak siap.', 'stats' => []];

        $games = arb_idgame_games(true);
        if (empty($games['ok'])) {
            return ['ok' => false, 'error' => $games['error'], 'stats' => []];
        }

        $q = mysqli_query($conn, "SELECT brand, COUNT(*) jumlah, MIN(name) contoh FROM arbakti_products
                                  WHERE source='topup' AND status=1 AND brand<>''
                                  GROUP BY brand ORDER BY brand ASC");
        $rows = [];
        $mapped = 0;
        $confident = 0;
        $zone = 0;
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $best = arb_idgame_best((string)$r['brand'], (string)$r['contoh'], $games['items']);
                $ok = arb_idgame_confident($best);
                $rows[] = [
                    'brand' => (string)$r['brand'],
                    'jumlah' => (int)$r['jumlah'],
                    'slug' => $best['slug'],
                    'game' => $best['name'],
                    'match' => $best['match'],
                    'score' => (int)$best['score'],
                    'has_zone' => !empty($best['has_zone']),
                    'confident' => $ok,
                ];
                if ($best['slug'] !== '') $mapped++;
                if ($ok) $confident++;
                if ($ok && !empty($best['has_zone'])) $zone++;
            }
        }

        $stats = [
            'at' => date('Y-m-d H:i:s'),
            'games' => count($games['items']),
            'brands' => count($rows),
            'mapped' => $mapped,
            'confident' => $confident,
            'zone' => $zone,
        ];
        arb_cache_set('idgame_report', ['stats' => $stats, 'rows' => $rows], 86400);
        arb_cache_set('idgame_games_report', $games['items'], 86400);
        return ['ok' => true, 'error' => '', 'stats' => $stats];
    }
}

if (!function_exists('arb_idgame_report')) {
    function arb_idgame_report() {
        $hit = arb_cache_get('idgame_report');
        return is_array($hit) ? $hit : ['stats' => [], 'rows' => []];
    }
}

if (!function_exists('arb_idgame_apply_map')) {
    /** Isi peta manual dari hasil pindai untuk merek yang cocok dengan yakin. */
    function arb_idgame_apply_map() {
        $report = arb_idgame_report();
        $map = arb_idgame_map();
        $added = 0;
        foreach (($report['rows'] ?? []) as $row) {
            if (empty($row['confident'])) continue;
            $key = arb_idgame_norm((string)$row['brand']);
            if ($key === '' || isset($map[$key])) continue;
            $map[$key] = (string)$row['slug'];
            $added++;
        }
        ark_save_setting('arbakti_idgame_map', json_encode($map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        arb_cache_forget('idgame_report');
        return $added;
    }
}


if (!function_exists('arb_idgame_parse_target')) {
    /**
     * Pisahkan ID dan zona. Bentuk yang diterima: "1234", "1234|5678",
     * "1234,5678", "1234 5678", "1234 (5678)".
     * @return array{0:string,1:string} [id, zone]
     */
    function arb_idgame_parse_target($target) {
        $t = trim((string)$target);
        if ($t === '') return ['', ''];
        foreach (['|', ','] as $sep) {
            if (strpos($t, $sep) !== false) {
                $p = explode($sep, $t, 2);
                return [trim($p[0]), trim((string)($p[1] ?? ''))];
            }
        }
        if (preg_match('/^([A-Za-z0-9._-]+)\s*[\(\s]\s*([A-Za-z0-9._-]+)\s*\)?$/', $t, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        return [$t, ''];
    }
}

if (!function_exists('arb_idgame_clean_nick')) {
    /**
     * Bersihkan teks nickname dari balasan API: buang kata null/undefined yang
     * menempel, spasi ganda, dan tanda kutip. Hasil kosong berarti gagal.
     */
    function arb_idgame_clean_nick($text) {
        $t = trim((string)$text);
        $t = preg_replace('/\s+/', ' ', $t);
        $t = trim((string)$t, " \t\n\r\0\x0B\"'`");
        for ($i = 0; $i < 3; $i++) {
            $t = preg_replace('/(^|\s)(null|undefined|n\/?a|none|kosong|tidak ditemukan)(\s|$)/iu', '$1$3', trim((string)$t));
            $t = trim((string)$t, " \t\n\r\0\x0B-–—\"'`");
        }
        $bad = ['', '-', '--', 'null', 'undefined', 'n/a', 'na', 'none', 'kosong'];
        return in_array(mb_strtolower($t), $bad, true) ? '' : $t;
    }
}

if (!function_exists('arb_idgame_zone_options')) {
    /**
     * Ubah isi listZoneId dari API jadi daftar pilihan server.
     * Bentuk yang diterima per butir: "kode", "label:kode", "label|kode", "kode|label".
     * @return array<int,array{value:string,label:string}>
     */
    function arb_idgame_zone_options($raw) {
        $raw = trim((string)$raw);
        if ($raw === '') return [];
        $tokens = preg_split('/[,;|\n\r]+/u', $raw) ?: [];
        $out = [];
        foreach ($tokens as $t) {
            $t = trim($t);
            if ($t === '') continue;
            $value = $t;
            $label = $t;
            $hitung = preg_match_all('/:|=/u', $t, $mm);
            if ($hitung === 1) {
                // Satu pemisah: pilih sisi yang berbentuk kode sebagai nilai.
                $pos = (int)strcspn($t, ':=');
                $a = trim(mb_substr($t, 0, $pos));
                $b = trim(mb_substr($t, $pos + 1));
                $codeA = preg_match('/^[a-z0-9_.\-]{1,24}$/i', $a);
                $codeB = preg_match('/^[a-z0-9_.\-]{1,24}$/i', $b);
                if ($codeB && !$codeA) { $value = $b; $label = $a; }
                elseif ($codeA && !$codeB) { $value = $a; $label = $b; }
                else {
                    // Kedua sisi berbentuk kode: kiri dianggap label singkat,
                    // kanan nilai yang dikirim ke API.
                    $value = $b; $label = $a;
                }
            } elseif (str_contains($t, ' ') || !preg_match('/^[a-z0-9_.\-]{1,24}$/i', $t)) {
                // Butir tanpa pemisah dan bukan kode, mis. "Pilih Server:", bukan nilai.
                continue;
            }
            $key = mb_strtolower($value);
            if ($key === '' || isset($out[$key])) continue;
            $out[$key] = ['value' => $value, 'label' => $label];
            if (count($out) >= 12) break;
        }
        return array_values($out);
    }
}

if (!function_exists('arb_idgame_zone_map')) {
    /**
     * Daftar server untuk game yang dipastikan memakai pilihan server, dipakai
     * kalau API tidak mengirim listZoneId. Bisa ditimpa dari panel lewat
     * pengaturan arbakti_server_map berisi {"GENSHIN IMPACT": ["America", ...]}.
     * @return array<int,string>
     */
    function arb_idgame_zone_map() {
        $map = [
            'GENSHIN IMPACT' => ['America', 'Europe', 'Asia', 'TW, HK, MO'],
            'HONKAI STAR RAIL' => ['America', 'Europe', 'Asia', 'TW, HK, MO'],
            'ZENLESS ZONE ZERO' => ['America', 'Europe', 'Asia', 'TW, HK, MO'],
            'WUTHERING WAVES' => ['America', 'Europe', 'Asia', 'SEA'],
        ];
        $raw = trim((string)ark_setting('arbakti_server_map', ''));
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                foreach ($json as $k => $v) {
                    $key = arb_idgame_norm((string)$k);
                    if ($key === '') continue;
                    if (is_string($v)) $v = preg_split('/[,;|\n]+/', $v) ?: [];
                    if (!is_array($v)) continue;
                    $list = [];
                    foreach ($v as $item) {
                        $item = trim((string)$item);
                        if ($item !== '') $list[] = $item;
                    }
                    if ($list) $map[$key] = $list;
                }
            }
        }
        return $map;
    }
}

if (!function_exists('arb_idgame_zone_fallback')) {
    /** Pilihan server cadangan dari pengaturan, atau [] kalau game ini tidak terdaftar. */
    function arb_idgame_zone_fallback($brand, $slug) {
        $map = arb_idgame_zone_map();
        foreach ([$brand, $slug] as $cand) {
            $key = arb_idgame_norm((string)$cand);
            if ($key !== '' && isset($map[$key])) {
                $out = [];
                foreach ($map[$key] as $label) {
                    $out[] = ['value' => $label, 'label' => $label];
                }
                return $out;
            }
        }
        return [];
    }
}

if (!function_exists('arb_idgame_spec')) {
    /**
     * Kemampuan cek ID satu produk: ada endpoint-nya tidak, butuh Zone atau tidak,
     * dan daftar pilihan server bila API mengirim listZoneId.
     * Produk tanpa slug tidak punya cek ID, jadi form tidak boleh menjanjikan apa pun.
     * @return array{available:bool,has_zone:bool,slug:string,zones:array}
     */
    function arb_idgame_spec($sku, $brand = '', $name = '') {
        $out = ['available' => false, 'has_zone' => false, 'slug' => '', 'zones' => []];
        if (!arb_idgame_enabled()) return $out;
        $games = arb_idgame_games();
        if (empty($games['ok'])) return $out;
        $slug = arb_idgame_resolve($sku, $brand, $name, $games['items']);
        if ($slug === '') return $out;
        $out['slug'] = $slug;
        foreach ($games['items'] as $game) {
            if ($game['slug'] === $slug) {
                $out['has_zone'] = !empty($game['has_zone']);
                $out['zones'] = arb_idgame_zone_options($game['zone_list'] ?? '');
                break;
            }
        }
        if (!$out['has_zone'] || count($out['zones']) === 0) {
            // Server dropdown tetap tampil untuk game yang memang berbasis server,
            // meskipun API belum mengirim daftarnya.
            $out['zones'] = arb_idgame_zone_fallback($brand, $slug);
            if (count($out['zones']) > 0) $out['has_zone'] = true;
        }
        $out['available'] = true;
        return $out;
    }
}

if (!function_exists('arb_idgame_needs_zone')) {
    /** Benar kalau game ini meminta Zone ID, dipakai untuk petunjuk di form. */
    function arb_idgame_needs_zone($sku, $brand = '', $name = '') {
        $spec = arb_idgame_spec($sku, $brand, $name);
        return $spec['available'] && $spec['has_zone'];
    }
}

if (!function_exists('arb_idgame_check')) {
    /**
     * @param string $sku    SKU produk top up
     * @param string $target ID tujuan, boleh berisi zona
     * @param string $brand  Merek produk, membantu pencocokan slug
     * @param string $name   Nama produk, membantu pencocokan slug
     * @return array{ok:bool,valid:bool,name:string,error:string,raw:mixed,slug:string}
     */
    function arb_idgame_check($sku, $target, $brand = '', $name = '') {
        $out = ['ok' => false, 'valid' => false, 'name' => '', 'error' => '', 'raw' => null, 'slug' => '', 'busy' => false];
        if (!arb_ready()) {
            $out['error'] = 'Arbakti belum aktif.';
            return $out;
        }
        $sku = trim((string)$sku);
        $target = trim((string)$target);
        if ($sku === '' || $target === '') {
            $out['error'] = 'SKU dan ID tujuan wajib diisi.';
            return $out;
        }

        list($id, $zone) = arb_idgame_parse_target($target);
        if ($id === '') {
            $out['error'] = 'ID tujuan kosong.';
            return $out;
        }

        // Jalur custom dari panel (mis. proxy sendiri) tetap dihormati.
        $legacy = trim((string)ark_setting('arbakti_idgame_path', ''));
        if ($legacy !== '') {
            $body = ['sku' => $sku, 'target' => $id];
            if ($zone !== '') $body['zone'] = $zone;
            $r = arb_post($legacy, $body, 'topup');
            $out['raw'] = $r['data'];
            if (!$r['ok']) {
                if ((int)$r['status'] === 429 || arb_idgame_busy((string)$r['error'])) $out['busy'] = true;
                $out['error'] = $r['error'] ?: 'Validasi ID gagal.';
                return $out;
            }
            return arb_idgame_read($r['data'], $out);
        }

        $games = arb_idgame_games();
        if (empty($games['ok'])) {
            $out['error'] = $games['error'];
            return $out;
        }
        $slug = arb_idgame_resolve($sku, $brand, $name, $games['items']);
        if ($slug === '') {
            $out['error'] = 'Game belum dipetakan ke daftar idgame.';
            return $out;
        }
        $out['slug'] = $slug;

        $hasZone = false;
        foreach ($games['items'] as $game) {
            if ($game['slug'] === $slug) { $hasZone = $game['has_zone']; break; }
        }
        if ($hasZone && $zone === '') {
            $out['ok'] = true;
            $out['valid'] = false;
            $out['error'] = 'Game ini butuh Zone ID. Tulis ID dan Zone, contoh 12345678 1234.';
            return $out;
        }
        if (!$hasZone) $zone = '';

        // Arbakti membatasi cek ID 10 kali per menit per kunci, sedangkan form
        // memanggil cek saat pembeli mengetik. Hasil yang sudah pasti disimpan
        // supaya kiriman berikutnya tidak menyentuh API lagi.
        $ckey = 'idchk_' . md5($slug . '|' . $id . '|' . $zone);
        $hit = arb_cache_get($ckey);
        if (is_array($hit) && array_key_exists('valid', $hit)) {
            $out['ok'] = true;
            $out['valid'] = (bool)$hit['valid'];
            $out['name'] = (string)($hit['name'] ?? '');
            $out['error'] = (string)($hit['error'] ?? '');
            return $out;
        }

        $query = ['id' => $id];
        if ($zone !== '') $query['zone'] = $zone;
        $r = arb_get('/api/v1/game/' . rawurlencode($slug), $query, 'topup');
        $out['raw'] = $r['data'];

        if (!$r['ok']) {
            $msg = trim((string)($r['error'] ?? ''));
            $status = (int)$r['status'];
            // 404 selalu berarti ID tidak ada. Balasan 200 dengan status:false juga
            // jawaban permintaan yang sampai, jadi pesan soal akun tetap ditolak.
            // 5xx dan 429 dibiarkan lewat supaya gangguan Arbakti tidak mengunci pembeli.
            $answered = ($status >= 200 && $status < 300) || $status === 404 || in_array($status, [400, 422], true);
            // Kuota cek habis dibedakan dari ID yang salah supaya form bisa
            // memberi keterangan sibuk tanpa mengunci pembeli.
            if ($status === 429 || arb_idgame_busy($msg)) {
                $out['busy'] = true;
                $out['error'] = $msg !== '' ? $msg : 'Kuota cek ID sedang habis.';
                return $out;
            }
            if ($status === 404 || ($answered && arb_idgame_id_error($msg))) {
                $out['ok'] = true;
                $out['valid'] = false;
                $out['error'] = arb_idgame_message($msg);
                arb_idgame_remember($ckey, $out, 900);
                return $out;
            }
            $out['error'] = $msg !== '' ? $msg : 'Validasi ID gagal.';
            return $out;
        }
        $res = arb_idgame_read($r['data'], $out);
        if (!empty($res['ok'])) arb_idgame_remember($ckey, $res, 21600);
        return $res;
    }
}

if (!function_exists('arb_idgame_remember')) {
    /** Simpan hasil cek yang sudah pasti, sekaligus buang sisa yang kedaluwarsa. */
    function arb_idgame_remember($key, array $res, $ttl = 21600) {
        global $conn;
        if (!$conn) return;
        arb_cache_set($key, [
            'valid' => !empty($res['valid']),
            'name' => (string)($res['name'] ?? ''),
            'error' => (string)($res['error'] ?? ''),
        ], $ttl);
        if (mt_rand(1, 40) === 1) {
            mysqli_query($conn, "DELETE FROM arbakti_cache WHERE cache_key LIKE 'idchk_%' AND expires_at < NOW() LIMIT 200");
        }
    }
}

if (!function_exists('arb_idgame_busy')) {
    /** Balasan yang menandakan kuota cek sedang habis, bukan ID yang salah. */
    function arb_idgame_busy($msg) {
        $low = strtolower(trim((string)$msg));
        if ($low === '') return false;
        foreach (['too many', 'rate limit', 'ratelimit', 'limit:', 'limit exceeded', 'quota', 'throttl'] as $needle) {
            if (strpos($low, $needle) !== false) return true;
        }
        return false;
    }
}

if (!function_exists('arb_idgame_id_error')) {
    /** Pesan Arbakti yang menunjuk akun atau zona yang salah, bukan gangguan layanan. */
    function arb_idgame_id_error($msg) {
        $msg = trim((string)$msg);
        if ($msg === '' || $msg === 'Pilih Server' || $msg === 'Pilih Server:') return false;
        // Arbakti kadang mengirim kode bertanda hubung, mis. "user-not-found".
        $low = str_replace(['-', '_'], ' ', strtolower($msg));
        foreach ([
            'invalid user', 'user account', 'not recognized', 'not found', 'not exist',
            'does not exist', 'unknown', 'salah', 'tidak ditemukan', 'tidak ada',
            'kosong', 'invalid', 'wrong', 'could not find', 'not find', 'no user',
            'not available user', 'user not available', 'player not found', 'no such user',
        ] as $needle) {
            if (strpos($low, $needle) !== false) return true;
        }
        return false;
    }
}

if (!function_exists('arb_idgame_message')) {
    /** Ganti pesan generik atau berbahasa Inggris dari Arbakti dengan kalimat yang jelas. */
    function arb_idgame_message($msg) {
        $msg = trim((string)$msg);
        $low = str_replace(['-', '_'], ' ', strtolower($msg));
        foreach (['invalid user', 'not recognized', 'not found', 'unknown user', 'unknown', 'user not exist', 'could not find', 'not find', 'no user', 'not available user', 'user not available', 'player not found', 'no such user'] as $needle) {
            if ($low !== '' && strpos($low, $needle) !== false) {
                return 'ID atau Zone tidak dikenali server game. Periksa lagi sebelum membayar.';
            }
        }
        $generic = ['', 'Permintaan ditolak.', 'Permintaan ditolak', 'ID tidak ada', 'Validation failed'];
        if (in_array($msg, $generic, true)) {
            return 'ID atau Zone tidak ditemukan di server game. Periksa lagi sebelum membayar.';
        }
        return $msg;
    }
}

if (!function_exists('arb_idgame_read')) {
    /**
     * Baca balasan cek ID jadi bentuk baku. Nickname kosong, "-", atau berisi
     * teks "null"/"undefined" dianggap gagal walau HTTP dan status API bilang sukses.
     */
    function arb_idgame_read($payload, array $out) {
        $d = is_array($payload['data'] ?? null) ? $payload['data'] : (is_array($payload) ? $payload : []);
        $raw = '';
        foreach (['username', 'nickname', 'name', 'display_name', 'ign', 'player_name'] as $k) {
            $v = $d[$k] ?? null;
            if (is_string($v) || is_int($v) || is_float($v)) {
                $cand = arb_idgame_clean_nick($v);
                if ($cand !== '') { $raw = $cand; break; }
            }
        }
        $status = $payload['status'] ?? ($d['status'] ?? null);
        $nick = $status === false ? '' : $raw;

        $out['ok'] = true;
        $out['valid'] = $nick !== '';
        $out['name'] = $nick;
        $out['error'] = $nick !== '' ? '' : 'ID tidak ditemukan, periksa lagi datanya.';
        return $out;
    }
}

if (!function_exists('arb_idgame_gate')) {
    /**
     * Dipakai halaman order: hanya menolak kalau Arbakti menjawab jelas
     * bahwa ID salah. Kalau pemetaan atau cakupan belum siap, pesanan
     * diteruskan supaya pembeli tidak terhalang.
     */
    function arb_idgame_gate($sku, $target) {
        if (!arb_idgame_enabled()) {
            return ['pass' => true, 'checked' => false, 'name' => '', 'error' => ''];
        }
        $brand = '';
        $name = '';
        global $conn;
        if ($conn) {
            $s = mysqli_real_escape_string($conn, (string)$sku);
            $q = mysqli_query($conn, "SELECT brand, name FROM arbakti_products WHERE source='topup' AND ext_id='$s' LIMIT 1");
            if ($q && ($row = mysqli_fetch_assoc($q))) {
                $brand = (string)($row['brand'] ?? '');
                $name = (string)($row['name'] ?? '');
            }
        }

        $res = arb_idgame_check($sku, $target, $brand, $name);
        if (!$res['ok']) {
            arb_log('idgame', 'cek dilewati ' . $sku, ['error' => $res['error']]);
            return ['pass' => true, 'checked' => false, 'name' => '', 'error' => $res['error']];
        }
        if (empty($res['valid'])) {
            arb_log('idgame', 'id ditolak ' . $sku, ['target' => $target, 'error' => $res['error']]);
        }
        return ['pass' => $res['valid'], 'checked' => true, 'name' => $res['name'], 'error' => $res['error']];
    }
}
