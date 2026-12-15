<?php
/**
 * ====================================================================
 * ArkPrem - CORE (dual role, dual pricing, persistent reseller session)
 * ====================================================================
 * Dimuat setelah config.php oleh setiap halaman yang membutuhkannya.
 * Semua perubahan database di sini bersifat aditif: tidak ada DROP,
 * TRUNCATE, atau UPDATE yang menghapus data lama.
 * ====================================================================
 */

if (!defined('ARK_CORE_LOADED')) {
    define('ARK_CORE_LOADED', true);
    define('ARK_SCHEMA_VERSION', '5');
    define('ARK_REMEMBER_COOKIE', 'arkprem_remember');
    define('ARK_MODE_COOKIE', 'arkprem_mode');
    define('ARK_REMEMBER_DAYS', 7);
    define('ARK_RESELLER_FORM_TEMPLATE', "FORM PENDAFTARAN ARKPREM PORTAL\n\nSilakan isi data di bawah ini buat dibikinin akun akses ke arkprem.web.id\n\nNama Lengkap / Nama Store(nama display):\nUsername(dipakai untuk login wajib huruf kecil):\nPassword Awal:\nNomor WhatsApp Aktif:");
    define('ARK_MANUAL_ORDER_TEMPLATE', "Halo Admin {web_name}, saya mau order produk Manual Order.\n\nProduk: {produk}\nPaket: {paket}\nJenis: {jenis}\nJumlah: {qty}\nHarga: {harga}\nKupon: {kupon}\nTotal: {total}\n\nMohon dibantu proses ordernya. Terima kasih.");
}

if (session_status() === PHP_SESSION_NONE) {
    @ini_set('session.gc_maxlifetime', (string)(ARK_REMEMBER_DAYS * 86400));
    session_start();
}

// ============================================================
// HELPER DASAR
// ============================================================
if (!function_exists('ark_is_https')) {
    function ark_is_https() {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) return true;
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
        return false;
    }
}

if (!function_exists('ark_settings')) {
    function ark_settings($fresh = false) {
        global $conn, $settings;
        static $cache = null;
        if ($fresh || $cache === null) {
            $cache = [];
            try {
                $q = mysqli_query($conn, "SELECT setting_key, setting_value FROM settings");
                if ($q) {
                    while ($r = mysqli_fetch_assoc($q)) {
                        $cache[$r['setting_key']] = $r['setting_value'];
                    }
                }
            } catch (Throwable $e) {
                error_log('ark_settings: ' . $e->getMessage());
            }
            if (is_array($settings)) {
                $cache = array_merge($settings, $cache);
            }
            $settings = $cache;
        }
        return $cache;
    }
}

if (!function_exists('ark_setting')) {
    function ark_setting($key, $default = null) {
        $s = ark_settings();
        return (isset($s[$key]) && $s[$key] !== '') ? $s[$key] : $default;
    }
}

if (!function_exists('ark_save_setting')) {
    function ark_save_setting($key, $value) {
        global $conn;
        $k = mysqli_real_escape_string($conn, $key);
        $v = mysqli_real_escape_string($conn, (string)$value);
        $q = mysqli_query($conn, "SELECT id FROM settings WHERE setting_key='$k' LIMIT 1");
        if ($q && mysqli_num_rows($q) > 0) {
            mysqli_query($conn, "UPDATE settings SET setting_value='$v' WHERE setting_key='$k'");
        } else {
            mysqli_query($conn, "INSERT INTO settings (setting_key, setting_value) VALUES ('$k', '$v')");
        }
        ark_settings(true);
    }
}

if (!function_exists('ark_wa_digits')) {
    function ark_wa_digits($number) {
        $n = preg_replace('/\D+/', '', (string)$number);
        if ($n === '') return '';
        if (substr($n, 0, 1) === '0') return '62' . substr($n, 1);
        if (substr($n, 0, 1) === '8') return '62' . $n;
        return $n;
    }
}

if (!function_exists('ark_wa_normalize')) {
    /**
     * Nomor WhatsApp selalu disimpan dalam bentuk 62xxxxxxxxx.
     * Awalan 0, 62, +62, spasi, dan tanda hubung dibuang lebih dulu, jadi
     * ketikan "0812-3456-7890" maupun "+62 812 3456 7890" berakhir sama.
     */
    function ark_wa_normalize($number) {
        $n = preg_replace('/\D+/', '', (string)$number);
        if ($n === '') return '';
        while (substr($n, 0, 2) === '62') $n = substr($n, 2);
        while (substr($n, 0, 1) === '0') $n = substr($n, 1);
        if ($n === '') return '';
        // Nomor nasional Indonesia wajar 8-14 digit setelah 62.
        if (strlen($n) < 8 || strlen($n) > 14) return '';
        return '62' . $n;
    }
}

if (!function_exists('ark_wa_display')) {
    /** Bentuk +62 812-3456-7890 untuk ditampilkan. */
    function ark_wa_display($number) {
        $n = ark_wa_normalize($number);
        if ($n === '') return '';
        $rest = substr($n, 2);
        if (strlen($rest) >= 9) return '+62 ' . substr($rest, 0, 3) . '-' . substr($rest, 3, 4) . '-' . substr($rest, 7);
        return '+62 ' . $rest;
    }
}

if (!function_exists('ark_wa_mask')) {
    /** Sensor tengah nomor untuk halaman publik. */
    function ark_wa_mask($number) {
        $n = ark_wa_normalize($number);
        if ($n === '') return '';
        $dot = "\u{2022}";
        if (strlen($n) <= 6) return substr($n, 0, 2) . str_repeat($dot, 3);
        return substr($n, 0, 4) . str_repeat($dot, max(2, strlen($n) - 7)) . substr($n, -3);
    }
}

if (!function_exists('ark_target_mask')) {
    /** Sensor sebagian ID tujuan atau data akun di hasil pencarian publik. */
    function ark_target_mask($text, $keep = 4) {
        $t = trim((string)$text);
        if ($t === '') return '';
        $dot = "\u{2022}";
        $lines = preg_split('/[\r\n]+/', $t) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $len = mb_strlen($line);
            if ($len <= $keep + 2) {
                $out[] = mb_substr($line, 0, 1) . str_repeat($dot, max(1, $len - 1));
            } else {
                $out[] = mb_substr($line, 0, $keep) . str_repeat($dot, min(10, $len - $keep));
            }
        }
        return implode(" \u{00B7} ", array_slice($out, 0, 2));
    }
}

if (!function_exists('ark_trx_status')) {
    /** Pasangan label status pembayaran dan proses untuk halaman cek pesanan. */
    function ark_trx_status($status, $supplier = '') {
        $status = strtoupper(trim((string)$status));
        $s = strtolower(trim((string)$supplier));
        $pay = [
            'WAITING' => ['Menunggu pembayaran', 'warn'],
            'PAID' => ['Sudah dibayar', 'ok'],
            'PROCESSING' => ['Diproses', 'ok'],
            'COMPLETED' => ['Selesai', 'ok'],
            'FAILED' => ['Gagal / refund', 'bad'],
        ][$status] ?? ['Status tidak dikenal', 'warn'];

        $proc = 'Menunggu pembayaran';
        $tone = 'warn';
        if (in_array($s, ['sukses', 'success', 'completed'], true)) { $proc = 'Pesanan selesai'; $tone = 'ok'; }
        elseif (in_array($s, ['gagal', 'failed', 'cancel', 'canceled', 'cancelled'], true)) { $proc = 'Pesanan gagal'; $tone = 'bad'; }
        elseif ($status === 'FAILED') { $proc = 'Pesanan gagal'; $tone = 'bad'; }
        elseif ($status === 'COMPLETED') { $proc = 'Pesanan selesai'; $tone = 'ok'; }
        elseif (in_array($status, ['PAID', 'PROCESSING'], true)) { $proc = 'Sedang diproses'; $tone = 'ok'; }
        return ['pay' => $pay[0], 'pay_tone' => $pay[1], 'process' => $proc, 'process_tone' => $tone];
    }
}

if (!function_exists('ark_manual_products_for')) {
    /**
     * Produk manual yang ditugaskan ke satu halaman layanan.
     * Produk lama tanpa penempatan dianggap milik botwa.
     */
    function ark_manual_products_for($placement) {
        global $conn;
        if (!$conn) return [];
        $p = mysqli_real_escape_string($conn, (string)$placement);
        $rows = [];
        try {
            $where = "order_type='manual' AND status='available' AND (manual_placement='$p' OR manual_placement='all'";
            if ($placement === 'botwa') $where .= " OR manual_placement=''";
            $where .= ")";
            $q = mysqli_query($conn, "SELECT * FROM services WHERE $where ORDER BY id ASC");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
            }
        } catch (Throwable $e) {
            // Kolom manual_placement bisa tertinggal di server yang migrasinya
            // dilewati. Halaman publik tidak boleh mati karena itu.
            error_log('ark_manual_products_for: ' . $e->getMessage());
            $rows = [];
        }
        return $rows;
    }
}

if (!function_exists('ark_service_registry')) {
    /**
     * Satu sumber daftar layanan publik. Dipakai form produk manual dan
     * halaman publik. Entri tambahan bisa dimasukkan lewat pengaturan
     * ark_service_registry_extra tanpa mengubah kode.
     */
    function ark_service_registry() {
        $base = [
            'appspremium' => ['name' => 'Akun Premium', 'href' => 'appspremium.php', 'file' => 'appspremium.php'],
            'topup' => ['name' => 'Top Up Game', 'href' => 'topup.php', 'file' => 'topup.php'],
            'sosmed' => ['name' => 'Sosmed Booster', 'href' => 'sosmed.php', 'file' => 'sosmed.php'],
            'botwa' => ['name' => 'Bot WA & Telegram', 'href' => 'botwa.php', 'file' => 'botwa.php'],
        ];
        $out = [];
        foreach ($base as $key => $row) {
            $out[$key] = [
                'name' => $row['name'],
                'href' => $row['href'],
                'active' => is_file(__DIR__ . '/' . $row['file']),
            ];
        }
        $raw = trim((string)ark_setting('ark_service_registry_extra', ''));
        if ($raw !== '') {
            $extra = json_decode($raw, true);
            if (is_array($extra)) {
                foreach ($extra as $key => $row) {
                    $key = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', (string)$key));
                    if ($key === '' || isset($out[$key])) continue;
                    if (is_string($row)) $row = ['name' => $row, 'href' => $row];
                    if (!is_array($row)) continue;
                    $name = trim((string)($row['name'] ?? ''));
                    $href = trim((string)($row['href'] ?? ''));
                    if ($name === '' || $href === '') continue;
                    $out[$key] = ['name' => $name, 'href' => $href, 'active' => true];
                }
            }
        }
        return $out;
    }
}

if (!function_exists('ark_service_label')) {
    function ark_service_label($key) {
        $reg = ark_service_registry();
        return $reg[$key]['name'] ?? 'Semua Halaman Layanan';
    }
}

if (!function_exists('ark_arbakti_pricing')) {
    /** Konfigurasi harga tiga lapis untuk produk Arbakti. */
    function ark_arbakti_pricing() {
        $int = static function ($key, $default) {
            $v = ark_setting($key, null);
            return $v === null ? $default : (float)$v;
        };
        $rules = [];
        $raw = trim((string)ark_setting('arbakti_brand_rules', ''));
        if ($raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                foreach ($dec as $k => $row) {
                    if (!is_array($row)) continue;
                    $rules[(string)$k] = [
                        'reseller' => isset($row['reseller']) ? (float)$row['reseller'] : null,
                        'buyer' => isset($row['buyer']) ? (float)$row['buyer'] : null,
                    ];
                }
            }
        }
        return [
            'topup' => ['reseller' => $int('arbakti_markup_topup_reseller', 15), 'buyer' => $int('arbakti_markup_topup_buyer', 30)],
            'sosmed' => ['reseller' => $int('arbakti_markup_sosmed_reseller', 12), 'buyer' => $int('arbakti_markup_sosmed_buyer', 20)],
            'round' => (string)ark_setting('arbakti_round_topup', 'none'),
            'rules' => $rules,
        ];
    }
}

if (!function_exists('ark_price_round')) {
    function ark_price_round($value, $mode) {
        $v = (float)$value;
        $step = (int)$mode;
        if ($step <= 1) return $v;
        return ceil($v / $step) * $step;
    }
}

if (!function_exists('ark_arbakti_prices')) {
    /**
     * Harga jual satu produk Arbakti.
     * Urutan prioritas: override item, aturan brand, lalu global default.
     * @return array{reseller:float,buyer:float,source:string}
     */
    function ark_arbakti_prices($source, $brand, $modal, array $override = []) {
        $p = ark_arbakti_pricing();
        $src = $source === 'sosmed' ? 'sosmed' : 'topup';
        $modal = (float)$modal;

        $res = isset($override['reseller']) && $override['reseller'] !== null && (float)$override['reseller'] > 0
            ? (float)$override['reseller'] : null;
        $buy = isset($override['buyer']) && $override['buyer'] !== null && (float)$override['buyer'] > 0
            ? (float)$override['buyer'] : null;
        $from = 'item';
        if ($res === null || $buy === null) {
            $key = strtoupper(trim((string)$brand));
            $rule = $p['rules'][$key] ?? null;
            if ($rule) {
                if ($res === null && isset($rule['reseller']) && $rule['reseller'] !== null) { $res = (float)$rule['reseller']; $from = 'brand'; }
                if ($buy === null && isset($rule['buyer']) && $rule['buyer'] !== null) { $buy = (float)$rule['buyer']; $from = 'brand'; }
            }
        }
        if ($res === null) { $res = (float)$p[$src]['reseller']; $from = 'global'; }
        if ($buy === null) { $buy = (float)$p[$src]['buyer']; $from = 'global'; }

        // Markup selalu berupa persen (contoh: 1 berarti 1%, 15 berarti 15%).
        $apply = static function ($base, $markup) {
            $rate = ((float)$markup) / 100;
            return $base * (1 + $rate);
        };
        $resVal = $apply($modal, $res);
        $buyVal = $apply($modal, $buy);

        // Pembulatan hanya untuk Top Up Game.
        if ($src === 'topup' && $p['round'] !== 'none') {
            $resVal = ark_price_round($resVal, $p['round']);
            $buyVal = ark_price_round($buyVal, $p['round']);
        }

        // Safeguard: harga jual HARUS >= modal (tidak boleh rugi)
        if ($resVal < $modal) $resVal = ceil($modal * 1.05); // minimal +5%
        if ($buyVal < $modal) $buyVal = ceil($modal * 1.10); // minimal +10%
        if ($buyVal < $resVal) $buyVal = ceil($resVal * 1.05); // buyer > reseller

        return ['reseller' => $resVal, 'buyer' => $buyVal, 'source' => $from];
    }
}

if (!function_exists('ark_trx_profit')) {
    /** Hitung modal, profit, dan pastikan tidak negatif berlebihan. */
    function ark_trx_profit($amount, $cost) {
        $a = (float)$amount;
        $c = (float)$cost;
        if ($c < 0) $c = 0;
        return ['cost' => $c, 'profit' => $a - $c];
    }
}

if (!function_exists('ark_admin_wa')) {
    function ark_admin_wa() {
        return ark_wa_digits(ark_setting('nomor_admin', ''));
    }
}

if (!function_exists('ark_wa_link')) {
    function ark_wa_link($message = '', $number = null) {
        $n = ark_wa_digits($number === null ? ark_setting('nomor_admin', '') : $number);
        if ($n === '') return '';
        $url = 'https://wa.me/' . $n;
        if ($message !== '') $url .= '?text=' . rawurlencode($message);
        return $url;
    }
}

if (!function_exists('ark_format_wa')) {
    function ark_format_wa($number) {
        $n = ark_wa_digits($number);
        if ($n === '') return '';
        if (substr($n, 0, 2) === '62') {
            $rest = substr($n, 2);
            if (strlen($rest) >= 9) {
                return '+62 ' . substr($rest, 0, 3) . '-' . substr($rest, 3, 4) . (strlen($rest) > 7 ? '-' . substr($rest, 7) : '');
            }
            return '+62 ' . $rest;
        }
        return '+' . $n;
    }
}

if (!function_exists('ark_rupiah')) {
    function ark_rupiah($n) {
        return 'Rp ' . number_format((float)$n, 0, ',', '.');
    }
}

if (!function_exists('ark_week_bounds')) {
    /**
     * Rentang minggu berjalan: Senin 00:00 sampai Senin berikutnya, zona Asia/Jakarta.
     * Dipakai tracker target penjualan mingguan reseller.
     */
    function ark_week_bounds() {
        $tz = new DateTimeZone('Asia/Jakarta');
        $now = new DateTime('now', $tz);
        $start = (clone $now)->modify('-' . ((int)$now->format('N') - 1) . ' days')->setTime(0, 0, 0);
        $end = (clone $start)->modify('+7 days');
        return [$start, $end];
    }
}

if (!function_exists('ark_week_label')) {
    function ark_week_label(DateTime $start) {
        $bulan = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $akhir = (clone $start)->modify('+6 days');
        if ($start->format('n') !== $akhir->format('n')) {
            $rentang = $start->format('j') . ' ' . $bulan[(int)$start->format('n')] . ' - ' . $akhir->format('j') . ' ' . $bulan[(int)$akhir->format('n')];
        } else {
            $rentang = $start->format('j') . ' - ' . $akhir->format('j') . ' ' . $bulan[(int)$start->format('n')];
        }
        return $rentang . ' ' . $akhir->format('Y');
    }
}

if (!function_exists('ark_weekly_exempt_ids')) {
    /**
     * ID reseller yang dikecualikan dari aturan target mingguan.
     * Disimpan sebagai CSV di setting reseller_weekly_exempt.
     */
    function ark_weekly_exempt_ids() {
        $raw = (string)ark_setting('reseller_weekly_exempt', '');
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int)trim($part);
            if ($id > 0) $ids[$id] = true;
        }
        return $ids;
    }
}

// ============================================================
// MIGRASI ADITIF (aman untuk data lama)
// ============================================================
if (!function_exists('ark_column_exists')) {
    function ark_column_exists($table, $column) {
        global $conn;
        $t = str_replace('`', '', $table);
        $c = mysqli_real_escape_string($conn, $column);
        try {
            $q = mysqli_query($conn, "SHOW COLUMNS FROM `$t` LIKE '$c'");
        } catch (Throwable $e) {
            return false;
        }
        return ($q && mysqli_num_rows($q) > 0);
    }
}

if (!function_exists('ark_add_column')) {
    function ark_add_column($table, $column, $definition) {
        global $conn;
        if (ark_column_exists($table, $column)) return;
        try {
            mysqli_query($conn, "ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            // MariaDB membolehkan label ENUM duplikat, MySQL menolaknya.
            // Normalisasi sekali lalu ulangi ALTER yang sama.
            if (stripos($msg, 'duplicated value') !== false || stripos($msg, 'ENUM') !== false) {
                if ($table === 'services') ark_normalize_enum('services', 'status', "ENUM('available','unavailable','') DEFAULT 'available'");
                if ($table === 'transactions') ark_normalize_enum('transactions', 'status', "ENUM('WAITING','PAID','PROCESSING','COMPLETED','FAILED') DEFAULT 'WAITING'");
                try {
                    mysqli_query($conn, "ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                    return;
                } catch (Throwable $e2) {
                    $msg = $e2->getMessage();
                }
            }
            error_log("ark_add_column $table.$column: " . $msg);
        }
    }
}

if (!function_exists('ark_normalize_enum')) {
    function ark_normalize_enum($table, $column, $definition) {
        global $conn;
        try {
            mysqli_query($conn, "ALTER TABLE `$table` MODIFY COLUMN `$column` $definition");
        } catch (Throwable $e) {
            error_log("ark_normalize_enum $table.$column: " . $e->getMessage());
        }
    }
}

if (!function_exists('ark_migrate')) {
    function ark_migrate() {
        global $conn;
        if (!$conn) return;

        $current = ark_setting('ark_schema_version', '0');
        if ($current === ARK_SCHEMA_VERSION) return;

        // --- paket ganda dan galeri foto untuk produk manual ---
        try {
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS service_packages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                service_id INT NOT NULL,
                name VARCHAR(255) NOT NULL,
                price_reseller DOUBLE NOT NULL DEFAULT 0,
                price_buyer DOUBLE NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_service (service_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS service_images (
                id INT AUTO_INCREMENT PRIMARY KEY,
                service_id INT NOT NULL,
                file_path VARCHAR(255) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_service (service_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('ark_migrate manual tables: ' . $e->getMessage());
        }

        // --- produk: tipe order, harga ganda, stok manual ---
        ark_add_column('services', 'order_type', "VARCHAR(20) NOT NULL DEFAULT 'automatic'");
        ark_add_column('services', 'price_reseller', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('services', 'price_buyer', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('services', 'stock', "INT NOT NULL DEFAULT 0");
        // Halaman tempat produk manual ditampilkan (key dari ark_service_registry).
        ark_add_column('services', 'manual_placement', "VARCHAR(64) NOT NULL DEFAULT ''");

        // --- transaksi: snapshot produk, role pembeli, jenis order ---
        ark_add_column('transactions', 'product_name', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('transactions', 'package_name', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('transactions', 'role_type', "VARCHAR(20) NOT NULL DEFAULT 'reseller'");
        ark_add_column('transactions', 'order_kind', "VARCHAR(20) NOT NULL DEFAULT 'automatic'");

        // --- reseller: token sesi persisten ---
        ark_add_column('resellers', 'remember_selector', "VARCHAR(64) NULL DEFAULT NULL");
        ark_add_column('resellers', 'remember_hash', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('resellers', 'remember_expires', "DATETIME NULL DEFAULT NULL");
        ark_add_column('resellers', 'last_login_at', "DATETIME NULL DEFAULT NULL");


        // Harga manual lama adalah harga reseller. Pertahankan nilainya.
        try {
            mysqli_query($conn, "UPDATE services SET price_reseller = price_jual
                                  WHERE price_reseller IS NULL AND price_jual > 0 AND order_type <> 'manual'");
            mysqli_query($conn, "UPDATE services SET order_type='automatic' WHERE order_type IS NULL OR order_type=''");
        } catch (Throwable $e) {
            error_log('ark_migrate backfill services: ' . $e->getMessage());
        }

        // Pindahkan paket lama produk manual (kolom description) ke tabel paket.
        try {
            $q_manual = mysqli_query($conn, "SELECT id, name, description, price_reseller, price_buyer, price_jual
                                             FROM services WHERE order_type='manual'");
            if ($q_manual) {
                while ($s = mysqli_fetch_assoc($q_manual)) {
                    $sid = (int)$s['id'];
                    $count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM service_packages WHERE service_id='$sid'"));
                    if ((int)($count['c'] ?? 0) > 0) continue;

                    $package_name = trim((string)$s['description']);
                    if ($package_name === '') $package_name = trim((string)$s['name']);
                    $pr = (float)$s['price_reseller'] > 0 ? (float)$s['price_reseller'] : (float)$s['price_jual'];
                    $pb = (float)$s['price_buyer'] > 0 ? (float)$s['price_buyer'] : (float)$s['price_jual'];

                    $nm = mysqli_real_escape_string($conn, $package_name);
                    mysqli_query($conn, "INSERT INTO service_packages (service_id, name, price_reseller, price_buyer, sort_order)
                                         VALUES ('$sid', '$nm', '$pr', '$pb', 0)");
                    mysqli_query($conn, "UPDATE services SET description='' WHERE id='$sid'");
                }
            }
        } catch (Throwable $e) {
            error_log('ark_migrate manual packages: ' . $e->getMessage());
        }

        // Order lama tanpa reseller adalah pembeli umum.
        try {
            mysqli_query($conn, "UPDATE transactions SET role_type='buyer'
                                  WHERE reseller_id IS NULL AND (role_type IS NULL OR role_type='reseller')");
        } catch (Throwable $e) {
            error_log('ark_migrate backfill transactions: ' . $e->getMessage());
        }

        $defaults = [
                'markup_reseller'       => ark_setting('profit_markup', '50'),
                'markup_type_reseller'  => ark_setting('markup_type', 'percent'),
                'markup_buyer'          => '20',
                'markup_type_buyer'     => 'percent',
                'reseller_term_1_title' => 'Target Penjualan dan Evaluasi Keaktifan',
                'reseller_term_1_body'  => 'Reseller wajib memenuhi target penjualan minimal 5 transaksi per minggu. Evaluasi dilakukan secara berkala, dan apabila akun tidak mencapai target selama 2 minggu berturut-turut tanpa konfirmasi yang jelas kepada admin, status akun akan diturunkan kembali menjadi akun Buyer reguler.',
                'reseller_term_2_title' => 'Kerahasiaan Harga Modal dan Akses Akun',
                'reseller_term_2_body'  => 'Reseller dilarang keras menyebarluaskan tangkapan layar maupun daftar harga modal ArkPrem ke publik, serta dilarang membagikan atau meminjamkan akses login portal kepada pihak lain. Pelanggaran atas ketentuan ini akan dikenakan sanksi pemblokiran akun permanen.',
                'reseller_term_3_title' => 'Tanggung Jawab Layanan dan Prosedur Klaim Garansi',
                'reseller_term_3_body'  => 'Reseller wajib memberikan edukasi dasar kepada pembelinya terkait aturan penggunaan akun (seperti larangan mengubah email atau kata sandi). Setiap pengajuan klaim garansi wajib menyertakan ID Invoice resmi ArkPrem beserta bukti tangkapan layar atau rekaman layar kendala yang valid.',
                'reseller_term_4_title' => 'Kebijakan Transaksi Final',
                'reseller_term_4_body'  => 'Seluruh pesanan yang telah berhasil dibayar dan diproses oleh sistem otomatis bersifat final serta tidak dapat dibatalkan atau diajukan pengembalian dana akibat kesalahan pemilihan paket oleh reseller maupun pembatalan sepihak dari pembeli.',
                'wa_template_reseller_join' => ARK_RESELLER_FORM_TEMPLATE,
                'wa_template_manual_order'  => ARK_MANUAL_ORDER_TEMPLATE,
            ];

        try {
            foreach ($defaults as $key => $val) {
                $exists = mysqli_query($conn, "SELECT id FROM settings WHERE setting_key='" . mysqli_real_escape_string($conn, $key) . "' LIMIT 1");
                if (!$exists || mysqli_num_rows($exists) === 0) {
                    $k = mysqli_real_escape_string($conn, $key);
                    $v = mysqli_real_escape_string($conn, $val);
                    mysqli_query($conn, "INSERT INTO settings (setting_key, setting_value) VALUES ('$k', '$v')");
                }
            }

            // Template pendaftaran reseller versi baru: format formulir siap kirim.
            if (trim((string)ark_setting('wa_template_reseller_join', '')) !== trim(ARK_RESELLER_FORM_TEMPLATE)) {
                ark_save_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE);
            }

            // Template order manual versi baru: sertakan jumlah, kupon, dan total.
            $old_manual_template = "Halo Admin {web_name}, saya mau order produk Manual Order.\n\nProduk: {produk}\nPaket: {paket}\nRole: {role}\nHarga: {harga}\n\nMohon dibantu proses ordernya. Terima kasih.";
            $current_manual_template = trim((string)ark_setting('wa_template_manual_order', ''));
            if ($current_manual_template === '' || $current_manual_template === trim($old_manual_template)) {
                ark_save_setting('wa_template_manual_order', ARK_MANUAL_ORDER_TEMPLATE);
            }

            // Tandai versi hanya kalau semua kolom wajib sudah benar-benar ada.
            $required = [
                'services'     => ['order_type', 'price_reseller', 'price_buyer', 'stock'],
                'transactions' => ['product_name', 'package_name', 'role_type', 'order_kind'],
                'resellers'    => ['remember_selector', 'remember_hash', 'remember_expires'],
            ];
            $complete = true;
            foreach ($required as $table => $columns) {
                foreach ($columns as $column) {
                    if (!ark_column_exists($table, $column)) {
                        $complete = false;
                        break 2;
                    }
                }
            }
            if ($complete) {
                ark_save_setting('ark_schema_version', ARK_SCHEMA_VERSION);
                ark_settings(true);
            }
        } catch (Throwable $e) {
            error_log('ark_migrate defaults: ' . $e->getMessage());
        }
    }
}

// ============================================================
// SESI RESELLER PERSISTEN (cookie HttpOnly + SameSite=Lax + token DB)
// ============================================================
if (!function_exists('ark_fetch_reseller')) {
    function ark_fetch_reseller($id) {
        global $conn;
        $id = (int)$id;
        if ($id < 1) return null;
        try {
            $q = mysqli_query($conn, "SELECT id, name, username, whatsapp, status FROM resellers WHERE id='$id' LIMIT 1");
            if ($q) {
                $row = mysqli_fetch_assoc($q);
                if ($row) return $row;
            }
        } catch (Throwable $e) {
            error_log('ark_fetch_reseller: ' . $e->getMessage());
        }
        return null;
    }
}

if (!function_exists('ark_cookie_set')) {
    function ark_cookie_set($name, $value, $days, $http_only = true) {
        $options = [
            'expires'  => time() + ($days * 86400),
            'path'     => '/',
            'secure'   => ark_is_https(),
            'httponly' => $http_only,
            'samesite' => 'Lax',
        ];
        if (PHP_VERSION_ID >= 70300) {
            setcookie($name, $value, $options);
        } else {
            setcookie($name, $value, $options['expires'], '/; samesite=Lax', '', $options['secure'], $http_only);
        }
        $_COOKIE[$name] = $value;
    }
}

if (!function_exists('ark_cookie_clear')) {
    function ark_cookie_clear($name) {
        setcookie($name, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => ark_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[$name]);
    }
}

if (!function_exists('ark_remember_issue')) {
    function ark_remember_issue($reseller_id) {
        global $conn;
        $reseller_id = (int)$reseller_id;
        if ($reseller_id < 1) return;
        try {
            $selector = bin2hex(random_bytes(12));
            $validator = bin2hex(random_bytes(32));
            $hash = hash('sha256', $validator);
            $expires = date('Y-m-d H:i:s', time() + (ARK_REMEMBER_DAYS * 86400));
            $s = mysqli_real_escape_string($conn, $selector);
            $h = mysqli_real_escape_string($conn, $hash);
            mysqli_query($conn, "UPDATE resellers SET remember_selector='$s', remember_hash='$h', remember_expires='$expires', last_login_at=NOW() WHERE id='$reseller_id'");
            ark_cookie_set(ARK_REMEMBER_COOKIE, $selector . ':' . $validator, ARK_REMEMBER_DAYS);
        } catch (Throwable $e) {
            error_log('ark_remember_issue: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ark_remember_clear')) {
    function ark_remember_clear() {
        global $conn;
        $sel = $_COOKIE[ARK_REMEMBER_COOKIE] ?? '';
        if (is_string($sel) && strpos($sel, ':') !== false) {
            $selector = explode(':', $sel, 2)[0];
            $s = mysqli_real_escape_string($conn, $selector);
            try {
                mysqli_query($conn, "UPDATE resellers SET remember_selector=NULL, remember_hash=NULL, remember_expires=NULL WHERE remember_selector='$s'");
            } catch (Throwable $e) {
                error_log('ark_remember_clear: ' . $e->getMessage());
            }
        }
        if (!empty($_SESSION['reseller_id'])) {
            $id = (int)$_SESSION['reseller_id'];
            try {
                mysqli_query($conn, "UPDATE resellers SET remember_selector=NULL, remember_hash=NULL, remember_expires=NULL WHERE id='$id'");
            } catch (Throwable $e) {
                error_log('ark_remember_clear session: ' . $e->getMessage());
            }
        }
        ark_cookie_clear(ARK_REMEMBER_COOKIE);
    }
}

if (!function_exists('ark_remember_login')) {
    function ark_remember_login() {
        global $conn;
        $raw = $_COOKIE[ARK_REMEMBER_COOKIE] ?? '';
        if (!is_string($raw) || strpos($raw, ':') === false) return null;
        list($selector, $validator) = explode(':', $raw, 2);
        if ($selector === '' || $validator === '') return null;
        $s = mysqli_real_escape_string($conn, $selector);
        try {
            $q = mysqli_query($conn, "SELECT id, name, username, whatsapp, status, remember_hash, remember_expires FROM resellers WHERE remember_selector='$s' LIMIT 1");
            if (!$q) return null;
            $row = mysqli_fetch_assoc($q);
            if (!$row) {
                ark_cookie_clear(ARK_REMEMBER_COOKIE);
                return null;
            }
            $valid = hash_equals((string)$row['remember_hash'], hash('sha256', $validator));
            $alive = !empty($row['remember_expires']) && strtotime($row['remember_expires']) > time();
            if (!$valid || !$alive || $row['status'] !== 'active') {
                ark_remember_clear();
                return null;
            }
            // Sliding expiry: perpanjang hanya kalau sisa masa berlaku kurang dari 6 hari.
            if (strtotime($row['remember_expires']) < time() + (ARK_REMEMBER_DAYS - 1) * 86400) {
                $new = date('Y-m-d H:i:s', time() + (ARK_REMEMBER_DAYS * 86400));
                $id = (int)$row['id'];
                mysqli_query($conn, "UPDATE resellers SET remember_expires='$new', last_login_at=NOW() WHERE id='$id'");
            }
            return $row;
        } catch (Throwable $e) {
            error_log('ark_remember_login: ' . $e->getMessage());
        }
        return null;
    }
}

if (!function_exists('ark_login_reseller')) {
    function ark_login_reseller(array $reseller) {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        $_SESSION['reseller_id'] = (int)$reseller['id'];
        $_SESSION['reseller_username'] = $reseller['username'];
        $_SESSION['reseller_name'] = $reseller['name'];
        $_SESSION['ark_login_at'] = time();
        ark_remember_issue((int)$reseller['id']);
    }
}

if (!function_exists('ark_reseller')) {
    function ark_reseller() {
        static $resolved = false;
        static $value = null;
        if ($resolved) return $value;
        $resolved = true;

        $row = null;
        if (!empty($_SESSION['reseller_id'])) {
            $row = ark_fetch_reseller((int)$_SESSION['reseller_id']);
            if ($row && $row['status'] !== 'active') $row = null;
        }
        $from_cookie = false;
        if (!$row) {
            $row = ark_remember_login();
            $from_cookie = (bool)$row;
        }
        if ($row) {
            $lastLogin = !empty($row['last_login']) ? strtotime((string)$row['last_login']) : 0;
            if ($lastLogin === 0 || (time() - $lastLogin) >= 900) {
                global $conn;
                @mysqli_query($conn, "UPDATE resellers SET last_login=NOW() WHERE id=" . (int)$row['id'] . " LIMIT 1");
            }
            if (empty($_SESSION['reseller_id']) || (int)$_SESSION['reseller_id'] !== (int)$row['id']) {
                if ($from_cookie && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                    session_regenerate_id(true);
                }
                $_SESSION['reseller_id'] = (int)$row['id'];
                $_SESSION['reseller_username'] = $row['username'];
                $_SESSION['reseller_name'] = $row['name'];
            }
        } else {
            unset($_SESSION['reseller_id'], $_SESSION['reseller_username'], $_SESSION['reseller_name']);
        }
        $value = $row;
        return $value;
    }
}

if (!function_exists('ark_role')) {
    function ark_role() {
        return ark_reseller() ? 'reseller' : 'buyer';
    }
}

if (!function_exists('ark_role_label')) {
    function ark_role_label($role) {
        return $role === 'reseller' ? 'Reseller' : 'Buyer';
    }
}

if (!function_exists('ark_require_reseller')) {
    function ark_require_reseller($is_ajax = false) {
        $reseller = ark_reseller();
        if ($reseller) return $reseller;

        ark_cookie_clear(ARK_REMEMBER_COOKIE);
        if ($is_ajax) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Sesi berakhir atau Anda belum login. Silakan login kembali.',
                'status'  => 'UNAUTHORIZED',
            ]);
            exit;
        }
        header('Location: login.php');
        exit;
    }
}

// ============================================================
// DUAL PRICING
// ============================================================
if (!function_exists('ark_markup')) {
    function ark_markup($role) {
        $s = ark_settings();
        if ($role === 'reseller') {
            $type = $s['markup_type_reseller'] ?? ($s['markup_type'] ?? 'percent');
            $value = (float)($s['markup_reseller'] ?? ($s['profit_markup'] ?? 0));
        } else {
            $type = $s['markup_type_buyer'] ?? 'percent';
            $value = (float)($s['markup_buyer'] ?? 0);
        }
        return [$type === 'nominal' ? 'nominal' : 'percent', $value];
    }
}

if (!function_exists('ark_auto_price')) {
    function ark_auto_price($modal, $role) {
        $modal = (float)$modal;
        list($type, $value) = ark_markup($role);
        if ($modal <= 0) return 0;
        if ($type === 'nominal') return $modal + $value;
        return $modal + ($modal * ($value / 100));
    }
}

if (!function_exists('ark_markup_on')) {
    function ark_markup_on($base, $role) {
        $base = (float)$base;
        list($type, $value) = ark_markup($role);
        if ($base <= 0) return 0;
        if ($type === 'nominal') return $base + $value;
        return $base + ($base * ($value / 100));
    }
}

if (!function_exists('ark_price_bundle')) {
    /**
     * Hitung harga reseller dan buyer dalam satu langkah.
     * Harga buyer dihitung dari harga reseller efektif supaya margin buyer
     * selalu di atas harga modal reseller, termasuk untuk harga manual lama.
     */
    function ark_price_bundle($modal, $price_reseller = null, $price_buyer = null, $order_type = 'automatic', $legacy_price = 0) {
        $modal = (float)$modal;
        $reseller_manual = (float)$price_reseller;
        $buyer_manual = (float)$price_buyer;

        if ($order_type === 'manual') {
            $reseller = $reseller_manual > 0 ? $reseller_manual : (float)$legacy_price;
            $buyer = $buyer_manual > 0 ? $buyer_manual : $reseller;
            return ['reseller' => $reseller, 'buyer' => $buyer];
        }

        $reseller = $reseller_manual > 0 ? $reseller_manual : ark_auto_price($modal, 'reseller');
        $buyer = $buyer_manual > 0 ? $buyer_manual : ark_markup_on($reseller, 'buyer');

        return ['reseller' => $reseller, 'buyer' => $buyer];
    }
}

if (!function_exists('ark_variant_price')) {
    /**
     * Harga satu varian untuk role tertentu.
     * $row wajib punya kunci: price (modal API), price_reseller, price_buyer, order_type.
     */
    function ark_variant_price(array $row, $role) {
        $bundle = ark_price_bundle(
            (float)($row['price'] ?? 0),
            $row['price_reseller'] ?? null,
            $row['price_buyer'] ?? null,
            ($row['order_type'] ?? 'automatic') === 'manual' ? 'manual' : 'automatic',
            (float)($row['price_jual'] ?? 0)
        );
        return $role === 'reseller' ? $bundle['reseller'] : $bundle['buyer'];
    }
}

if (!function_exists('ark_load_service_overrides')) {
    function ark_load_service_overrides() {
        global $conn;
        static $rows = null;
        if ($rows !== null) return $rows;
        $rows = [];
        try {
            $q = mysqli_query($conn, "SELECT * FROM services");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $rows[(int)$r['id']] = $r;
                }
            }
        } catch (Throwable $e) {
            error_log('ark_load_service_overrides: ' . $e->getMessage());
        }
        return $rows;
    }
}

if (!function_exists('ark_manual_products')) {
    function ark_manual_products() {
        $out = [];
        foreach (ark_load_service_overrides() as $row) {
            if (($row['order_type'] ?? 'automatic') === 'manual') $out[] = $row;
        }
        usort($out, function ($a, $b) {
            return strcasecmp((string)$a['name'], (string)$b['name']);
        });
        return $out;
    }
}

if (!function_exists('ark_service_packages')) {
    function ark_service_packages($service_id) {
        global $conn;
        static $cache = [];
        $id = (int)$service_id;
        if (isset($cache[$id])) return $cache[$id];
        $rows = [];
        try {
            $q = mysqli_query($conn, "SELECT id, name, price_reseller, price_buyer, sort_order
                                      FROM service_packages WHERE service_id='$id'
                                      ORDER BY sort_order ASC, id ASC");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
            }
        } catch (Throwable $e) {
            error_log('ark_service_packages: ' . $e->getMessage());
        }
        $cache[$id] = $rows;
        return $rows;
    }
}

if (!function_exists('ark_service_images')) {
    function ark_service_images($service_id) {
        global $conn;
        static $cache = [];
        $id = (int)$service_id;
        if (isset($cache[$id])) return $cache[$id];
        $rows = [];
        try {
            $q = mysqli_query($conn, "SELECT id, file_path, sort_order
                                      FROM service_images WHERE service_id='$id'
                                      ORDER BY sort_order ASC, id ASC");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
            }
        } catch (Throwable $e) {
            error_log('ark_service_images: ' . $e->getMessage());
        }
        $cache[$id] = $rows;
        return $rows;
    }
}

if (!function_exists('ark_manual_catalog')) {
    function ark_manual_catalog() {
        $out = [];
        foreach (ark_manual_products() as $row) {
            $sid = (int)$row['id'];
            $packages = ark_service_packages($sid);
            if (empty($packages)) {
                $packages = [[
                    'id' => $sid,
                    'name' => trim((string)($row['description'] ?? '')) !== '' ? trim((string)$row['description']) : (string)$row['name'],
                    'price_reseller' => (float)($row['price_reseller'] ?? 0) > 0 ? (float)$row['price_reseller'] : (float)($row['price_jual'] ?? 0),
                    'price_buyer' => (float)($row['price_buyer'] ?? 0) > 0 ? (float)$row['price_buyer'] : (float)($row['price_jual'] ?? 0),
                    'sort_order' => 0,
                ]];
            }
            $row['packages'] = $packages;
            $row['images'] = ark_service_images($sid);
            $out[] = $row;
        }
        return $out;
    }
}

// ============================================================
// TEMPLATE WHATSAPP & KETENTUAN RESELLER
// ============================================================
if (!function_exists('ark_wa_fill')) {
    function ark_wa_fill($template, array $vars) {
        $out = (string)$template;
        foreach ($vars as $key => $val) {
            $out = str_replace('{' . $key . '}', (string)$val, $out);
        }
        return $out;
    }
}

if (!function_exists('ark_manual_order_link')) {
    function ark_manual_order_link(array $product, $role, $package = '', $price = 0) {
        $template = ark_setting('wa_template_manual_order', ARK_MANUAL_ORDER_TEMPLATE);
        $role_label = ark_role_label($role);
        $reseller = $role === 'reseller' ? ark_reseller() : null;
        if ($reseller) $role_label .= ' (' . $reseller['username'] . ')';
        $message = ark_wa_fill($template, [
            'web_name' => ark_setting('web_name', 'ArkPrem'),
            'produk'   => $product['name'] ?? '',
            'paket'    => $package !== '' ? $package : '-',
            'role'     => $role_label,
            'harga'    => ark_rupiah($price),
        ]);
        return ark_wa_link($message);
    }
}

if (!function_exists('ark_reseller_terms')) {
    function ark_reseller_terms() {
        $terms = [];
        for ($i = 1; $i <= 4; $i++) {
            $title = ark_setting('reseller_term_' . $i . '_title', '');
            $body = ark_setting('reseller_term_' . $i . '_body', '');
            if ($title === '' && $body === '') continue;
            $terms[] = ['title' => $title, 'body' => $body];
        }
        return $terms;
    }
}

// ============================================================
// PRODUK: LABEL & SNAPSHOT
// ============================================================
if (!function_exists('ark_product_snapshot')) {
    function ark_product_snapshot($name, $package = '') {
        $name = trim((string)$name);
        $package = trim((string)$package);
        if ($name === '') $name = 'Produk';
        if ($package === '' || strcasecmp($package, $name) === 0) {
            return [$name, ''];
        }
        return [$name, $package];
    }
}

if (!function_exists('ark_parse_accounts')) {
    /**
     * Pisahkan account_data transaksi menjadi daftar akun (username + password).
     * Format tersimpan bisa berbeda antar worker, jadi pencocokan per baris.
     */
    function ark_parse_accounts($text) {
        $text = trim((string)$text);
        if ($text === '') return [];

        $lines = preg_split('/\r\n|\r|\n/', $text);
        $rows = [];
        $current = null;

        $flush = function () use (&$rows, &$current) {
            if ($current !== null && ($current['username'] !== '' || $current['password'] !== '')) {
                $rows[] = $current;
            }
            $current = null;
        };

        foreach ($lines as $line) {
            $clean = trim((string)$line);
            if ($clean === '') { $flush(); continue; }

            $len = function_exists('mb_strlen') ? mb_strlen($clean) : strlen($clean);
            if (preg_match('/data\s*akun/i', $clean) && $len <= 40) { $flush(); continue; }

            if (preg_match('/(?:pass(?:word)?|sandi|kata\s*sandi|pw)\s*[:=]\s*(.+)$/iu', $clean, $m)) {
                if ($current !== null && $current['password'] !== '') $flush();
                if ($current === null) $current = ['username' => '', 'password' => ''];
                $current['password'] = trim($m[1]);
                continue;
            }

            if (preg_match('/(?:user(?:name)?|e-?mail|akun)\s*[:=]\s*(.+)$/iu', $clean, $m)) {
                if ($current !== null && $current['username'] !== '') $flush();
                if ($current === null) $current = ['username' => '', 'password' => ''];
                $current['username'] = trim($m[1]);
                continue;
            }
        }
        $flush();

        if (empty($rows)) {
            $rows[] = ['username' => '', 'password' => '', 'raw' => $text];
        }
        return $rows;
    }
}

if (!function_exists('ark_api_product_names')) {
    function ark_api_product_names() {
        static $map = null;
        if ($map !== null) return $map;
        $map = [];
        $res = requestAPI('products', []);
        if (!empty($res['products']) && is_array($res['products'])) {
            foreach ($res['products'] as $p) {
                if (isset($p['id'])) $map[(int)$p['id']] = (string)($p['name'] ?? '');
            }
        }
        return $map;
    }
}

if (!function_exists('ark_product_names_quick')) {
    /**
     * Peta nama produk dari API pusat dengan batas waktu pendek.
     * Dipakai halaman yang butuh nama produk tanpa boleh menggantung lama.
     */
    function ark_product_names_quick($timeout = 5) {
        static $map = null;
        if ($map !== null) return $map;
        $map = [];
        if (!function_exists('curl_init')) return $map;

        $ch = curl_init('https://premku.com/api/products');
        curl_setopt_array($ch, [
            CURLOPT_POST            => 1,
            CURLOPT_POSTFIELDS      => json_encode(['api_key' => defined('API_KEY') ? API_KEY : '']),
            CURLOPT_RETURNTRANSFER  => 1,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_CONNECTTIMEOUT  => max(1, (int)$timeout),
            CURLOPT_TIMEOUT         => max(1, (int)$timeout),
            CURLOPT_HTTPHEADER      => ['Content-Type: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        $res = json_decode((string)$raw, true);
        if (!empty($res['products']) && is_array($res['products'])) {
            foreach ($res['products'] as $p) {
                if (isset($p['id'])) $map[(int)$p['id']] = (string)($p['name'] ?? '');
            }
        }
        return $map;
    }
}

if (!function_exists('ark_resolve_product_name')) {
    function ark_resolve_product_name($service_id, $stored = '', $package = '') {
        $name = trim((string)$stored);
        if ($name === '') {
            $map = ark_api_product_names();
            $name = trim((string)($map[(int)$service_id] ?? ''));
        }
        if ($name === '') $name = 'Produk #' . (int)$service_id;
        $package = trim((string)$package);
        if ($package !== '' && strcasecmp($package, $name) !== 0) {
            return $name . ' - ' . $package;
        }
        return $name;
    }
}

if (!function_exists('ark_order_product_label')) {
    function ark_order_product_label($product_name, $package_name, $qty, $fallback_id = 0) {
        $name = trim((string)$product_name);
        if ($name === '') $name = 'Produk #' . (int)$fallback_id;
        $package = trim((string)$package_name);
        $label = $name;
        if ($package !== '' && strcasecmp($package, $name) !== 0) {
            $label .= ' - ' . $package;
        }
        return $label . ' (x' . max(1, (int)$qty) . ')';
    }
}

// ============================================================
// IDENTITAS RESELLER DI KEPALA HALAMAN
// Satu sumber untuk semua halaman: nama konter (kolom name),
// ukuran pil disalin dari komponen di appspremium.php.
// ============================================================
if (!function_exists('ark_reseller_label')) {
    function ark_reseller_label($row = null) {
        if ($row === null) $row = ark_reseller();
        if (!$row) return '';
        $name = trim((string)($row['name'] ?? ''));
        if ($name !== '') return $name;
        return trim((string)($row['username'] ?? ''));
    }
}

if (!function_exists('ark_head_badge')) {
    /**
     * $variant 'tw' untuk halaman dengan Tailwind dan Font Awesome,
     * 'css' untuk halaman dengan assets/css/app.css. Ukurannya sama.
     */
    function ark_head_badge($variant = 'tw', $row = null) {
        $label = ark_reseller_label($row);
        if ($label === '') return '';
        $safe = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

        if ($variant === 'css') {
            return '<span class="top-user" title="Akun reseller ' . $safe . '">'
                . '<svg viewBox="0 0 576 512" fill="currentColor" aria-hidden="true"><path d="M547.6 103.8L490.3 13.1C485.2 5 476.1 0 466.4 0H109.6C99.9 0 90.8 5 85.7 13.1L28.3 103.8c-29.6 46.8-3.4 111.9 51.9 119.4c4 .5 8.1 .8 12.1 .8c26.1 0 49.3-11.4 65.2-29c15.9 17.6 39.1 29 65.2 29c26.1 0 49.3-11.4 65.2-29c15.9 17.6 39.1 29 65.2 29c26.2 0 49.3-11.4 65.2-29c16 17.6 39.1 29 65.2 29c4.1 0 8.1-.3 12.1-.8c55.5-7.4 81.8-72.5 52.1-119.4zM499.7 254.9l-.1 0c-5.3 .7-10.7 1.1-16.2 1.1c-12.4 0-24.3-1.9-35.4-5.3V384H128V250.6c-11.2 3.5-23.2 5.4-35.6 5.4c-5.5 0-11-.4-16.3-1.1l-.1 0c-4.1-.6-8.1-1.3-12-2.3V384v64c0 35.3 28.7 64 64 64H448c35.3 0 64-28.7 64-64V384 252.6c-4 1-8 1.8-12.3 2.3z"/></svg>'
                . '<b>' . $safe . '</b></span>';
        }

        return '<span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-deepTeal/10 border border-deepTeal/30 text-deepTeal text-[11px] font-bold">'
            . '<i class="fa-solid fa-store text-[10px]" aria-hidden="true"></i>'
            . $safe . '</span>';
    }
}

if (!function_exists('ark_head_riwayat')) {
    function ark_head_riwayat($variant = 'tw') {
        if ($variant === 'css') {
            return '<a class="top-tab" href="riwayat.php" aria-label="Riwayat transaksi">'
                . '<svg viewBox="0 0 512 512" fill="currentColor" aria-hidden="true"><path d="M75 75L41 41C25.9 25.9 0 36.6 0 57.9V168c0 13.3 10.7 24 24 24H134.1c21.4 0 32.1-25.9 17-41l-30.8-30.8C155 85.5 203 64 256 64c106 0 192 86 192 192s-86 192-192 192c-40.8 0-78.6-12.7-109.7-34.4c-14.5-10.1-34.4-6.6-44.6 7.9s-6.6 34.4 7.9 44.6C151.2 495 201.7 512 256 512c141.4 0 256-114.6 256-256S397.4 0 256 0C185.3 0 121.3 28.7 75 75zm181 53c-13.3 0-24 10.7-24 24V256c0 6.4 2.5 12.5 7 17l72 72c9.4 9.4 24.6 9.4 33.9 0s9.4-24.6 0-33.9l-65-65V152c0-13.3-10.7-24-24-24z"/></svg>'
                . '<span class="top-label">Riwayat</span></a>';
        }

        return '<a href="riwayat.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors focus:outline-none">'
            . '<i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i>'
            . '<span class="hidden sm:inline">Riwayat</span></a>';
    }
}

if (!function_exists('ark_asset')) {
    /**
     * URL aset dengan cap versi dari waktu ubah file. Browser HP dan Safari
     * kadang menyimpan CSS/JS lama berhari-hari, jadi cap ini memaksa versi
     * terbaru terpakai tanpa menyuruh pengguna menghapus cache.
     */
    function ark_asset($path) {
        $rel = ltrim((string)$path, '/');
        if ($rel === '') return '';
        $stamp = @filemtime(__DIR__ . '/' . $rel);
        if (!$stamp) return $rel;
        return $rel . (strpos($rel, '?') === false ? '?v=' : '&v=') . $stamp;
    }
}


if (!function_exists('ark_user_error_message')) {
    /** Pesan aman untuk pembeli. Tidak memuat provider, kode, atau detail API. */
    function ark_user_error_message() {
        return 'Pesanan gagal dibuat karena kendala sistem sementara. Silakan coba beberapa saat lagi atau segera hubungi admin.';
    }
}

if (!function_exists('ark_log_system')) {
    /**
     * Simpan detail error asli untuk admin. Pembeli tidak pernah melihat isi ini.
     * $ctx mendukung kunci: provider, event, product, wa, http, extra.
     */
    function ark_log_system($category, $message, array $ctx = [], $level = 'error') {
        global $conn;
        $message = trim((string)$message);
        if ($message === '') $message = 'Tanpa pesan.';
        $category = mb_substr((string)$category, 0, 64);
        $provider = mb_substr((string)($ctx['provider'] ?? ''), 0, 32);
        $event = mb_substr((string)($ctx['event'] ?? ''), 0, 96);
        $product = mb_substr((string)($ctx['product'] ?? ''), 0, 190);
        $wa = mb_substr((string)($ctx['wa'] ?? ''), 0, 32);
        $http = (int)($ctx['http'] ?? 0);
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $extra = $ctx['extra'] ?? [];
        $json = '';
        if (is_array($extra) && !empty($extra)) {
            $clean = [];
            foreach ($extra as $k => $v) {
                if (preg_match('/api.?key|secret|token|password/i', (string)$k)) continue;
                if (is_scalar($v) || $v === null) $clean[$k] = mb_substr((string)$v, 0, 500);
            }
            $json = (string)json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        error_log('[syslog][' . $category . '] ' . $message);
        if (!$conn) return false;
        try {
            $sql = "INSERT INTO system_logs (level, category, provider, event, product, wa, http_code, message, context, ip)
                    VALUES ('" . mysqli_real_escape_string($conn, mb_substr((string)$level, 0, 16)) . "',
                            '" . mysqli_real_escape_string($conn, $category) . "',
                            '" . mysqli_real_escape_string($conn, $provider) . "',
                            '" . mysqli_real_escape_string($conn, $event) . "',
                            '" . mysqli_real_escape_string($conn, $product) . "',
                            '" . mysqli_real_escape_string($conn, $wa) . "',
                            $http,
                            '" . mysqli_real_escape_string($conn, $message) . "',
                            '" . mysqli_real_escape_string($conn, $json) . "',
                            '" . mysqli_real_escape_string($conn, $ip) . "')";
            return (bool)mysqli_query($conn, $sql);
        } catch (Throwable $e) {
            error_log('ark_log_system: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ark_schema_patch')) {
    /**
     * Kolom yang ditambahkan setelah versi skema tersimpan. Dijalankan sekali
     * per penanda supaya server lama tetap ikut punya kolom terbaru.
     */
    function ark_schema_patch() {
        global $conn;
        if (!$conn) return;
        $mark = '2026-12-14-shopee-cols';
        if ((string)ark_setting('ark_schema_patch', '') === $mark) return;

        ark_add_column('services', 'order_type', "VARCHAR(20) NOT NULL DEFAULT 'automatic'");
        ark_add_column('services', 'price_reseller', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('services', 'price_buyer', "DOUBLE NULL DEFAULT NULL");
        ark_add_column('services', 'stock', "INT NOT NULL DEFAULT 0");
        ark_add_column('services', 'manual_placement', "VARCHAR(64) NOT NULL DEFAULT ''");
        ark_add_column('transactions', 'product_name', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('transactions', 'package_name', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('transactions', 'role_type', "VARCHAR(20) NOT NULL DEFAULT 'reseller'");
        ark_add_column('transactions', 'order_kind', "VARCHAR(20) NOT NULL DEFAULT 'automatic'");
        ark_add_column('resellers', 'remember_selector', "VARCHAR(64) NULL DEFAULT NULL");
        ark_add_column('resellers', 'remember_hash', "VARCHAR(255) NULL DEFAULT NULL");
        ark_add_column('resellers', 'remember_expires', "DATETIME NULL DEFAULT NULL");
        ark_add_column('resellers', 'last_login_at', "DATETIME NULL DEFAULT NULL");

        try {
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS shopee_invoices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                trx_local VARCHAR(50) NOT NULL,
                transaction_id VARCHAR(96) NOT NULL DEFAULT '',
                description VARCHAR(200) NOT NULL DEFAULT '',
                base_amount INT NOT NULL DEFAULT 0,
                amount INT NOT NULL DEFAULT 0,
                fee INT NOT NULL DEFAULT 0,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                qr_string TEXT NULL,
                expired_at DATETIME NULL DEFAULT NULL,
                paid_at DATETIME NULL DEFAULT NULL,
                cancelled_at DATETIME NULL DEFAULT NULL,
                callback_url VARCHAR(255) NOT NULL DEFAULT '',
                raw_payload MEDIUMTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_trx (trx_local),
                UNIQUE KEY uniq_tid (transaction_id),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('ark_schema_patch shopee_invoices: ' . $e->getMessage());
        }


        try {
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS system_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                level VARCHAR(16) NOT NULL DEFAULT 'error',
                category VARCHAR(64) NOT NULL DEFAULT '',
                provider VARCHAR(32) NOT NULL DEFAULT '',
                event VARCHAR(96) NOT NULL DEFAULT '',
                product VARCHAR(190) NOT NULL DEFAULT '',
                wa VARCHAR(32) NOT NULL DEFAULT '',
                http_code INT NOT NULL DEFAULT 0,
                message TEXT NULL,
                context MEDIUMTEXT NULL,
                ip VARCHAR(64) NOT NULL DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_created (created_at),
                INDEX idx_category (category)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('ark_schema_patch system_logs: ' . $e->getMessage());
        }

        // Kolom QRIS ShopeePay di transaksi (cermin dari shopee_invoices).
        ark_add_column('transactions', 'shopee_trx_id', "VARCHAR(96) NULL DEFAULT NULL");
        ark_add_column('transactions', 'qr_string', "TEXT NULL DEFAULT NULL");
        ark_add_column('transactions', 'shopee_amount', "INT NULL DEFAULT NULL");
        ark_add_column('transactions', 'shopee_expired_at', "DATETIME NULL DEFAULT NULL");

        ark_save_setting('ark_schema_patch', $mark);
    }
}

// Jalankan migrasi sekali per request, hanya kalau versi belum cocok.
ark_migrate();
// Tambalan kolom yang bisa tertinggal kalau versi skema sudah terlanjur sama.
ark_schema_patch();

if (!function_exists('ark_logout_csrf')) {
    function ark_logout_csrf(): string {
        if (empty($_SESSION['ark_logout_csrf'])) {
            $_SESSION['ark_logout_csrf'] = bin2hex(random_bytes(16));
        }
        return (string)$_SESSION['ark_logout_csrf'];
    }
}
