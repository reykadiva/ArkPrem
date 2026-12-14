<?php
/**
 * ====================================================================
 * ArkPrem - PENGELOMPOKAN KATALOG TOP UP (region + kategori)
 * ====================================================================
 * Satu sumber pemetaan 21 game: urutan region, daftar kategori eksak,
 * dan aturan pencocokan item. Kolom category dari API dipakai lebih
 * dahulu; kalau tidak cocok, nama item dicocokkan lewat kata kunci.
 * ====================================================================
 */

if (!function_exists('arb_catalog_games')) {
    function arb_catalog_games() {
        return [
            'mobilelegends' => [
                'brand' => 'Mobile Legends',
                'regions' => [
                    ['key' => 'UMUM', 'label' => 'Umum'],
                    ['key' => 'ID', 'label' => 'Indonesia'],
                    ['key' => 'MY', 'label' => 'Malaysia'],
                    ['key' => 'BR', 'label' => 'Brazil'],
                    ['key' => 'TH', 'label' => 'Thailand'],
                    ['key' => 'PH', 'label' => 'Philippines'],
                    ['key' => 'RU', 'label' => 'Russia'],
                    ['key' => 'GL', 'label' => 'Global'],
                    ['key' => 'TR', 'label' => 'Turkey'],
                    ['key' => 'SG', 'label' => 'Singapore'],
                    ['key' => 'VN', 'label' => 'Vietnam'],
                ],
                'categories' => ['Diamond', 'Weekly Diamond Pass', 'First Top Up Recharge', 'Membership', 'Twilight Pass', 'Lainnya'],
                'keywords' => [
                    'Weekly Diamond Pass' => ['weekly diamond pass', 'wdp', 'weekly pass diamond'],
                    'Twilight Pass' => ['twilight pass'],
                    'First Top Up Recharge' => ['first top up', 'first topup', 'first recharge', 'first purchase', 'first buy', 'first time'],
                    'Membership' => ['membership', 'member', 'starlight', 'monthly pass', 'monthly card', 'weekly card', 'weekly elite bundle', 'elite bundle'],
                ],
            ],
            'freefire' => [
                'brand' => 'Free Fire',
                'regions' => [
                    ['key' => 'ID', 'label' => 'Indonesia'],
                    ['key' => 'MY', 'label' => 'Malaysia'],
                    ['key' => 'PH', 'label' => 'Philippines'],
                    ['key' => 'BR', 'label' => 'Brazil'],
                    ['key' => 'GL', 'label' => 'Global'],
                    ['key' => 'TH', 'label' => 'Thailand'],
                    ['key' => 'SG', 'label' => 'Singapore'],
                ],
                'region_alias' => ['UMUM' => 'ID', 'EU' => 'GL', 'BD' => 'GL', 'LATAM' => 'GL', 'SEA' => 'GL'],
                'categories' => ['Diamond', 'Membership', 'Lainnya'],
                'keywords' => [
                    'Membership' => ['membership', 'member', 'weekly membership', 'monthly membership', 'booyah pass', 'elite pass', 'weekly lite', 'level up pass', 'bp card', 'weekly', 'monthly'],
                ],
            ],
            'pubgmobile' => [
                'brand' => 'PUBG Mobile',
                'regions' => [
                    ['key' => 'UMUM', 'label' => 'Umum'],
                    ['key' => 'GL', 'label' => 'Global'],
                ],
                'categories' => ['Uc', 'Membership'],
                'keywords' => [
                    'Membership' => ['membership', 'member', 'royale pass', 'elite pass', 'prime'],
                ],
            ],
            'magicchess' => [
                'brand' => 'Magic Chess',
                'regions' => [
                    ['key' => 'ID', 'label' => 'Indonesia'],
                    ['key' => 'PH', 'label' => 'Philippines'],
                    ['key' => 'RU', 'label' => 'Russia'],
                    ['key' => 'BR', 'label' => 'Brazil'],
                    ['key' => 'MY', 'label' => 'Malaysia'],
                    ['key' => 'TH', 'label' => 'Thailand'],
                    ['key' => 'GL', 'label' => 'Global'],
                ],
                'region_alias' => ['UMUM' => 'ID'],
                'categories' => ['Diamond', 'Weekly Pass', 'First Recharge'],
                'keywords' => [
                    'Weekly Pass' => ['weekly pass', 'weekly diamond pass', 'wdp'],
                    'First Recharge' => ['first recharge', 'first top up', 'first topup', 'first purchase'],
                ],
            ],
            'valorant' => [
                'brand' => 'Valorant',
                'regions' => [
                    ['key' => 'ID', 'label' => 'Indonesia'],
                    ['key' => 'MY', 'label' => 'Malaysia'],
                    ['key' => 'SG', 'label' => 'Singapore'],
                    ['key' => 'PH', 'label' => 'Filipina'],
                    ['key' => 'TH', 'label' => 'Thailand'],
                ],
                'region_alias' => ['UMUM' => 'ID'],
                'categories' => ['Valorant Point'],
                'keywords' => [
                    'Valorant Point' => ['valorant point', 'vp', 'points'],
                ],
            ],
            'zenlesszonezero' => [
                'brand' => 'Zenless Zone Zero',
                'regions' => [
                    ['key' => 'UMUM', 'label' => 'Umum'],
                    ['key' => 'ID', 'label' => 'Indonesia'],
                    ['key' => 'MY', 'label' => 'Malaysia'],
                    ['key' => 'US', 'label' => 'USA'],
                    ['key' => 'PH', 'label' => 'Filipina'],
                    ['key' => 'TH', 'label' => 'Thailand'],
                    ['key' => 'BR', 'label' => 'Brazil'],
                    ['key' => 'RU', 'label' => 'Russia'],
                ],
                'categories' => ['Monochrome', 'Inter-Knot'],
                'keywords' => [
                    'Inter-Knot' => ['inter-knot', 'inter knot', 'interknot', 'interknot membership'],
                    'Monochrome' => ['monochrome', 'mono', 'polychrome'],
                ],
            ],
            'metalslug' => [
                'brand' => 'Metal Slug : Awakening',
                'regions' => [
                    ['key' => 'UMUM', 'label' => 'Umum'],
                    ['key' => 'SEA', 'label' => 'SEA'],
                ],
                'categories' => ['Ruby', 'Kartu Bulanan', 'Kartu Bulanan Premium', 'Lainnya'],
                'keywords' => [
                    'Kartu Bulanan Premium' => ['premium', 'kartu bulanan premium', 'monthly premium'],
                    'Kartu Bulanan' => ['kartu bulanan', 'monthly card', 'monthly pass', 'bulanan'],
                    'Ruby' => ['ruby', 'rubies'],
                ],
            ],
            'honkaistarrail' => [
                'brand' => 'Honkai Star Rail',
                'dynamic_regions' => true,
                'regions' => [],
                'categories' => ['Oneiric Shard', 'All Pack Oneiric Shard', 'Lainnya'],
                'keywords' => [
                    'All Pack Oneiric Shard' => ['all pack', 'allpack', 'oneiric shard pack'],
                    'Oneiric Shard' => ['oneiric shard', 'oneiric', 'shard'],
                ],
            ],
            'genshinimpact' => [
                'brand' => 'Genshin Impact',
                'regions' => [],
                'categories' => ['Genesis Crystals', 'Chronal Nexus', 'Blessing Of The Welkin Moon', 'Lainnya'],
                'keywords' => [
                    'Blessing Of The Welkin Moon' => ['welkin', 'blessing'],
                    'Chronal Nexus' => ['chronal nexus', 'chronal'],
                    'Genesis Crystals' => ['genesis crystal', 'genesis', 'crystal', 'gc'],
                ],
            ],
            'wutheringwaves' => [
                'brand' => 'Wuthering Waves',
                'regions' => [],
                'categories' => ['Lunites', 'Subscription'],
                'keywords' => [
                    'Subscription' => ['subscription', 'lunite subscription', 'monthly'],
                    'Lunites' => ['lunite', 'lunites'],
                ],
            ],
            'honorofkings' => [
                'brand' => 'Honor Of Kings',
                'regions' => [],
                'categories' => ['Tokens', 'Membership'],
                'keywords' => [
                    'Membership' => ['membership', 'member', 'weekly card', 'monthly card', 'prime'],
                    'Tokens' => ['token', 'tokens'],
                ],
            ],
            'arenabreakout' => [
                'brand' => 'Arena Breakout',
                'regions' => [],
                'categories' => ['Bonds', 'Package', 'Hot'],
                'keywords' => [
                    'Bonds' => ['bond', 'bonds'],
                    'Hot' => ['hot', 'hot deal', 'hot offer', 'promo', 'diskon'],
                    'Package' => ['package', 'pack', 'bundle', 'battle pass', 'kotak', 'pilihan', 'percobaan', 'starter'],
                ],
            ],
            'wherewindsmeet' => [
                'brand' => 'Where Winds Meet',
                'regions' => [],
                'categories' => ['Echo Beads', 'Monthly Pass', 'Elite Battle Pass', 'Premium Battle Pass'],
                'keywords' => [
                    'Premium Battle Pass' => ['premium battle pass', 'premium pass'],
                    'Elite Battle Pass' => ['elite battle pass', 'elite pass'],
                    'Monthly Pass' => ['monthly pass', 'monthly card', 'monthly'],
                    'Echo Beads' => ['echo bead', 'echo beads', 'beads'],
                ],
            ],
            'supersus' => [
                'brand' => 'Super Sus',
                'regions' => [],
                'categories' => ['Goldstar', 'Super Pass', 'Super Pass Bundle', 'Weekly Card', 'Monthly Card', 'Super VIP Card'],
                'keywords' => [
                    'Super Pass Bundle' => ['super pass bundle', 'pass bundle'],
                    'Super VIP Card' => ['vip card', 'super vip'],
                    'Super Pass' => ['super pass'],
                    'Weekly Card' => ['weekly card', 'weekly'],
                    'Monthly Card' => ['monthly card', 'monthly'],
                    'Goldstar' => ['goldstar', 'gold star', 'gold'],
                ],
            ],
            'zepeto' => [
                'brand' => 'Zepeto',
                'regions' => [],
                'categories' => ['Zems', 'Coins', 'Premium'],
                'keywords' => [
                    'Premium' => ['premium', 'plus'],
                    'Zems' => ['zem', 'zems'],
                    'Coins' => ['coin', 'coins'],
                ],
            ],
            'aniimo' => [
                'brand' => 'Aniimo',
                'regions' => [],
                'categories' => ['Lumin Crystals', 'Monthly Pass', 'Advanced Companion Handbook', 'Collectors Companion Handbook'],
                'keywords' => [
                    'Advanced Companion Handbook' => ['advanced companion', 'advanced handbook'],
                    'Collectors Companion Handbook' => ['collector', 'collectors', 'collector handbook'],
                    'Monthly Pass' => ['monthly pass', 'monthly card', 'monthly'],
                    'Lumin Crystals' => ['lumin', 'crystal', 'crystals'],
                ],
            ],
            'bloodstrike' => [
                'brand' => 'Blood Strike',
                'regions' => [],
                'categories' => ['Gold'],
                'keywords' => ['Gold' => ['gold']],
            ],
            'callofdutymobile' => [
                'brand' => 'Call Of Duty Mobile',
                'regions' => [],
                'categories' => ['COD Points'],
                'keywords' => ['COD Points' => ['cod point', 'cod points', 'cp']],
            ],
            'tomandjerry' => [
                'brand' => 'Tom And Jerry : Chase',
                'regions' => [],
                'categories' => ['Diamond'],
                'keywords' => ['Diamond' => ['diamond', 'diamonds']],
            ],
            'sausageman' => [
                'brand' => 'Sausage Man',
                'regions' => [],
                'categories' => ['Candies'],
                'keywords' => ['Candies' => ['candy', 'candies', 'candie']],
            ],
            'growtopia' => [
                'brand' => 'Growtopia',
                'regions' => [],
                'categories' => ['Item'],
                'keywords' => ['Item' => ['item', 'items', 'lock', 'diamond lock']],
            ],
        ];
    }
}

if (!function_exists('arb_group_norm')) {
    function arb_group_norm($s) {
        $s = mb_strtolower((string)$s);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}

if (!function_exists('arb_group_game')) {
    /** Cari konfigurasi game dari nama brand katalog. */
    function arb_group_game($brand) {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (arb_catalog_games() as $key => $row) {
                $cache[arb_group_norm($row['brand'])] = $key;
                $cache[arb_group_norm($row['brand'])] = $key;
            }
            // sinonim nama brand di katalog Arbakti
            $alias = [
                'mobile legends bang bang' => 'mobilelegends',
                'mlbb' => 'mobilelegends',
                'free fire max' => 'freefire',
                'pubg' => 'pubgmobile',
                'pubg mobile global' => 'pubgmobile',
                'zenless zone zero' => 'zenlesszonezero',
                'metal slug awakening' => 'metalslug',
                'metal slug' => 'metalslug',
                'honkai star rail' => 'honkaistarrail',
                'honor of kings' => 'honorofkings',
                'where winds meet' => 'wherewindsmeet',
                'call of duty mobile' => 'callofdutymobile',
                'call of duty' => 'callofdutymobile',
                'tom and jerry chase' => 'tomandjerry',
                'tom jerry chase' => 'tomandjerry',
                'sausage man' => 'sausageman',
                'super sus' => 'supersus',
                'arena breakout' => 'arenabreakout',
                'wuthering waves' => 'wutheringwaves',
                'genshin impact' => 'genshinimpact',
                'honkai star rail' => 'honkaistarrail',
            ];
            foreach ($alias as $name => $key) $cache[arb_group_norm($name)] = $key;
        }
        $n = arb_group_norm($brand);
        if (isset($cache[$n])) {
            $games = arb_catalog_games();
            return $games[$cache[$n]];
        }
        return null;
    }
}

if (!function_exists('arb_group_region_map')) {
    /**
     * Urutan region untuk satu game sesuai daftar resmi.
     * @return array kode => label, atau [] kalau game tanpa multi-region.
     */
    function arb_group_region_map($brand) {
        $game = arb_group_game($brand);
        if (!$game || empty($game['regions'])) return [];
        $out = [];
        foreach ($game['regions'] as $r) $out[$r['key']] = $r['label'];
        return $out;
    }
}

if (!function_exists('arb_group_region_key')) {
    /** Terjemahkan kode deteksi region ke kunci region game. */
    function arb_group_region_key($brand, $code) {
        $game = arb_group_game($brand);
        $code = strtoupper((string)$code);
        if (!$game) return $code;
        $alias = $game['region_alias'] ?? [];
        if (isset($alias[$code])) return $alias[$code];
        return $code;
    }
}

if (!function_exists('arb_group_category')) {
    /**
     * Tentukan kategori satu item. Urutan: kolom category API, lalu kata
     * kunci nama, lalu Lainnya (kalau ada), lalu kategori pertama.
     */
    function arb_group_category($brand, $name, $apiCategory = '') {
        $game = arb_group_game($brand);
        if (!$game) return '';
        $cats = $game['categories'];
        $normCats = [];
        foreach ($cats as $c) $normCats[arb_group_norm($c)] = $c;

        $api = arb_group_norm($apiCategory);
        if ($api !== '' && isset($normCats[$api])) return $normCats[$api];

        $hay = ' ' . arb_group_norm($name) . ' ';

        // Pasangan kategori => daftar frasa, urut dari paling spesifik.
        $map = $game['keywords'] ?? [];
        foreach ($map as $cat => $phrases) {
            if (!in_array($cat, $cats, true)) continue;
            foreach ($phrases as $phrase) {
                $p = arb_group_norm($phrase);
                if ($p === '') continue;
                if (strpos($hay, ' ' . $p . ' ') !== false || strpos($hay, $p) !== false) return $cat;
            }
        }

        // Aturan umum untuk kategori utama mata uang.
        $generic = [
            ['diamond', 'diamonds'],
            ['uc'],
            ['vp'],
            ['point', 'points'],
            ['gc'],
            ['gold'],
            ['coin', 'coins'],
            ['token', 'tokens'],
            ['crystal', 'crystals'],
        ];
        foreach ($generic as $needles) {
            $hit = false;
            foreach ($needles as $needle) {
                if (strpos($hay, ' ' . $needle . ' ') !== false) { $hit = true; break; }
            }
            if (!$hit) continue;
            foreach ($cats as $cat) {
                $c = arb_group_norm($cat);
                foreach ($needles as $needle) {
                    if (strpos($c, $needle) !== false) return $cat;
                }
            }
        }

        if (in_array('Lainnya', $cats, true)) return 'Lainnya';
        return $cats[0];
    }
}

if (!function_exists('arb_group_items')) {
    /**
     * Kelompokkan baris produk menjadi struktur siap render.
     * @return array{regions:array,categories:array,items:array}
     */
    function arb_group_items(array $rows, $priceCol = 'price_buyer') {
        $brand = '';
        foreach ($rows as $row) { $brand = (string)($row['brand'] ?? ''); if ($brand !== '') break; }

        $regionMap = arb_group_region_map($brand);
        $gameCfg = arb_group_game($brand);
        if (empty($regionMap) && !empty($gameCfg['dynamic_regions'])) {
            // Game tanpa daftar resmi: pakai region yang benar-benar ada di katalog.
            $seen = [];
            foreach ($rows as $row) {
                $n = (string)($row['name'] ?? '');
                if ($n === '' || arb_region_is_checker($n)) continue;
                $code = arb_region_from_name($n, $brand);
                if ($code !== '') $seen[$code] = true;
            }
            if (count($seen) > 1) {
                $order = ['UMUM', 'ID', 'MY', 'SG', 'PH', 'TH', 'VN', 'BR', 'RU', 'US', 'EU', 'LATAM', 'SEA', 'TR', 'GL'];
                foreach ($order as $code) {
                    if (isset($seen[$code])) $regionMap[$code] = $code === 'UMUM' ? 'Umum' : arb_region_label($code);
                }
                foreach (array_keys($seen) as $code) {
                    if (!isset($regionMap[$code])) $regionMap[$code] = arb_region_label($code);
                }
            }
        }
        $useRegion = count($regionMap) > 0;

        $game = arb_group_game($brand);
        $catOrder = $game ? $game['categories'] : [];

        $items = [];
        $catsSeen = [];
        $regionsSeen = [];

        foreach ($rows as $row) {
            $name = (string)($row['name'] ?? '');
            if (arb_region_is_checker($name)) continue;

            $price = (float)($row[$priceCol] ?? 0);
            if ($price <= 0) $price = (float)($row['price_buyer'] ?? 0);

            $detected = arb_region_from_name($name, $brand);
            $regionKey = $useRegion ? arb_group_region_key($brand, $detected) : '';
            if ($useRegion && !isset($regionMap[$regionKey])) {
                // Region tak terdaftar di daftar resmi: masukkan ke region pertama.
                $regionKey = array_key_first($regionMap);
            }

            $cat = arb_group_category($brand, $name, (string)($row['category'] ?? ''));
            if ($cat === '') $cat = 'Lainnya';

            $items[] = [
                'id' => (int)($row['id'] ?? 0),
                'sku' => (string)($row['ext_id'] ?? ''),
                'name' => $name,
                'price' => $price,
                'stock' => (int)($row['stock'] ?? 0),
                'note' => (string)($row['note'] ?? ''),
                'region' => $regionKey,
                'category' => $cat,
            ];
            $catsSeen[$cat] = true;
            if ($useRegion) $regionsSeen[$regionKey] = true;
        }

        // Urutan kategori sesuai daftar resmi, lalu sisa tak terduga di akhir.
        $categories = [];
        if ($game && !empty($catOrder)) {
            foreach ($catOrder as $c) $categories[] = $c;
        }
        foreach (array_keys($catsSeen) as $c) {
            if (!in_array($c, $categories, true)) $categories[] = $c;
        }
        $counts = [];
        foreach ($items as $it) {
            $c = (string)$it['category'];
            $counts[$c] = ($counts[$c] ?? 0) + 1;
        }
        foreach ($categories as $c) $counts[$c] = $counts[$c] ?? 0;

        $regions = [];
        foreach ($regionMap as $key => $label) {
            if (!empty($regionsSeen[$key])) $regions[] = ['key' => $key, 'label' => $label];
        }

        return ['regions' => $regions, 'categories' => $categories, 'items' => $items, 'counts' => $counts, 'has_region' => count($regions) > 1];
    }
}
