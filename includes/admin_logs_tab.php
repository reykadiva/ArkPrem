<?php
/**
 * ====================================================================
 * ArkPrem - LOG CENTER TAB (admin.php?tab=logs)
 * ====================================================================
 * Seluruh query + tampilan 5 sub-pill:
 *   error   -> system_logs (log error/API lama, tetap utuh)
 *   auth    -> auth_logs
 *   webhook -> webhook_logs
 *   audit   -> audit_logs
 *   anomaly -> anomaly_logs
 *
 * Syarat: di-require dari admin.php setelah login admin (punya $conn,
 * $_SESSION['admin_logged'], $_SESSION['admin_csrf']).
 * Semua query prepared statement; semua output htmlspecialchars.
 * ====================================================================
 */

if ((string)($_GET['tab'] ?? '') !== 'logs' || !isset($conn) || empty($_SESSION['admin_logged'])) {
    return;
}
if (!function_exists('ark_log_cleanup')) {
    require_once __DIR__ . '/log_center.php';
}

$lcEsc = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$lcCsrf = (string)($_SESSION['admin_csrf'] ?? '');

// --------------------------------------------------------------------
// Aksi manual: bersihkan log lama (wajib CSRF)
// --------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['cleanup_logs'])) {
    if ($lcCsrf !== '' && hash_equals($lcCsrf, (string)($_POST['csrf'] ?? ''))) {
        ark_log_cleanup(true);
        $alert = ['type' => 'success', 'title' => 'Log lama dibersihkan', 'text' => 'Log lebih tua dari masa retensi (60 hari audit/webhook/error, 30 hari anomali) sudah dibersihkan.'];
    } else {
        $alert = ['type' => 'error', 'title' => 'Sesi tidak valid', 'text' => 'Token keamanan tidak cocok. Muat ulang halaman lalu coba lagi.'];
    }
}

// Cleanup probabilistik (1%) HANYA saat admin membuka tab logs.
if ((string)($_GET['tab'] ?? '') === 'logs') {
    ark_log_cleanup();
}

// --------------------------------------------------------------------
// Helper query prepared (fail-safe: tabel belum ada -> error ditangkap)
// --------------------------------------------------------------------
$lcQuery = static function (string $sql, string $types = '', array $params = []) use ($conn): array {
    $out = ['ok' => false, 'rows' => [], 'error' => ''];
    try {
        $stmt = mysqli_prepare($conn, $sql);
        if (!$stmt) {
            $out['error'] = (string)mysqli_error($conn);
            error_log('Log Center query prepare failed: ' . $out['error']);
            return $out;
        }
        $hasTypes = $types !== '';
        $hasParams = count($params) > 0;
        if ($hasTypes && $hasParams) {
            if (strlen($types) !== count($params)) {
                $out['error'] = 'Log Center query parameter types and values do not match.';
                error_log($out['error']);
                mysqli_stmt_close($stmt);
                return $out;
            }
            $refs = [];
            foreach ($params as $i => $v) {
                $refs[$i] = &$params[$i];
            }
            $bindArgs = array_merge([$types], $refs);
            if (!call_user_func_array([$stmt, 'bind_param'], $bindArgs)) {
                $out['error'] = (string)mysqli_stmt_error($stmt);
                error_log('Log Center query bind failed: ' . $out['error']);
                mysqli_stmt_close($stmt);
                return $out;
            }
        } elseif ($hasTypes !== $hasParams) {
            $out['error'] = 'Log Center query parameter types and values do not match.';
            error_log($out['error']);
            mysqli_stmt_close($stmt);
            return $out;
        }
        if (!mysqli_stmt_execute($stmt)) {
            $out['error'] = (string)mysqli_stmt_error($stmt);
            error_log('Log Center query execute failed: ' . $out['error']);
            mysqli_stmt_close($stmt);
            return $out;
        }
        $res = mysqli_stmt_get_result($stmt);
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $out['rows'][] = $row;
            }
            mysqli_free_result($res);
        }
        $out['ok'] = true;
        mysqli_stmt_close($stmt);
    } catch (Throwable $ex) {
        $out['error'] = $ex->getMessage();
        error_log('Log Center query exception: ' . $out['error']);
    }
    return $out;
};

$lcIsMissingTableError = static function (string $err): bool {
    return stripos($err, "doesn't exist") !== false
        || stripos($err, 'Unknown table') !== false
        || stripos($err, 'Base table or view not found') !== false;
};

// --------------------------------------------------------------------
// Helper format waktu WIB + relatif
// --------------------------------------------------------------------
$lcFmtTime = static function ($raw): array {
    $tz = new DateTimeZone('Asia/Jakarta');
    if (!$raw) return ['—', ''];
    try {
        $dt = new DateTimeImmutable((string)$raw, $tz);
    } catch (Throwable $ex) {
        return [(string)$raw, ''];
    }
    $now = new DateTimeImmutable('now', $tz);
    $diff = $now->getTimestamp() - $dt->getTimestamp();
    if ($diff < 0) $diff = 0;
    if ($diff < 60) $rel = 'baru saja';
    elseif ($diff < 3600) $rel = intdiv($diff, 60) . ' mnt lalu';
    elseif ($diff < 86400) $rel = intdiv($diff, 3600) . ' jam lalu';
    elseif ($diff < 86400 * 30) $rel = intdiv($diff, 86400) . ' hari lalu';
    else $rel = '> 30 hari lalu';

    $bln = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $full = $dt->format('d') . ' ' . $bln[(int)$dt->format('n')] . ' ' . $dt->format('Y') . ' · ' . $dt->format('H:i') . ' WIB';
    return [$full, $rel];
};

$lcBadge = static function (string $text, string $tone = 'gray') use ($lcEsc): string {
    $tones = [
        'teal'  => ['#5EEAD4', '#10312A', '#115E59'],
        'amber' => ['#FACC15', '#3F3512', '#713F12'],
        'red'   => ['#FF9B86', '#3A1B1B', '#7F2C22'],
        'gray'  => ['#D4D4D8', '#27272A', '#3F3F46'],
        'blue'  => ['#93C5FD', '#172554', '#1E3A8A'],
        'purple' => ['#D8B4FE', '#2A1D38', '#6B4A8A'],
    ];
    $t = $tones[$tone] ?? $tones['gray'];
    return '<span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:800;line-height:1.55;white-space:nowrap;border:1px solid ' . $t[2] . ';background:' . $t[1] . ';color:' . $t[0] . ';">' . $lcEsc($text) . '</span>';
};

$lcShort = static function ($s, int $n = 64): string {
    $s = (string)($s ?? '');
    if ($s === '') return '';
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
};

$lcPrettyPayload = static function ($raw) {
    if (!is_string($raw) || trim($raw) === '') return '(tidak ada payload)';
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $decoded = ark_censor_sensitive($decoded);
        return (string)json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return ark_censor_text((string)$raw);
};

$lcDetailAttr = static function (array $detail) use ($lcEsc): string {
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    $json = json_encode($detail, $flags);
    return $lcEsc($json === false ? '{}' : $json);
};

// --------------------------------------------------------------------
// Parameter GET: semua divalidasi whitelist
// --------------------------------------------------------------------
$lcSubs = ['error', 'auth', 'webhook', 'audit', 'anomaly'];
$lcSub = (string)($_GET['sub'] ?? 'error');
if (!in_array($lcSub, $lcSubs, true)) $lcSub = 'error';

$lcRanges = ['today' => 'Hari ini', '7d' => '7 hari', '30d' => '30 hari', 'all' => 'Semua'];
$lcRange = (string)($_GET['range'] ?? 'all');
if (!array_key_exists($lcRange, $lcRanges)) $lcRange = 'all';

$lcSearch = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($lcSearch) > 100) $lcSearch = mb_substr($lcSearch, 0, 100);

$lcFilterRaw = (string)($_GET['f'] ?? 'all');

$lcPerPage = 25;
$lcPage = max(1, (int)($_GET['pg'] ?? 1));

$lcTz = new DateTimeZone('Asia/Jakarta');
$lcNowWib = new DateTimeImmutable('now', $lcTz);
$lcRangeStart = null;
if ($lcRange === 'today') $lcRangeStart = $lcNowWib->setTime(0, 0, 0)->format('Y-m-d H:i:s');
elseif ($lcRange === '7d') $lcRangeStart = $lcNowWib->modify('-7 days')->format('Y-m-d H:i:s');
elseif ($lcRange === '30d') $lcRangeStart = $lcNowWib->modify('-30 days')->format('Y-m-d H:i:s');

// --------------------------------------------------------------------
// Konfigurasi tiap pill
// --------------------------------------------------------------------
$lcPills = [
    'error'   => ['label' => 'Error & API'],
    'auth'    => ['label' => 'Login & Keamanan'],
    'webhook' => ['label' => 'Webhook & Pembayaran'],
    'audit'   => ['label' => 'Aktivitas Admin & Reseller'],
    'anomaly' => ['label' => 'Voucher & Trafik Anomali'],
];

$lcCfg = [
    'error' => [
        'table' => 'system_logs',
        'search' => ['category', 'provider', 'product', 'wa', 'message', 'ip', 'event', 'level'],
        'placeholder' => 'Cari kategori, provider, produk, WA, pesan, IP...',
        'filter_options' => ['all' => 'Semua HTTP', '2xx' => 'HTTP 2xx', '4xx' => 'HTTP 4xx', '5xx' => 'HTTP 5xx', '0' => 'Tanpa HTTP (0)'],
    ],
    'auth' => [
        'table' => 'auth_logs',
        'search' => ['username', 'ip_address', 'user_agent'],
        'placeholder' => 'Cari username, IP, atau perangkat...',
        'filter_col' => 'status',
        'filter_options' => ['all' => 'Semua Status', 'success' => 'Sukses', 'password_wrong' => 'Password Salah', 'account_not_found' => 'Akun Tidak Ditemukan', 'blocked' => 'Diblokir', 'logout' => 'Logout'],
    ],
    'webhook' => [
        'table' => 'webhook_logs',
        'search' => ['invoice', 'provider', 'reason', 'ip_address'],
        'placeholder' => 'Cari invoice / ref, provider, alasan, IP...',
        'filter_col' => 'status',
        'filter_options' => ['all' => 'Semua Status', 'processed' => 'Diproses', 'duplicate' => 'Duplikat', 'signature_invalid' => 'Signature Invalid', 'amount_mismatch' => 'Nominal Tidak Cocok', 'invoice_not_found' => 'Invoice Tidak Ditemukan', 'failed' => 'Gagal'],
    ],
    'audit' => [
        'table' => 'audit_logs',
        'search' => ['actor_id', 'target', 'before_value', 'after_value', 'action'],
        'placeholder' => 'Cari pelaku, target, aktivitas...',
        'filter_col' => 'module',
        'filter_options' => ['all' => 'Semua Modul', 'products' => 'Produk Harga', 'manual' => 'Produk Manual', 'coupons' => 'Voucher Kupon', 'settings' => 'Setting Web', 'resellers' => 'Manajemen Reseller'],
    ],
    'anomaly' => [
        'table' => 'anomaly_logs',
        'search' => ['endpoint', 'reason', 'ip_address', 'user_agent', 'result'],
        'placeholder' => 'Cari kode voucher, endpoint, alasan, IP...',
        'filter_col' => 'type',
        'filter_options' => ['all' => 'Semua', 'voucher' => 'Voucher', 'rate_limit' => 'Rate Limit', 'spam' => 'Anomali'],
    ],
];
$lcActiveCfg = $lcCfg[$lcSub];
$lcFilterOptions = $lcActiveCfg['filter_options'];
$lcFilter = array_key_exists($lcFilterRaw, $lcFilterOptions) ? $lcFilterRaw : 'all';

// --------------------------------------------------------------------
// Ringkasan + badge merah Login & Keamanan (24 jam)
// --------------------------------------------------------------------
$lcAuthSummary = ['fail_today' => 0, 'blocked_24h' => 0, 'top_ip' => '—', 'top_ip_count' => 0, 'repeat_ips' => 0, 'repeat_fails' => 0];
$lcAuthTableMissing = false;

$rSum = $lcQuery("SELECT
        SUM(CASE WHEN DATE(created_at) = CURDATE() AND status IN ('password_wrong','account_not_found','blocked') THEN 1 ELSE 0 END) AS fail_today,
        SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND status = 'blocked' THEN 1 ELSE 0 END) AS blocked_24h
    FROM auth_logs");
if ($rSum['ok'] && !empty($rSum['rows'][0])) {
    $lcAuthSummary['fail_today'] = (int)($rSum['rows'][0]['fail_today'] ?? 0);
    $lcAuthSummary['blocked_24h'] = (int)($rSum['rows'][0]['blocked_24h'] ?? 0);
} elseif (!$rSum['ok'] && $lcIsMissingTableError($rSum['error'])) {
    $lcAuthTableMissing = true;
}

if (!$lcAuthTableMissing) {
    $rTop = $lcQuery("SELECT ip_address, COUNT(*) AS c FROM auth_logs
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          AND status IN ('password_wrong','account_not_found','blocked')
          AND ip_address <> ''
        GROUP BY ip_address ORDER BY c DESC LIMIT 1");
    if ($rTop['ok'] && !empty($rTop['rows'][0])) {
        $lcAuthSummary['top_ip'] = (string)$rTop['rows'][0]['ip_address'];
        $lcAuthSummary['top_ip_count'] = (int)$rTop['rows'][0]['c'];
    }

    $rRep = $lcQuery("SELECT COUNT(*) AS ip_count, COALESCE(SUM(c), 0) AS fail_count FROM (
            SELECT COUNT(*) AS c FROM auth_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
              AND status IN ('password_wrong','account_not_found','blocked')
              AND ip_address <> ''
            GROUP BY ip_address HAVING COUNT(*) >= 3
        ) t");
    if ($rRep['ok'] && !empty($rRep['rows'][0])) {
        $lcAuthSummary['repeat_ips'] = (int)($rRep['rows'][0]['ip_count'] ?? 0);
        $lcAuthSummary['repeat_fails'] = (int)($rRep['rows'][0]['fail_count'] ?? 0);
    }
}
$lcAuthBadge = (int)$lcAuthSummary['blocked_24h'] + (int)$lcAuthSummary['repeat_fails'];
$lcShowAuthBadge = ($lcAuthSummary['blocked_24h'] > 0 || $lcAuthSummary['repeat_ips'] > 0);

// --------------------------------------------------------------------
// Bangun WHERE + query utama (prepared)
// --------------------------------------------------------------------
$lcWhere = [];
$lcTypes = '';
$lcParams = [];

if ($lcRangeStart !== null) {
    $lcWhere[] = 'created_at >= ?';
    $lcTypes .= 's';
    $lcParams[] = $lcRangeStart;
}

if ($lcSearch !== '') {
    $lcLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $lcSearch) . '%';
    $lcOr = [];
    foreach ($lcActiveCfg['search'] as $col) {
        $lcOr[] = '`' . $col . '` LIKE ?';
        $lcTypes .= 's';
        $lcParams[] = $lcLike;
    }
    $lcWhere[] = '(' . implode(' OR ', $lcOr) . ')';
}

if ($lcFilter !== 'all') {
    if ($lcSub === 'error') {
        if ($lcFilter === '2xx') $lcWhere[] = '(http_code BETWEEN 200 AND 299)';
        elseif ($lcFilter === '4xx') $lcWhere[] = '(http_code BETWEEN 400 AND 499)';
        elseif ($lcFilter === '5xx') $lcWhere[] = '(http_code BETWEEN 500 AND 599)';
        elseif ($lcFilter === '0') $lcWhere[] = '(http_code = 0)';
    } else {
        $lcWhere[] = '`' . $lcActiveCfg['filter_col'] . '` = ?';
        $lcTypes .= 's';
        $lcParams[] = $lcFilter;
    }
}

$lcWhereSql = $lcWhere ? (' WHERE ' . implode(' AND ', $lcWhere)) : '';
$lcTable = $lcActiveCfg['table'];

$lcRows = [];
$lcTotalRows = 0;
$lcTotalPages = 1;
$lcLoadError = '';
$lcTableMissing = false;

$lcCountRes = $lcQuery("SELECT COUNT(*) AS c FROM `{$lcTable}`" . $lcWhereSql, $lcTypes, $lcParams);
if (!$lcCountRes['ok']) {
    $lcLoadError = $lcCountRes['error'];
    $lcTableMissing = $lcIsMissingTableError($lcLoadError);
} else {
    $lcTotalRows = (int)($lcCountRes['rows'][0]['c'] ?? 0);
    $lcTotalPages = max(1, (int)ceil($lcTotalRows / $lcPerPage));
    if ($lcPage > $lcTotalPages) $lcPage = $lcTotalPages;
    $lcOffset = ($lcPage - 1) * $lcPerPage;

    $lcDataSql = "SELECT * FROM `{$lcTable}`" . $lcWhereSql . " ORDER BY id DESC LIMIT ? OFFSET ?";
    $lcDataTypes = $lcTypes . 'ii';
    $lcDataParams = array_merge($lcParams, [$lcPerPage, $lcOffset]);
    $lcDataRes = $lcQuery($lcDataSql, $lcDataTypes, $lcDataParams);
    if (!$lcDataRes['ok']) {
        $lcLoadError = $lcDataRes['error'];
        $lcTableMissing = $lcIsMissingTableError($lcLoadError);
    } else {
        $lcRows = $lcDataRes['rows'];
    }
}

$lcShownFrom = $lcTotalRows > 0 ? (($lcPage - 1) * $lcPerPage + 1) : 0;
$lcShownTo = min($lcTotalRows, $lcPage * $lcPerPage);

// URL builder
$lcBaseQuery = ['tab' => 'logs', 'sub' => $lcSub, 'range' => $lcRange];
if ($lcSearch !== '') $lcBaseQuery['q'] = $lcSearch;
if ($lcFilter !== 'all') $lcBaseQuery['f'] = $lcFilter;
$lcPageUrl = static function (int $p) use ($lcBaseQuery): string {
    return 'admin.php?' . http_build_query(array_merge($lcBaseQuery, ['pg' => $p]));
};
$lcPillUrl = static function (string $sub): string {
    return 'admin.php?tab=logs&sub=' . rawurlencode($sub);
};

// Label maps
$lcAuthStatusMap = [
    'success' => ['Sukses', 'teal'],
    'password_wrong' => ['Password Salah', 'amber'],
    'account_not_found' => ['Akun Tidak Ditemukan', 'gray'],
    'blocked' => ['Diblokir', 'red'],
    'logout' => ['Logout', 'blue'],
];
$lcWebhookStatusMap = [
    'processed' => ['Diproses', 'teal'],
    'duplicate' => ['Duplikat', 'blue'],
    'signature_invalid' => ['Signature Invalid', 'red'],
    'amount_mismatch' => ['Nominal Tidak Cocok', 'amber'],
    'invoice_not_found' => ['Invoice Tidak Ditemukan', 'amber'],
    'failed' => ['Gagal', 'red'],
];
$lcModuleMap = [
    'products' => 'Produk Harga',
    'manual' => 'Produk Manual',
    'coupons' => 'Voucher Kupon',
    'settings' => 'Setting Web',
    'resellers' => 'Manajemen Reseller',
];
$lcActionMap = [
    'create' => 'Tambah',
    'update' => 'Ubah',
    'delete' => 'Hapus',
    'reset' => 'Reset',
    'change_status' => 'Ubah Status',
    'reset_password' => 'Reset Password',
];
$lcAnomalyTypeMap = [
    'voucher' => ['Voucher', 'amber'],
    'rate_limit' => ['Rate Limit', 'red'],
    'spam' => ['Anomali', 'blue'],
];
$lcAnomalyResultMap = [
    'success' => ['Berhasil', 'teal'],
    'not_found' => ['Kode tidak ditemukan', 'red'],
    'inactive' => ['Tidak aktif', 'gray'],
    'expired' => ['Kedaluwarsa', 'amber'],
    'quota_exceeded' => ['Kuota habis', 'red'],
    'min_order_not_met' => ['Minimal belanja kurang', 'amber'],
    'invalid' => ['Tidak valid', 'red'],
    'blocked' => ['Diblokir', 'red'],
    'failed' => ['Gagal', 'red'],
];
?>
<div id="logs" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-logs">
            <div class="bg-[#1E1E20] border border-[#323236] p-4 sm:p-6">
                <div class="flex items-start justify-between gap-3 flex-wrap mb-4">
                    <div class="min-w-0">
                        <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2">Log Sistem</h2>
                        <p class="text-[11px] font-bold text-[#A1A1AA] mt-2 max-w-3xl leading-relaxed">
                            <?php if ($lcSub === 'error'): ?>
                            Detail error asli dari API supplier (Arbakti/Premku), pembuatan QRIS, dan order. Isi ini tidak pernah ditampilkan ke pembeli.
                            <?php elseif ($lcSub === 'auth'): ?>
                            Rekam percobaan login Admin dan Reseller: sukses, password salah, akun tidak ditemukan, dan blokir sementara. Password tidak pernah disimpan, hanya panjang karakternya.
                            <?php elseif ($lcSub === 'webhook'): ?>
                            Riwayat callback pembayaran Shopee QRIS dan Arbakti: status proses, validitas signature, nominal, dan payload yang sudah disensor.
                            <?php elseif ($lcSub === 'audit'): ?>
                            Jejak perubahan penting di panel admin dan reseller: harga, produk, kupon, pengaturan, dan akun reseller.
                            <?php else: ?>
                            Voucher berhasil/gagal, rate limit endpoint, dan spam cek riwayat/order. Duplikat dari IP, jenis, dan endpoint yang sama dalam 60 detik ditahan otomatis.
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <?php if ($lcSub === 'error' && !empty($lcRows)): ?>
                        <form method="post" onsubmit="return confirm('Hapus semua log error sistem?')">
                            <input type="hidden" name="csrf" value="<?= $lcEsc($lcCsrf) ?>">
                            <button name="clear_logs" class="bg-[#3a1414] border border-[#7f1d1d] text-[#FCA5A5] px-3 py-2 font-bold text-[10px]">Hapus Semua</button>
                        </form>
                        <?php endif; ?>
                        <form method="post" action="admin.php?tab=logs&amp;sub=<?= $lcEsc($lcSub) ?>" onsubmit="return confirm('Bersihkan log yang lebih tua dari masa retensi?')">
                            <input type="hidden" name="csrf" value="<?= $lcEsc($lcCsrf) ?>">
                            <button name="cleanup_logs" value="1" class="bg-[#27272A] border border-[#3F3F46] text-[#D4D4D8] px-3 py-2 font-bold text-[10px]">Bersihkan Log Lama</button>
                        </form>
                    </div>
                </div>

                <!-- Sub-pill navigation -->
                <div class="flex gap-2 overflow-x-auto no-scrollbar pb-1 mb-4" role="tablist" aria-label="Jenis log">
                    <?php foreach ($lcPills as $lcKey => $lcPill): ?>
                    <a href="<?= $lcEsc($lcPillUrl($lcKey)) ?>"
                       role="tab" aria-selected="<?= $lcSub === $lcKey ? 'true' : 'false' ?>"
                       class="shrink-0 whitespace-nowrap px-3.5 py-2 text-xs font-bold border <?= $lcSub === $lcKey ? 'bg-[#0B7B7A] text-white border-[#0B7B7A]' : 'bg-[#27272A] text-[#D4D4D8] border-[#323236] hover:border-[#0E9594]' ?>"
                       style="border-radius:12px;">
                        <?= $lcEsc($lcPill['label']) ?>
                        <?php if ($lcKey === 'auth' && $lcShowAuthBadge): ?>
                        <span style="display:inline-block;margin-left:5px;padding:1px 6px;border-radius:999px;background:#C9411F;color:#fff;font-size:9px;font-weight:800;line-height:1.5;vertical-align:middle;"><?= $lcEsc($lcAuthBadge > 99 ? '99+' : (string)$lcAuthBadge) ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>

                <?php if ($lcSub === 'auth'): ?>
                <!-- 3 kartu ringkasan mini -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">
                    <div style="background:#151517;border:1px solid #323236;border-radius:14px;padding:14px;">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-[#A1A1AA]">Gagal Hari Ini</div>
                        <div class="text-2xl font-extrabold mt-1" style="color:#FF9B86;"><?= (int)$lcAuthSummary['fail_today'] ?></div>
                        <div class="text-[10px] text-[#9A9AA3] mt-1">Password salah, akun tidak ditemukan, diblokir</div>
                    </div>
                    <div style="background:#151517;border:1px solid #323236;border-radius:14px;padding:14px;min-width:0;">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-[#A1A1AA]">IP Terbanyak (24 jam)</div>
                        <div class="text-base font-extrabold mt-1 break-all" style="color:#5EEAD4;font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $lcEsc($lcAuthSummary['top_ip']) ?></div>
                        <div class="text-[10px] text-[#9A9AA3] mt-1"><?= (int)$lcAuthSummary['top_ip_count'] ?> percobaan gagal</div>
                    </div>
                    <div style="background:#151517;border:1px solid #323236;border-radius:14px;padding:14px;">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-[#A1A1AA]">Status Diblokir</div>
                        <div class="text-2xl font-extrabold mt-1" style="color:#FACC15;"><?= (int)$lcAuthSummary['blocked_24h'] ?></div>
                        <div class="text-[10px] text-[#9A9AA3] mt-1">Event diblokir dalam 24 jam terakhir</div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Filter bar -->
                <form method="get" action="admin.php" class="mb-4">
                    <input type="hidden" name="tab" value="logs">
                    <input type="hidden" name="sub" value="<?= $lcEsc($lcSub) ?>">
                    <div class="flex flex-col sm:flex-row sm:items-center gap-2">
                        <select name="range" onchange="this.form.submit()" aria-label="Rentang waktu" class="text-xs font-bold !rounded-xl px-3 py-2 sm:w-36 shrink-0">
                            <?php foreach ($lcRanges as $lcRk => $lcRl): ?>
                            <option value="<?= $lcEsc($lcRk) ?>" <?= $lcRange === $lcRk ? 'selected' : '' ?>><?= $lcEsc($lcRl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="q" value="<?= $lcEsc($lcSearch) ?>" maxlength="100"
                               placeholder="<?= $lcEsc($lcActiveCfg['placeholder']) ?>"
                               aria-label="Cari log" class="text-xs font-semibold px-3 py-2 flex-1 min-w-0">
                        <select name="f" onchange="this.form.submit()" aria-label="Filter" class="text-xs font-bold !rounded-xl px-3 py-2 sm:w-52 shrink-0">
                            <?php foreach ($lcFilterOptions as $lcFk => $lcFl): ?>
                            <option value="<?= $lcEsc($lcFk) ?>" <?= $lcFilter === $lcFk ? 'selected' : '' ?>><?= $lcEsc($lcFl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="bg-[#0B7B7A] hover:bg-[#096A69] text-white text-xs font-bold px-4 py-2 shrink-0">Terapkan</button>
                        <a href="admin.php?tab=logs&amp;sub=<?= $lcEsc($lcSub) ?>" class="bg-[#27272A] border border-[#323236] text-[#D4D4D8] text-xs font-bold px-3 py-2 text-center shrink-0" style="border-radius:12px;">Reset</a>
                    </div>
                </form>

                <?php if ($lcTableMissing): ?>
                <div class="mb-4 p-4 text-xs font-semibold leading-relaxed" style="background:#3F3512;border:1px solid #713F12;color:#FDE68A;border-radius:12px;">
                    Tabel <code><?= $lcEsc($lcTable) ?></code> belum tersedia di database. Jalankan skrip migrasi SQL Log Center (lihat laporan / jalankan manual di phpMyAdmin), lalu muat ulang halaman ini.
                </div>
                <?php elseif ($lcLoadError !== ''): ?>
                <div class="mb-4 p-4 text-xs font-semibold" style="background:#3A1B1B;border:1px solid #7F2C22;color:#FF9B86;border-radius:12px;">
                    Gagal memuat data Log Center. Detail teknis sudah dicatat di server.
                </div>
                <?php endif; ?>

                <!-- Tabel -->
                <div class="overflow-x-auto">
                    <style>
                        #logs .lc-log-table { width: 100%; min-width: 1040px; table-layout: auto; }
                        #logs .lc-log-table th,
                        #logs .lc-log-table td { padding-left: 12px !important; padding-right: 12px !important; text-align: left !important; vertical-align: middle !important; }
                        #logs .lc-log-table th { white-space: nowrap; }
                        #logs .lc-log-table--error th:nth-child(6),
                        #logs .lc-log-table--error td:nth-child(6),
                        #logs .lc-log-table--error th:nth-child(8),
                        #logs .lc-log-table--error td:nth-child(8),
                        #logs .lc-log-table--auth th:nth-child(6),
                        #logs .lc-log-table--auth td:nth-child(6),
                        #logs .lc-log-table--auth th:nth-child(7),
                        #logs .lc-log-table--auth td:nth-child(7),
                        #logs .lc-log-table--webhook th:nth-child(5),
                        #logs .lc-log-table--webhook td:nth-child(5),
                        #logs .lc-log-table--webhook th:nth-child(7),
                        #logs .lc-log-table--webhook td:nth-child(7),
                        #logs .lc-log-table--webhook th:nth-child(8),
                        #logs .lc-log-table--webhook td:nth-child(8),
                        #logs .lc-log-table--audit th:nth-child(7),
                        #logs .lc-log-table--audit td:nth-child(7),
                        #logs .lc-log-table--anomaly th:nth-child(6),
                        #logs .lc-log-table--anomaly td:nth-child(6),
                        #logs .lc-log-table--anomaly th:nth-child(7),
                        #logs .lc-log-table--anomaly td:nth-child(7) { text-align: center !important; }
                        #logs .lc-log-table--webhook th:nth-child(4),
                        #logs .lc-log-table--webhook td:nth-child(4) { text-align: right !important; }
                        @media (max-width: 1023px) {
                            #logs .lc-log-table { min-width: 1040px !important; width: max-content !important; }
                            #logs .lc-log-table thead { display: table-header-group !important; }
                            #logs .lc-log-table tbody { display: table-row-group !important; }
                            #logs .lc-log-table tbody tr { display: table-row !important; padding: 0 !important; }
                            #logs .lc-log-table tbody td { display: table-cell !important; text-align: left !important; }
                            #logs .lc-log-table--error tbody td:nth-child(6),
                            #logs .lc-log-table--error tbody td:nth-child(8),
                            #logs .lc-log-table--auth tbody td:nth-child(6),
                            #logs .lc-log-table--auth tbody td:nth-child(7),
                            #logs .lc-log-table--webhook tbody td:nth-child(5),
                            #logs .lc-log-table--webhook tbody td:nth-child(7),
                            #logs .lc-log-table--webhook tbody td:nth-child(8),
                            #logs .lc-log-table--audit tbody td:nth-child(7),
                            #logs .lc-log-table--anomaly tbody td:nth-child(6),
                            #logs .lc-log-table--anomaly tbody td:nth-child(7) { text-align: center !important; }
                            #logs .lc-log-table--webhook tbody td:nth-child(4) { text-align: right !important; }
                        }
                    </style>
                    <table class="rtable lc-log-table lc-log-table--<?= $lcEsc($lcSub) ?> w-full text-xs">
                        <thead>
                            <tr>
                                <?php if ($lcSub === 'error'): ?>
                                <th>Waktu</th><th>Kategori</th><th>Provider</th><th>Produk</th><th>WhatsApp</th><th>HTTP</th><th>Pesan</th><th>Aksi</th>
                                <?php elseif ($lcSub === 'auth'): ?>
                                <th>Waktu</th><th>Jalur</th><th>Akun Dicoba</th><th>Status</th><th>IP &amp; Perangkat</th><th>Percobaan</th><th>Aksi</th>
                                <?php elseif ($lcSub === 'webhook'): ?>
                                <th>Waktu</th><th>Provider</th><th>Invoice / Ref</th><th>Nominal</th><th>Signature</th><th>Status</th><th>HTTP</th><th>Aksi</th>
                                <?php elseif ($lcSub === 'audit'): ?>
                                <th>Waktu</th><th>Pelaku</th><th>Modul</th><th>Aktivitas</th><th>Target</th><th>Perubahan</th><th>Aksi</th>
                                <?php else: ?>
                                <th>Waktu</th><th>Jenis</th><th>Endpoint / Kode</th><th>Hasil / Alasan</th><th>IP &amp; Perangkat</th><th>Hitungan</th><th>Aksi</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$lcTableMissing && $lcLoadError === '' && !empty($lcRows)): ?>
                            <?php foreach ($lcRows as $row): ?>
                                <?php [$lcFullTime, $lcRelTime] = $lcFmtTime($row['created_at'] ?? ''); ?>
                                <?php $lcTimeCell = '<div class="whitespace-nowrap font-bold">' . $lcEsc($lcFullTime) . '</div><div class="text-[11px] text-[#B4B6BD] mt-1">' . $lcEsc($lcRelTime) . '</div>'; ?>

                                <?php if ($lcSub === 'error'): ?>
                                    <?php
                                    $errIp = (string)($row['ip'] ?? '');
                                    $errDetail = [
                                        'title' => 'Detail Error & API',
                                        'subtitle' => 'Log #' . (int)($row['id'] ?? 0),
                                        'fields' => [
                                            ['label' => 'Waktu', 'value' => $lcFullTime . ' · ' . $lcRelTime],
                                            ['label' => 'Level', 'value' => (string)($row['level'] ?? '')],
                                            ['label' => 'Kategori', 'value' => (string)($row['category'] ?? '')],
                                            ['label' => 'Provider', 'value' => (string)($row['provider'] ?? '')],
                                            ['label' => 'Event', 'value' => (string)($row['event'] ?? '')],
                                            ['label' => 'Produk', 'value' => (string)($row['product'] ?? '')],
                                            ['label' => 'WhatsApp', 'value' => (string)($row['wa'] ?? '')],
                                            ['label' => 'HTTP', 'value' => (string)(int)($row['http_code'] ?? 0)],
                                            ['label' => 'IP', 'value' => $errIp, 'copy' => $errIp !== '', 'mono' => true],
                                            ['label' => 'Pesan', 'value' => (string)($row['message'] ?? '')],
                                        ],
                                        'blocks' => [
                                            ['label' => 'Context (tersensor)', 'text' => $lcPrettyPayload($row['context'] ?? '')],
                                        ],
                                    ];
                                    ?>
                                    <tr>
                                        <td class="align-top"><?= $lcTimeCell ?></td>
                                        <td class="align-top"><?= $lcEsc((string)($row['category'] ?? '')) ?></td>
                                        <td class="align-top"><?= $lcEsc((string)($row['provider'] ?? '')) ?></td>
                                        <td class="align-top max-w-[180px] break-words"><?= $lcEsc((string)($row['product'] ?? '')) ?></td>
                                        <td class="align-top whitespace-nowrap"><?= $lcEsc((string)($row['wa'] ?? '')) ?></td>
                                        <td class="align-top"><?= (int)($row['http_code'] ?? 0) ?></td>
                                        <td class="align-top max-w-[420px] break-words text-[#FF9B86]"><?= $lcEsc((string)($row['message'] ?? '')) ?></td>
                                        <td class="align-top">
                                            <div class="flex flex-col gap-1.5">
                                                <button type="button" class="lc-detail-btn bg-[#27272A] border border-[#323236] text-[#5EEAD4] px-2 py-1 font-bold text-[10px]" data-detail="<?= $lcDetailAttr($errDetail) ?>">Detail</button>
                                                <form method="post">
                                                    <input type="hidden" name="csrf" value="<?= $lcEsc($lcCsrf) ?>">
                                                    <button name="delete_log" value="<?= (int)($row['id'] ?? 0) ?>" class="bg-[#27272A] border border-[#323236] text-[#FF9B86] px-2 py-1 font-bold text-[10px]">Hapus</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>

                                <?php elseif ($lcSub === 'auth'): ?>
                                    <?php
                                    $authStatus = (string)($row['status'] ?? '');
                                    [$authStatusLabel, $authStatusTone] = $lcAuthStatusMap[$authStatus] ?? [$authStatus, 'gray'];
                                    $authChannel = (string)($row['channel'] ?? '');
                                    $authUa = (string)($row['user_agent'] ?? '');
                                    $authIp = (string)($row['ip_address'] ?? '');
                                    $authDevice = ark_parse_user_agent($authUa);
                                    $authPwLen = max(0, (int)($row['password_length'] ?? 0));
                                    $authAttempts = trim((string)($row['attempts'] ?? ''));
                                    $authDetail = [
                                        'title' => 'Detail Login & Keamanan',
                                        'subtitle' => 'Log #' . (int)($row['id'] ?? 0),
                                        'fields' => [
                                            ['label' => 'Waktu', 'value' => $lcFullTime . ' · ' . $lcRelTime],
                                            ['label' => 'Jalur', 'value' => $authChannel === 'admin' ? 'Admin' : 'Reseller'],
                                            ['label' => 'Akun Dicoba', 'value' => (string)($row['username'] ?? '')],
                                            ['label' => 'Status', 'value' => $authStatusLabel],
                                            ['label' => 'IP', 'value' => $authIp, 'copy' => $authIp !== '', 'mono' => true],
                                            ['label' => 'Perangkat', 'value' => $authDevice],
                                            ['label' => 'Panjang Password', 'value' => $authPwLen . ' karakter (nilai tidak disimpan)'],
                                            ['label' => 'Percobaan', 'value' => $authAttempts !== '' ? $authAttempts : '-'],
                                        ],
                                        'blocks' => [
                                            ['label' => 'User-Agent Lengkap', 'text' => $authUa !== '' ? $authUa : '(kosong)'],
                                        ],
                                    ];
                                    ?>
                                    <tr>
                                        <td class="align-top"><?= $lcTimeCell ?></td>
                                        <td class="align-top"><?= $lcBadge($authChannel === 'admin' ? 'Admin' : 'Reseller', $authChannel === 'admin' ? 'blue' : 'purple') ?></td>
                                        <td class="align-top max-w-[180px] break-words font-bold"><?= $lcEsc((string)($row['username'] ?? '')) ?></td>
                                        <td class="align-top"><?= $lcBadge($authStatusLabel, $authStatusTone) ?></td>
                                        <td class="align-top">
                                            <div class="font-bold break-all" style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $lcEsc($authIp !== '' ? $authIp : '—') ?></div>
                                            <div class="text-[11px] text-[#B4B6BD] mt-1"><?= $lcEsc($authDevice) ?></div>
                                        </td>
                                        <td class="align-top font-bold"><?= $lcEsc($authAttempts !== '' ? $authAttempts : '-') ?></td>
                                        <td class="align-top">
                                            <button type="button" class="lc-detail-btn bg-[#27272A] border border-[#323236] text-[#5EEAD4] px-2 py-1 font-bold text-[10px]" data-detail="<?= $lcDetailAttr($authDetail) ?>">Detail</button>
                                        </td>
                                    </tr>

                                <?php elseif ($lcSub === 'webhook'): ?>
                                    <?php
                                    $whStatus = (string)($row['status'] ?? '');
                                    [$whStatusLabel, $whStatusTone] = $lcWebhookStatusMap[$whStatus] ?? [$whStatus, 'gray'];
                                    $whSigRaw = $row['signature_valid'] ?? null;
                                    if ($whSigRaw === null || $whSigRaw === '') {
                                        $whSigLabel = 'N/A'; $whSigTone = 'gray'; $whSigText = 'N/A (tidak dicek / tidak tersedia)';
                                    } elseif ((int)$whSigRaw === 1) {
                                        $whSigLabel = 'Valid'; $whSigTone = 'teal'; $whSigText = 'Valid';
                                    } else {
                                        $whSigLabel = 'Invalid'; $whSigTone = 'red'; $whSigText = 'Invalid';
                                    }
                                    $whInvoice = (string)($row['invoice'] ?? '');
                                    $whProvider = (string)($row['provider'] ?? '');
                                    $whIp = (string)($row['ip_address'] ?? '');
                                    $whAmount = (float)($row['amount'] ?? 0);
                                    $whDetail = [
                                        'title' => 'Detail Webhook & Pembayaran',
                                        'subtitle' => 'Log #' . (int)($row['id'] ?? 0),
                                        'fields' => [
                                            ['label' => 'Waktu', 'value' => $lcFullTime . ' · ' . $lcRelTime],
                                            ['label' => 'Provider', 'value' => $whProvider],
                                            ['label' => 'Invoice / Ref', 'value' => $whInvoice, 'copy' => $whInvoice !== '', 'mono' => true],
                                            ['label' => 'Nominal', 'value' => 'Rp ' . number_format($whAmount, 0, ',', '.')],
                                            ['label' => 'Signature', 'value' => $whSigText],
                                            ['label' => 'Status', 'value' => $whStatusLabel],
                                            ['label' => 'HTTP', 'value' => (string)(int)($row['http_code'] ?? 0)],
                                            ['label' => 'IP Pengirim', 'value' => $whIp, 'copy' => $whIp !== '', 'mono' => true],
                                            ['label' => 'Alasan / Catatan', 'value' => (string)($row['reason'] ?? '') !== '' ? (string)$row['reason'] : '—'],
                                        ],
                                        'blocks' => [
                                            ['label' => 'Payload (tersensor)', 'text' => $lcPrettyPayload($row['payload'] ?? '')],
                                        ],
                                    ];
                                    ?>
                                    <tr>
                                        <td class="align-top"><?= $lcTimeCell ?></td>
                                        <td class="align-top font-bold uppercase"><?= $lcEsc($whProvider) ?></td>
                                        <td class="align-top max-w-[200px] break-all font-bold" style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $lcEsc($whInvoice !== '' ? $whInvoice : '—') ?></td>
                                        <td class="align-top whitespace-nowrap">Rp <?= $lcEsc(number_format($whAmount, 0, ',', '.')) ?></td>
                                        <td class="align-top"><?= $lcBadge($whSigLabel, $whSigTone) ?></td>
                                        <td class="align-top"><?= $lcBadge($whStatusLabel, $whStatusTone) ?></td>
                                        <td class="align-top font-bold"><?= (int)($row['http_code'] ?? 0) ?></td>
                                        <td class="align-top">
                                            <button type="button" class="lc-detail-btn bg-[#27272A] border border-[#323236] text-[#5EEAD4] px-2 py-1 font-bold text-[10px]" data-detail="<?= $lcDetailAttr($whDetail) ?>">Detail</button>
                                        </td>
                                    </tr>

                                <?php elseif ($lcSub === 'audit'): ?>
                                    <?php
                                    $auActor = (string)($row['actor'] ?? '');
                                    $auActorId = (string)($row['actor_id'] ?? '');
                                    $auModule = (string)($row['module'] ?? '');
                                    $auAction = (string)($row['action'] ?? '');
                                    $auTarget = (string)($row['target'] ?? '');
                                    $auBefore = $row['before_value'] ?? null;
                                    $auAfter = $row['after_value'] ?? null;
                                    $auBeforeStr = $auBefore === null ? '' : (string)$auBefore;
                                    $auAfterStr = $auAfter === null ? '' : (string)$auAfter;
                                    $auModuleLabel = $lcModuleMap[$auModule] ?? ($auModule !== '' ? $auModule : '—');
                                    $auActionLabel = $lcActionMap[$auAction] ?? ($auAction !== '' ? $auAction : '—');
                                    $auIp = (string)($row['ip_address'] ?? '');
                                    $auDetail = [
                                        'title' => 'Detail Aktivitas',
                                        'subtitle' => 'Log #' . (int)($row['id'] ?? 0),
                                        'fields' => [
                                            ['label' => 'Waktu', 'value' => $lcFullTime . ' · ' . $lcRelTime],
                                            ['label' => 'Pelaku', 'value' => ($auActor === 'admin' ? 'Admin' : 'Reseller') . ' · ' . $auActorId],
                                            ['label' => 'Modul', 'value' => $auModuleLabel],
                                            ['label' => 'Aktivitas', 'value' => $auActionLabel],
                                            ['label' => 'Target', 'value' => $auTarget !== '' ? $auTarget : '—'],
                                            ['label' => 'IP', 'value' => $auIp, 'copy' => $auIp !== '', 'mono' => true],
                                        ],
                                        'blocks' => [
                                            ['label' => 'Sebelum', 'text' => $auBeforeStr !== '' ? $auBeforeStr : '(kosong / tidak ada data sebelumnya)'],
                                            ['label' => 'Sesudah', 'text' => $auAfterStr !== '' ? $auAfterStr : '(kosong / data dihapus)'],
                                        ],
                                    ];
                                    ?>
                                    <tr>
                                        <td class="align-top"><?= $lcTimeCell ?></td>
                                        <td class="align-top">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <?= $lcBadge($auActor === 'admin' ? 'Admin' : 'Reseller', $auActor === 'admin' ? 'blue' : 'purple') ?>
                                                <span class="font-bold break-all"><?= $lcEsc($auActorId) ?></span>
                                            </div>
                                        </td>
                                        <td class="align-top font-bold"><?= $lcEsc($auModuleLabel) ?></td>
                                        <td class="align-top"><?= $lcEsc($auActionLabel) ?></td>
                                        <td class="align-top max-w-[180px] break-words font-bold"><?= $lcEsc($auTarget !== '' ? $auTarget : '—') ?></td>
                                        <td class="align-top max-w-[300px] break-words text-[11px] leading-relaxed">
                                            <?php if ($auBeforeStr !== '' || $auAfterStr !== ''): ?>
                                            <span style="color:#FF9B86;"><?= $lcEsc($lcShort($auBeforeStr !== '' ? $auBeforeStr : '—', 60)) ?></span>
                                            <span class="text-[#9A9AA3]"> → </span>
                                            <span style="color:#5EEAD4;"><?= $lcEsc($lcShort($auAfterStr !== '' ? $auAfterStr : '—', 60)) ?></span>
                                            <?php else: ?>
                                            <span class="text-[#9A9AA3]">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="align-top">
                                            <button type="button" class="lc-detail-btn bg-[#27272A] border border-[#323236] text-[#5EEAD4] px-2 py-1 font-bold text-[10px]" data-detail="<?= $lcDetailAttr($auDetail) ?>">Detail</button>
                                        </td>
                                    </tr>

                                <?php else: ?>
                                    <?php
                                    $anType = (string)($row['type'] ?? '');
                                    [$anTypeLabel, $anTypeTone] = $lcAnomalyTypeMap[$anType] ?? [$anType, 'gray'];
                                    $anResult = (string)($row['result'] ?? '');
                                    [$anResultLabel, $anResultTone] = $lcAnomalyResultMap[$anResult] ?? [$anResult !== '' ? $anResult : '—', 'gray'];
                                    $anEndpoint = (string)($row['endpoint'] ?? '');
                                    $anReason = (string)($row['reason'] ?? '');
                                    $anIp = (string)($row['ip_address'] ?? '');
                                    $anUa = (string)($row['user_agent'] ?? '');
                                    $anDevice = ark_parse_user_agent($anUa);
                                    $anHits = (string)($row['hit_count'] ?? '');
                                    $anDetail = [
                                        'title' => 'Detail Voucher & Trafik Anomali',
                                        'subtitle' => 'Log #' . (int)($row['id'] ?? 0),
                                        'fields' => [
                                            ['label' => 'Waktu', 'value' => $lcFullTime . ' · ' . $lcRelTime],
                                            ['label' => 'Jenis', 'value' => $anTypeLabel],
                                            ['label' => 'Endpoint / Kode', 'value' => $anEndpoint !== '' ? $anEndpoint : '—', 'copy' => $anEndpoint !== '', 'mono' => true],
                                            ['label' => 'Hasil / Alasan', 'value' => $anResultLabel . ($anReason !== '' ? ' — ' . $anReason : '')],
                                            ['label' => 'IP', 'value' => $anIp, 'copy' => $anIp !== '', 'mono' => true],
                                            ['label' => 'Perangkat', 'value' => $anDevice],
                                            ['label' => 'Hitungan', 'value' => $anHits !== '' ? $anHits : '—'],
                                        ],
                                        'blocks' => [
                                            ['label' => 'User-Agent Lengkap', 'text' => $anUa !== '' ? $anUa : '(kosong)'],
                                        ],
                                    ];
                                    ?>
                                    <tr>
                                        <td class="align-top"><?= $lcTimeCell ?></td>
                                        <td class="align-top"><?= $lcBadge($anTypeLabel, $anTypeTone) ?></td>
                                        <td class="align-top max-w-[180px] break-all font-bold" style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $lcEsc($anEndpoint !== '' ? $anEndpoint : '—') ?></td>
                                        <td class="align-top max-w-[260px] break-words">
                                            <?= $lcBadge($anResultLabel, $anResultTone) ?>
                                            <?php if ($anReason !== ''): ?>
                                            <div class="text-[10px] text-[#9A9AA3] mt-1 leading-relaxed"><?= $lcEsc($lcShort($anReason, 140)) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="align-top">
                                            <div class="font-bold break-all" style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?= $lcEsc($anIp !== '' ? $anIp : '—') ?></div>
                                            <div class="text-[11px] text-[#B4B6BD] mt-1"><?= $lcEsc($anDevice) ?></div>
                                        </td>
                                        <td class="align-top font-bold whitespace-nowrap"><?= $lcEsc($anHits !== '' ? $anHits : '—') ?></td>
                                        <td class="align-top">
                                            <button type="button" class="lc-detail-btn bg-[#27272A] border border-[#323236] text-[#5EEAD4] px-2 py-1 font-bold text-[10px]" data-detail="<?= $lcDetailAttr($anDetail) ?>">Detail</button>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <?php
                            if ($lcTableMissing) {
                                $lcEmptyText = 'Tabel ' . $lcTable . ' belum tersedia.';
                            } elseif ($lcLoadError !== '') {
                                $lcEmptyText = 'Log tidak dapat dimuat saat ini.';
                            } elseif ($lcSub === 'error') {
                                $lcEmptyText = 'Belum ada log error.';
                            } else {
                                $lcEmptyText = 'Belum ada log untuk filter ini.';
                            }
                            $lcColspan = $lcSub === 'error' ? 8 : ($lcSub === 'webhook' ? 8 : 7);
                            ?>
                            <tr><td colspan="<?= (int)$lcColspan ?>" class="text-center text-[#9A9AA3] py-6"><?= $lcEsc($lcEmptyText) ?></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if (!$lcTableMissing && $lcLoadError === '' && $lcTotalRows > 0): ?>
                <div class="flex items-center justify-between gap-3 flex-wrap mt-4">
                    <div class="text-[11px] font-semibold text-[#9A9AA3]">
                        Menampilkan <?= (int)$lcShownFrom ?>–<?= (int)$lcShownTo ?> dari <?= (int)$lcTotalRows ?> log · 25 per halaman
                    </div>
                    <?php if ($lcTotalPages > 1): ?>
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <?php if ($lcPage > 1): ?>
                        <a href="<?= $lcEsc($lcPageUrl($lcPage - 1)) ?>" class="px-3 py-1.5 text-xs font-bold bg-[#1E1E20] border border-[#323236] text-[#D4D4D8]" style="border-radius:10px;">&lsaquo; Sebelumnya</a>
                        <?php endif; ?>
                        <?php
                        $lcStartP = max(1, $lcPage - 2);
                        $lcEndP = min($lcTotalPages, $lcStartP + 4);
                        $lcStartP = max(1, min($lcStartP, $lcEndP - 4));
                        for ($lcP = $lcStartP; $lcP <= $lcEndP; $lcP++):
                        ?>
                        <a href="<?= $lcEsc($lcPageUrl($lcP)) ?>" class="px-3 py-1.5 text-xs font-bold <?= $lcP === $lcPage ? 'bg-[#0B7B7A] text-white' : 'bg-[#1E1E20] text-[#D4D4D8]' ?> border border-[#323236]" style="border-radius:10px;"><?= (int)$lcP ?></a>
                        <?php endfor; ?>
                        <?php if ($lcPage < $lcTotalPages): ?>
                        <a href="<?= $lcEsc($lcPageUrl($lcPage + 1)) ?>" class="px-3 py-1.5 text-xs font-bold bg-[#1E1E20] border border-[#323236] text-[#D4D4D8]" style="border-radius:10px;">Berikutnya &rsaquo;</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

<!-- Modal Detail gelap (dipakai semua pill) -->
<div id="lcModal" style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(0,0,0,.82);padding:16px;align-items:center;justify-content:center;">
    <div id="lcModalPanel" role="dialog" aria-modal="true" aria-labelledby="lcModalTitle" style="background:#1E1E20;border:1px solid #323236;border-radius:16px;width:min(780px,100%);max-height:88vh;display:flex;flex-direction:column;overflow:hidden;color:#E4E4E7;box-shadow:0 24px 60px -20px rgba(0,0,0,.95);">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;padding:16px 18px;border-bottom:1px solid #323236;">
            <div style="min-width:0;">
                <div id="lcModalTitle" style="font-size:14px;font-weight:800;color:#fff;">Detail</div>
                <div id="lcModalSub" style="font-size:11px;color:#9A9AA3;margin-top:2px;"></div>
            </div>
            <button type="button" id="lcModalClose" style="background:#27272A;border:1px solid #3F3F46;color:#E4E4E7;padding:7px 12px;font-weight:800;font-size:11px;border-radius:10px;flex-shrink:0;">Tutup</button>
        </div>
        <div id="lcModalBody" style="padding:16px 18px;overflow:auto;"></div>
    </div>
</div>

<script>
(function () {
    if (window.__arkLogCenterInit) return;
    window.__arkLogCenterInit = true;

    var modal = document.getElementById('lcModal');
    var panel = document.getElementById('lcModalPanel');
    var titleEl = document.getElementById('lcModalTitle');
    var subEl = document.getElementById('lcModalSub');
    var bodyEl = document.getElementById('lcModalBody');
    var closeBtn = document.getElementById('lcModalClose');
    if (!modal || !panel || !titleEl || !bodyEl) return;

    function toast(msg) {
        if (window.Swal) {
            window.Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: msg, showConfirmButton: false, timer: 1500 });
        }
    }

    function copyText(text, btn) {
        var ok = function () {
            toast('Tersalin');
            if (btn) {
                var old = btn.textContent;
                btn.textContent = 'Tersalin!';
                setTimeout(function () { btn.textContent = old; }, 1500);
            }
        };
        var fallback = function () {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;top:-1000px;left:0;opacity:0;';
            document.body.appendChild(ta);
            ta.select();
            var done = false;
            try { done = document.execCommand('copy'); } catch (err) { done = false; }
            document.body.removeChild(ta);
            if (done) {
                ok();
            } else if (window.Swal) {
                window.Swal.fire({ icon: 'info', title: 'Salin manual', text: text, confirmButtonColor: '#0B7B7A' });
            }
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(ok).catch(fallback);
        } else {
            fallback();
        }
    }

    function closeModal() {
        modal.style.display = 'none';
        bodyEl.innerHTML = '';
    }

    function makeCopyBtn(value) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = 'Salin';
        btn.style.cssText = 'background:#27272A;border:1px solid #3F3F46;color:#5EEAD4;padding:3px 9px;border-radius:8px;font-weight:800;font-size:10px;flex-shrink:0;cursor:pointer;';
        btn.addEventListener('click', function () { copyText(String(value), btn); });
        return btn;
    }

    function openModal(detail) {
        if (!detail || typeof detail !== 'object') return;
        titleEl.textContent = detail.title || 'Detail';
        subEl.textContent = detail.subtitle || '';
        bodyEl.innerHTML = '';

        if (Array.isArray(detail.fields) && detail.fields.length) {
            var grid = document.createElement('div');
            grid.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;';
            detail.fields.forEach(function (f) {
                if (!f) return;
                var box = document.createElement('div');
                box.style.cssText = 'background:#151517;border:1px solid #303035;border-radius:10px;padding:10px 12px;min-width:0;';
                var lb = document.createElement('div');
                lb.textContent = f.label || '';
                lb.style.cssText = 'font-size:9.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#9A9AA3;margin-bottom:4px;';
                var row = document.createElement('div');
                row.style.cssText = 'display:flex;gap:8px;align-items:flex-start;justify-content:space-between;min-width:0;';
                var val = document.createElement('div');
                var rawVal = (f.value === null || f.value === undefined || f.value === '') ? '—' : String(f.value);
                val.textContent = rawVal;
                val.style.cssText = 'font-size:12px;font-weight:700;color:#F4F4F5;word-break:break-word;overflow-wrap:anywhere;white-space:pre-wrap;min-width:0;' + (f.mono ? 'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;' : '');
                row.appendChild(val);
                if (f.copy && rawVal !== '—') {
                    row.appendChild(makeCopyBtn(rawVal));
                }
                box.appendChild(lb);
                box.appendChild(row);
                grid.appendChild(box);
            });
            bodyEl.appendChild(grid);
        }

        if (Array.isArray(detail.blocks)) {
            detail.blocks.forEach(function (b) {
                if (!b) return;
                var wrap = document.createElement('div');
                wrap.style.cssText = 'margin-top:14px;';
                var lb = document.createElement('div');
                lb.textContent = b.label || '';
                lb.style.cssText = 'font-size:9.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#9A9AA3;margin-bottom:6px;';
                var pre = document.createElement('pre');
                pre.textContent = b.text || '(kosong)';
                pre.style.cssText = 'margin:0;background:#0F0F10;border:1px solid #303035;border-radius:10px;padding:12px;font-size:11px;line-height:1.55;color:#D4D4D8;overflow:auto;max-height:320px;white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;';
                wrap.appendChild(lb);
                wrap.appendChild(pre);
                bodyEl.appendChild(wrap);
            });
        }

        modal.style.display = 'flex';
        bodyEl.scrollTop = 0;
        try { closeBtn.focus(); } catch (err) {}
    }

    document.addEventListener('click', function (ev) {
        var target = ev.target;
        if (!target || !target.closest) return;
        var btn = target.closest('.lc-detail-btn');
        if (btn) {
            var raw = btn.getAttribute('data-detail');
            if (!raw) return;
            try {
                openModal(JSON.parse(raw));
            } catch (err) {
                if (window.Swal) window.Swal.fire({ icon: 'error', title: 'Gagal', text: 'Data detail tidak dapat dibaca.', confirmButtonColor: '#0B7B7A' });
            }
        }
    });

    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (ev) {
        if (ev.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && modal.style.display !== 'none') closeModal();
    });
})();
</script>
