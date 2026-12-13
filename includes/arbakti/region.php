<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: region produk
 * ====================================================================
 * Arbakti tidak memisahkan region di kolom brand. Region hanya muncul
 * di nama produk, kadang sebagai awalan ("Free Fire Malaysia 50 Diamond")
 * kadang sebagai akhiran ("Mobile Legends 86 Diamonds (Indonesia)").
 * Modul ini membaca nama produk, menebak region, dan mengelompokkannya
 * supaya katalog bisa dipisah per region.
 * ====================================================================
 */

if (!function_exists('arb_region_alias')) {
    /**
     * Kode region => daftar kata yang menandainya di nama produk.
     * Urutan penting: pola yang lebih spesifik harus lebih dulu, mis.
     * "latin america" sebelum "amerika".
     */
    function arb_region_alias() {
        return [
            'LATAM' => ['latin america', 'amerika latin', 'latam'],
            'GL'    => ['global', 'worldwide', 'all server', 'semua server'],
            'ID'    => ['indonesia', 'indonesian', 'indo', 'id'],
            'MY'    => ['malaysia', 'malaysian', 'my'],
            'SG'    => ['singapura', 'singapore', 'sg'],
            'PH'    => ['filipina', 'philippines', 'filipino', 'ph'],
            'TH'    => ['thailand', 'thai', 'th'],
            'VN'    => ['vietnam', 'vietnamese', 'vn'],
            'BR'    => ['brazil', 'brasil', 'br'],
            'TR'    => ['turkiye', 'turkey', 'turki', 'tr'],
            'RU'    => ['russia', 'rusia', 'ru'],
            'EU'    => ['europe', 'eropa', 'eu'],
            'US'    => ['united states', 'amerika serikat', 'usa', 'amerika', 'us'],
            'SEA'   => ['southeast asia', 'asia tenggara', 'sea'],
            'BD'    => ['bangladesh', 'bd'],
            'KH'    => ['cambodia', 'kamboja', 'kh'],
            'TW'    => ['taiwan', 'tw'],
            'JP'    => ['jepang', 'japan', 'jp'],
            'KR'    => ['korea', 'kr'],
            'MM'    => ['myanmar', 'mm'],
            'PK'    => ['pakistan', 'pk'],
            'HK'    => ['hong kong', 'hk'],
            'IN'    => ['india', 'in'],
            'SA'    => ['saudi', 'arab', 'gulf', 'mena'],
            'AU'    => ['australia', 'au'],
            'CA'    => ['kanada', 'canada', 'ca'],
            'MX'    => ['meksiko', 'mexico', 'mx'],
            'CO'    => ['colombia', 'co'],
            'PE'    => ['peru', 'pe'],
        ];
    }
}

if (!function_exists('arb_region_label')) {
    function arb_region_label($code) {
        $labels = [
            'UMUM'  => 'Indonesia',
            'GL'    => 'Global',
            'ID'    => 'Indonesia',
            'MY'    => 'Malaysia',
            'SG'    => 'Singapura',
            'PH'    => 'Filipina',
            'TH'    => 'Thailand',
            'VN'    => 'Vietnam',
            'BR'    => 'Brazil',
            'TR'    => 'Turki',
            'RU'    => 'Rusia',
            'EU'    => 'Eropa',
            'US'    => 'Amerika Serikat',
            'LATAM' => 'Amerika Latin',
            'SEA'   => 'Asia Tenggara',
            'BD'    => 'Bangladesh',
            'KH'    => 'Kamboja',
            'TW'    => 'Taiwan',
            'JP'    => 'Jepang',
            'KR'    => 'Korea',
            'MM'    => 'Myanmar',
            'PK'    => 'Pakistan',
            'HK'    => 'Hong Kong',
            'IN'    => 'India',
            'SA'    => 'Timur Tengah',
            'AU'    => 'Australia',
            'CA'    => 'Kanada',
            'MX'    => 'Meksiko',
            'CO'    => 'Kolombia',
            'PE'    => 'Peru',
        ];
        $code = strtoupper((string)$code);
        return $labels[$code] ?? ucfirst(strtolower($code));
    }
}

if (!function_exists('arb_region_rank')) {
    /** Urutan tampil region. Angka kecil tampil lebih dulu. */
    function arb_region_rank() {
        $order = ['UMUM', 'ID', 'GL', 'MY', 'SG', 'PH', 'TH', 'VN', 'BR', 'TR', 'RU', 'EU', 'US', 'LATAM', 'SEA'];
        $rank = [];
        foreach ($order as $i => $code) $rank[$code] = $i;
        return $rank;
    }
}

if (!function_exists('arb_region_matcher')) {
    /**
     * Satu pola regex gabungan untuk semua penanda region, plus peta
     * kata => kode. Dibangun sekali per request supaya nama produk bisa
     * diperiksa dengan satu preg_match, bukan puluhan.
     */
    function arb_region_matcher() {
        static $matcher = null;
        if ($matcher !== null) return $matcher;

        $words = [];
        $map = [];
        foreach (arb_region_alias() as $code => $aliases) {
            foreach ($aliases as $alias) {
                $words[] = preg_quote($alias, '/');
                $map[$alias] = $code;
            }
        }
        // Alternatif terpanjang lebih dulu, lalu urutan alias tetap dipakai
        // sebagai penentu saat panjangnya sama.
        $matcher = [
            'regex' => '/(?<![a-z0-9])(' . implode('|', $words) . ')(?![a-z0-9])/',
            'map'   => $map,
        ];
        return $matcher;
    }
}

if (!function_exists('arb_region_scan')) {
    /**
     * Baca kode region dari satu teks. Mengembalikan '' bila tidak ada
     * penanda region yang dikenal, atau kode region pertama yang cocok.
     */
    function arb_region_scan($text) {
        $hay = mb_strtolower((string)$text);
        if ($hay === '') return '';
        $hay = str_replace(['(', ')', '[', ']', ':', '/', '|', '-', '_', '.'], ' ', $hay);
        $hay = preg_replace('/\s+/', ' ', $hay);

        $m = arb_region_matcher();
        if (!preg_match($m['regex'], $hay, $hit)) return '';
        return $m['map'][$hit[1]] ?? '';
    }
}

if (!function_exists('arb_region_from_name')) {
    /**
     * Region produk berdasarkan nama. Merek dibuang lebih dulu supaya
     * kata di nama merek tidak ikut terbaca.
     */
    function arb_region_from_name($name, $brand = '') {
        $name = (string)$name;
        $brand = (string)$brand;
        if ($brand !== '') {
            $lowName = mb_strtolower($name);
            $lowBrand = mb_strtolower(trim($brand));
            if ($lowBrand !== '' && mb_strpos($lowName, $lowBrand) === 0) {
                $name = mb_substr($name, mb_strlen($lowBrand));
            }
        }
        $code = arb_region_scan($name);
        return $code !== '' ? $code : 'UMUM';
    }
}

if (!function_exists('arb_region_parse')) {
    /**
     * Baca region dari parameter URL. "Indonesia", "Umum", "Indo", dan
     * "ID" semuanya menunjuk satu pilihan Indonesia.
     */
    function arb_region_parse($value) {
        $code = strtoupper(trim((string)$value));
        if ($code === '') return '';
        $code = trim(preg_replace('/[^A-Z0-9]+/', ' ', $code));
        $alias = [
            'INDONESIA' => 'UMUM', 'INDONESIAN' => 'UMUM', 'INDONESIA UMUM' => 'UMUM',
            'INDO' => 'UMUM', 'IDN' => 'UMUM',
            'GLOBAL' => 'GL', 'WORLDWIDE' => 'GL', 'ALL SERVER' => 'GL', 'SEMUA SERVER' => 'GL',
            'LATIN AMERICA' => 'LATAM', 'AMERIKA LATIN' => 'LATAM',
            'UNITED STATES' => 'US', 'AMERIKA SERIKAT' => 'US',
            'SOUTHEAST ASIA' => 'SEA', 'ASIA TENGGARA' => 'SEA',
            'HONG KONG' => 'HK',
        ];
        return $alias[$code] ?? $code;
    }
}

if (!function_exists('arb_region_effective')) {
    /**
     * Kode region satu produk setelah kategori Indonesia digabung.
     * Produk ber-region Indonesia ikut tampil di kelompok Indonesia.
     */
    function arb_region_effective($code, array $regions) {
        $code = strtoupper(trim((string)$code));
        if ($code === 'ID' && isset($regions['UMUM'])) return 'UMUM';
        return $code;
    }
}

if (!function_exists('arb_region_resolve')) {
    /** Cocokkan permintaan region dengan kelompok yang benar-benar ada. */
    function arb_region_resolve($requested, array $regions) {
        $want = arb_region_parse($requested);
        if ($want === '') return '';
        $try = [$want];
        if ($want === 'UMUM') $try[] = 'ID';
        elseif ($want === 'ID') $try[] = 'UMUM';
        foreach ($try as $code) {
            if (isset($regions[$code])) return $code;
        }
        return '';
    }
}

if (!function_exists('arb_region_is_checker')) {
    /** Produk cek ID berlaku di semua region, jangan disaring. */
    function arb_region_is_checker($name) {
        $n = mb_strtolower((string)$name);
        foreach (['cek username', 'cek id', 'cek nickname', 'validasi id'] as $needle) {
            if (mb_strpos($n, $needle) !== false) return true;
        }
        return false;
    }
}

if (!function_exists('arb_region_list')) {
    /**
     * Kelompokkan baris produk per region.
     * Hasil: [kode => ['code','label','count','min','checker']] sudah terurut.
     */
    function arb_region_list(array $rows, $priceCol = 'price_buyer') {
        $out = [];
        foreach ($rows as $row) {
            $name = (string)($row['name'] ?? '');
            $brand = (string)($row['brand'] ?? '');
            if (arb_region_is_checker($name)) {
                if (!isset($out['UMUM'])) $out['UMUM'] = ['code' => 'UMUM', 'count' => 0, 'min' => 0.0, 'checker' => 0];
                $out['UMUM']['checker']++;
                continue;
            }
            $code = arb_region_from_name($name, $brand);
            $price = (float)($row[$priceCol] ?? 0);
            if ($price <= 0) $price = (float)($row['price_buyer'] ?? 0);
            if (!isset($out[$code])) $out[$code] = ['code' => $code, 'count' => 0, 'min' => 0.0, 'checker' => 0];
            $out[$code]['count']++;
            if ($price > 0 && ($out[$code]['min'] <= 0 || $price < $out[$code]['min'])) $out[$code]['min'] = $price;
        }
        // Kategori Umum dan Indonesia digabung supaya server Indonesia hanya
        // punya satu pilihan. Paket dari keduanya tetap tampil semua.
        if (isset($out['UMUM']) && isset($out['ID'])) {
            $idMin = (float)$out['ID']['min'];
            $out['UMUM']['count'] += (int)$out['ID']['count'];
            $out['UMUM']['checker'] += (int)$out['ID']['checker'];
            if ($idMin > 0 && ($out['UMUM']['min'] <= 0 || $idMin < $out['UMUM']['min'])) {
                $out['UMUM']['min'] = $idMin;
            }
            $out['UMUM']['merged'] = true;
            unset($out['ID']);
        }
        foreach ($out as $code => &$item) {
            $item['label'] = arb_region_label($code);
        }
        unset($item);

        $rank = arb_region_rank();
        uasort($out, function ($a, $b) use ($rank) {
            $ra = $rank[$a['code']] ?? 100;
            $rb = $rank[$b['code']] ?? 100;
            if ($ra !== $rb) return $ra <=> $rb;
            if ($a['count'] !== $b['count']) return $b['count'] <=> $a['count'];
            return strcmp($a['code'], $b['code']);
        });
        return $out;
    }
}

if (!function_exists('arb_region_count')) {
    /** Jumlah region nyata (tanpa Umum yang hanya berisi produk cek ID). */
    function arb_region_count(array $regions) {
        $n = 0;
        foreach ($regions as $code => $r) {
            if ($code === 'UMUM' && (int)$r['count'] === 0) continue;
            $n++;
        }
        return $n;
    }
}

if (!function_exists('arb_region_real_count')) {
    /** Jumlah region sungguhan. Umum dihitung sebagai "tanpa region". */
    function arb_region_real_count(array $regions) {
        $n = 0;
        foreach ($regions as $code => $r) {
            if ($code === 'UMUM') continue;
            if ((int)$r['count'] > 0) $n++;
        }
        return $n;
    }
}

if (!function_exists('arb_region_filter')) {
    /** Saring produk sesuai region pilihan. Produk cek ID selalu ikut. */
    function arb_region_filter(array $rows, $code) {
        $requested = strtoupper(trim((string)$code));
        if ($requested === '') return $rows;

        $regions = arb_region_list($rows);
        $target = arb_region_resolve($requested, $regions);
        if ($target === '') return [];

        $out = [];
        foreach ($rows as $row) {
            $name = (string)($row['name'] ?? '');
            if (arb_region_is_checker($name)) { $out[] = $row; continue; }
            $rowCode = arb_region_effective(arb_region_from_name($name, (string)($row['brand'] ?? '')), $regions);
            if ($rowCode === $target) $out[] = $row;
        }
        return $out;
    }
}

if (!function_exists('arb_region_flag')) {
    /** Bendera bulat SVG untuk kode region, fallback globe. */
    function arb_region_flag($code) {
        $code = strtolower(preg_replace('/[^A-Za-z0-9]+/', '', (string)$code));
        $map = ['id' => 'id', 'umum' => 'id', 'my' => 'my', 'sg' => 'sg', 'ph' => 'ph', 'th' => 'th',
            'vn' => 'vn', 'br' => 'br', 'tr' => 'tr', 'ru' => 'ru', 'eu' => 'eu', 'us' => 'us',
            'bd' => 'bd', 'kh' => 'kh', 'tw' => 'tw', 'jp' => 'jp', 'kr' => 'kr', 'mm' => 'mm',
            'pk' => 'pk', 'hk' => 'hk', 'in' => 'in', 'au' => 'au', 'ca' => 'ca', 'mx' => 'mx',
            'co' => 'co', 'pe' => 'pe', 'sa' => 'sa', 'latam' => 'gl', 'sea' => 'gl', 'gl' => 'gl'];
        $file = $map[$code] ?? 'gl';
        return 'assets/flags/' . $file . '.svg';
    }
}
