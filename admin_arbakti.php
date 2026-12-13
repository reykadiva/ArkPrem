<?php
/**
 * ====================================================================
 * ArkPrem - ADMIN: INTEGRASI ARBAKTI (Command Center)
 * ====================================================================
 * Tiga tab: Katalog & Harga, Log Webhook & Tagihan, Pengaturan API.
 * Sinkron katalog berjalan lewat cron, penarikan saldo tidak lagi dikelola
 * dari panel ini.
 * ====================================================================
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';

if (session_status() === PHP_SESSION_NONE) session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
if (empty($_SESSION['admin_logged'])) {
    header('Location: admin.php?next=arbakti', true, 302);
    exit;
}

require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['admin_csrf'];
$flash = [];

function a2_mask($value) {
    $value = (string)$value;
    if ($value === '') return '';
    if (strlen($value) <= 8) return str_repeat('â€¢', strlen($value));
    return substr($value, 0, 4) . str_repeat('â€¢', max(4, strlen($value) - 8)) . substr($value, -4);
}
function a2_ok() {
    return isset($_POST['csrf']) && hash_equals((string)$_SESSION['admin_csrf'], (string)$_POST['csrf']);
}
function a2_money($n) {
    return 'Rp ' . number_format((float)$n, 0, ',', '.');
}
function a2_esc($v) {
    return mysqli_real_escape_string($GLOBALS['conn'], (string)$v);
}
function a2_recalc_item($id) {
    global $conn;
    $id = (int)$id;
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$id LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    if (!$row) return;
    $prices = ark_arbakti_prices((string)$row['source'], (string)$row['brand'], (float)$row['price_modal'], [
        'reseller' => $row['price_manual_reseller'] !== null ? (float)$row['price_manual_reseller'] : null,
        'buyer' => $row['price_manual_buyer'] !== null ? (float)$row['price_manual_buyer'] : null,
    ]);
    $buy = round((float)$prices['buyer']);
    $res = round((float)$prices['reseller']);
    mysqli_query($conn, "UPDATE arbakti_products SET price_buyer=$buy, price_reseller=$res WHERE id=$id LIMIT 1");
}

// ============================================================
// AKSI
// ============================================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!a2_ok()) {
        $flash[] = ['err', 'Sesi form kedaluwarsa. Muat ulang halaman lalu coba lagi.'];
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save_api') {
            ark_save_setting('arbakti_enabled', isset($_POST['enabled']) ? '1' : '0');
            $base = trim((string)($_POST['base'] ?? ''));
            ark_save_setting('arbakti_base', $base !== '' ? rtrim($base, '/') : ARB_DEFAULT_BASE);
            ark_save_setting('arbakti_expiry_hours', (string)max(1, min(720, (int)($_POST['expiry'] ?? 24))));
            ark_save_setting('arbakti_timeout', (string)max(5, min(60, (int)($_POST['timeout'] ?? 25))));
            ark_save_setting('arbakti_idgame', isset($_POST['idgame']) ? '1' : '0');
            foreach (['arbakti_api_key' => 'api', 'arbakti_secret' => 'secret'] as $key => $field) {
                $value = trim((string)($_POST[$field] ?? ''));
                if ($value !== '') ark_save_setting($key, $value);
            }
            if (!empty($_POST['clear_api'])) ark_save_setting('arbakti_api_key', '');
            if (!empty($_POST['clear_secret'])) ark_save_setting('arbakti_secret', '');

            // Payment Gateway mandiri milik admin.
            ark_save_setting('pg_enabled', isset($_POST['pg_enabled']) ? '1' : '0');
            $prov = strtolower(trim((string)($_POST['pg_provider'] ?? 'generic')));
            ark_save_setting('pg_provider', in_array($prov, ['generic', 'shopee'], true) ? $prov : 'generic');
            $pgAuth = (string)($_POST['pg_auth_mode'] ?? 'bearer');
            ark_save_setting('pg_auth_mode', in_array($pgAuth, ['bearer', 'x-api-key', 'none'], true) ? $pgAuth : 'bearer');
            ark_save_setting('pg_sign_mode', (string)($_POST['pg_sign_mode'] ?? 'hmac') === 'none' ? 'none' : 'hmac');
            $pgChannel = strtoupper(trim((string)($_POST['pg_channel'] ?? 'QRIS')));
            ark_save_setting('pg_channel', in_array($pgChannel, ['QRIS', 'VIRTUAL_ACCOUNT', 'EWALLET', 'RETAIL_OUTLET'], true) ? $pgChannel : 'QRIS');
            ark_save_setting('pg_expiry_hours', (string)max(1, min(720, (int)($_POST['pg_expiry'] ?? 24))));
            ark_save_setting('pg_timeout', (string)max(5, min(60, (int)($_POST['pg_timeout'] ?? 25))));
            $pgFields = [
                'pg_base' => 'base',
                'pg_create_path' => 'path',
                'pg_status_path' => 'path',
                'pg_partner_id' => 'plain',
                'pg_api_key' => 'plain',
                'pg_secret' => 'plain',
                'pg_webhook_secret' => 'plain',
            ];
            foreach ($pgFields as $field => $kind) {
                $value = trim((string)($_POST[$field] ?? ''));
                if ($value === '') continue;
                if ($kind === 'base') $value = rtrim($value, '/');
                if ($kind === 'path') $value = '/' . trim($value, '/');
                ark_save_setting($field, $value);
            }
            arb_cfg(true);
            arb_pg_cfg(true);
            $flash[] = ['ok', 'Pengaturan API dan Payment Gateway disimpan.'];
        }

        if ($action === 'price_global') {
            ark_save_setting('arbakti_markup_topup_reseller', (string)max(0, min(500, (float)($_POST['topup_reseller'] ?? 15))));
            ark_save_setting('arbakti_markup_topup_buyer', (string)max(0, min(500, (float)($_POST['topup_buyer'] ?? 30))));
            ark_save_setting('arbakti_markup_sosmed_reseller', (string)max(0, min(500, (float)($_POST['sosmed_reseller'] ?? 12))));
            ark_save_setting('arbakti_markup_sosmed_buyer', (string)max(0, min(500, (float)($_POST['sosmed_buyer'] ?? 20))));
            $round = (string)($_POST['round'] ?? 'none');
            ark_save_setting('arbakti_round_topup', in_array($round, ['none', '100', '500'], true) ? $round : 'none');
            $flash[] = ['ok', 'Markup global disimpan. Jalankan Sinkron Produk agar harga katalog ikut berubah.'];
        }

        if ($action === 'price_brand') {
            $brand = strtoupper(trim((string)($_POST['brand'] ?? '')));
            $res = trim((string)($_POST['reseller'] ?? ''));
            $buy = trim((string)($_POST['buyer'] ?? ''));
            $pricing = ark_arbakti_pricing();
            $rules = $pricing['rules'];
            if ($brand !== '') {
                if ($res === '' && $buy === '') {
                    unset($rules[$brand]);
                } else {
                    $rules[$brand] = [
                        'reseller' => $res === '' ? null : (float)$res,
                        'buyer' => $buy === '' ? null : (float)$buy,
                    ];
                }
                ark_save_setting('arbakti_brand_rules', json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $flash[] = ['ok', 'Aturan markup untuk ' . $brand . ' disimpan.'];
            }
        }

        if ($action === 'price_item') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id > 0) {
                $res = trim((string)($_POST['manual_reseller'] ?? ''));
                $buy = trim((string)($_POST['manual_buyer'] ?? ''));
                $resSql = $res === '' ? 'NULL' : (string)max(0, (float)$res);
                $buySql = $buy === '' ? 'NULL' : (string)max(0, (float)$buy);
                mysqli_query($conn, "UPDATE arbakti_products SET price_manual_reseller=$resSql, price_manual_buyer=$buySql WHERE id=$id LIMIT 1");
                a2_recalc_item($id);
                $flash[] = ['ok', 'Harga item diperbarui.'];
            }
        }

        if ($action === 'price_item_reset') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id > 0) {
                mysqli_query($conn, "UPDATE arbakti_products SET price_manual_reseller=NULL, price_manual_buyer=NULL WHERE id=$id LIMIT 1");
                a2_recalc_item($id);
                $flash[] = ['ok', 'Override item dihapus, harga kembali ke aturan brand atau global.'];
            }
        }

        if ($action === 'test') {
            $who = arb_whoami();
            if (!empty($who['ok'])) {
                $flash[] = ['ok', 'Kunci produk & order valid: ' . (string)($who['data']['username'] ?? '-')];
            } else {
                $flash[] = ['err', 'Kunci produk gagal: ' . $who['error']];
            }

            $pg = arb_pg_cfg(true);
            $kurang = [];
            if (!$pg['enabled']) $kurang[] = 'sakelar belum aktif';
            if ($pg['base'] === '') $kurang[] = 'base URL';
            if ($pg['api_key'] === '' && $pg['partner'] === '') $kurang[] = 'API key / Partner ID';
            if ($pg['webhook_secret'] === '' && $pg['secret'] === '') $kurang[] = 'webhook secret';
            if (empty($kurang)) {
                $flash[] = ['ok', 'Payment Gateway mandiri siap: ' . $pg['base'] . $pg['create_path']];
            } else {
                $flash[] = ['err', 'Payment Gateway mandiri belum lengkap: ' . implode(', ', $kurang) . '.'];
            }
        }

        if ($action === 'renew') {
            $flash[] = ['ok', 'Saldo Arbakti dimuat ulang.'];
        }
    }
}

// ============================================================
// PARAMETER TAMPILAN
// ============================================================
$tab = (string)($_GET['tab'] ?? 'katalog');
// URL lama tab Sync dan Saldo diarahkan ke Katalog & Harga.
if ($tab === 'sync' || $tab === 'saldo') {
    header('Location: admin_arbakti.php?tab=katalog', true, 302);
    exit;
}
$allowedTabs = ['katalog', 'webhook', 'api'];
if (!in_array($tab, $allowedTabs, true)) $tab = 'katalog';

$cfg = arb_cfg(true);
$pg = arb_pg_cfg(true);
$pgCallback = arb_pg_callback_url();
// Sesi admin sudah selesai membaca data, kunci dilepas supaya AJAX tidak antre.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$pricing = ark_arbakti_pricing();

if (!function_exists('a2_balance_cache')) {
    /** Saldo terakhir disimpan di settings agar halaman terbuka instan. */
    function a2_balance_cache() {
        $raw = (string)ark_setting('arbakti_balance_cache', '');
        $d = $raw !== '' ? json_decode($raw, true) : null;
        $d = is_array($d) ? $d : [];
        return [
            'ok' => !empty($d),
            'available' => (int)($d['available'] ?? 0),
            'on_hold' => (int)($d['on_hold'] ?? 0),
            'pending' => (int)($d['pending'] ?? 0),
            'at' => (string)($d['at'] ?? ''),
        ];
    }
}

if (!function_exists('a2_items_html')) {
    function a2_items_html(array $items, $csrf) {
        ob_start();
        foreach ($items as $it):
            $iid = (int)$it['id'];
            $server = (string)($it['sosmed_server'] ?? '');
            ?>
            <tr>
                <td>
                    <div class="font-bold truncate max-w-[320px]" title="<?= htmlspecialchars($it['name']) ?>"><?= htmlspecialchars($it['name']) ?></div>
                    <div class="text-[10.5px] text-[#8B8B93]">#<?= $iid ?> Â· <?= htmlspecialchars((string)($it['ext_id'] ?? '')) ?><?= $server !== '' ? ' Â· ' . htmlspecialchars($server) : '' ?></div>
                </td>
                <td><?= a2_money($it['price_modal']) ?></td>
                <td class="text-[#5EEAD4]"><?= a2_money($it['price_reseller']) ?></td>
                <td class="text-[#5EEAD4]"><?= a2_money($it['price_buyer']) ?></td>
                <td colspan="2">
                    <div class="flex items-center gap-1.5">
                        <input form="it-<?= $iid ?>" class="field !py-1 !text-[11px]" style="width:90px" name="manual_reseller" type="number" step="any" value="<?= ($it['price_manual_reseller'] ?? null) !== null ? (float)$it['price_manual_reseller'] : '' ?>" placeholder="auto">
                        <input form="it-<?= $iid ?>" class="field !py-1 !text-[11px]" style="width:90px" name="manual_buyer" type="number" step="any" value="<?= ($it['price_manual_buyer'] ?? null) !== null ? (float)$it['price_manual_buyer'] : '' ?>" placeholder="auto">
                    </div>
                </td>
                <td>
                    <form id="it-<?= $iid ?>" method="post" class="inline">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="price_item">
                        <input type="hidden" name="item_id" value="<?= $iid ?>">
                        <button class="btn btn-primary !py-1.5 !px-2.5 !text-[11px]">Simpan</button>
                    </form>
                    <form method="post" class="inline">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="price_item_reset">
                        <input type="hidden" name="item_id" value="<?= $iid ?>">
                        <button class="text-[10px] font-bold text-[#FCA5A5] hover:underline ml-1">Reset</button>
                    </form>
                </td>
            </tr>
            <?php
        endforeach;
        if (empty($items)) {
            echo '<tr><td colspan="7" class="text-center text-[#9A9AA4] py-6">Tidak ada produk pada filter ini.</td></tr>';
        }
        return (string)ob_get_clean();
    }
}

if (!function_exists('a2_brand_options_html')) {
    function a2_brand_options_html($source, $selected = '') {
        global $conn;
        $rows = [];
        $sql = "SELECT source, brand, COUNT(*) c FROM arbakti_products WHERE brand<>''";
        if ($source === 'topup' || $source === 'sosmed') {
            $src = mysqli_real_escape_string($conn, $source);
            $sql .= " AND source='$src'";
        }
        $sql .= " GROUP BY source, brand ORDER BY brand ASC";
        $q = mysqli_query($conn, $sql);
        if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
        $html = '<option value="">Semua brand</option>';
        foreach ($rows as $r) {
            $label = $r['source'] === 'sosmed' ? $r['brand'] . ' Â· Sosmed' : $r['brand'];
            $sel = (string)$r['brand'] === $selected ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($r['brand']) . '"' . $sel . '>' . htmlspecialchars($label) . ' (' . (int)($r['c'] ?? 0) . ')</option>';
        }
        return $html;
    }
}

if (!function_exists('a2_catalog_query')) {
    function a2_catalog_query($source, $brand, $search, $page, $perPage = 30) {
        $where = ["1=1"];
        if ($source === 'topup' || $source === 'sosmed') $where[] = "source='" . a2_esc($source) . "'";
        if ($brand !== '') $where[] = "brand='" . a2_esc($brand) . "'";
        if ($search !== '') $where[] = "(name LIKE '%" . a2_esc($search) . "%' OR ext_id LIKE '%" . a2_esc($search) . "%')";
        $w = implode(' AND ', $where);
        $total = 0;
        $q = mysqli_query($GLOBALS['conn'], "SELECT COUNT(*) c FROM arbakti_products WHERE $w");
        if ($q) $total = (int)(mysqli_fetch_assoc($q)['c'] ?? 0);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;
        $items = [];
        $q = mysqli_query($GLOBALS['conn'], "SELECT * FROM arbakti_products WHERE $w ORDER BY id DESC LIMIT $offset, $perPage");
        if ($q) while ($r = mysqli_fetch_assoc($q)) $items[] = $r;
        return ['items' => $items, 'total' => $total, 'pages' => $pages, 'page' => $page];
    }
}

$bal = a2_balance_cache();

// ------------------------------------------------------------
// AJAX: saldo live dan daftar item katalog
// ------------------------------------------------------------
$ajax = (string)($_GET['ajax'] ?? '');
if ($ajax !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($ajax === 'balance') {
        $live = arb_balance();
        if (!empty($live['ok'])) {
            ark_save_setting('arbakti_balance_cache', json_encode([
                'available' => (int)$live['available'],
                'on_hold' => (int)$live['on_hold'],
                'pending' => (int)$live['pending'],
                'at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_SLASHES));
            echo json_encode(['ok' => true, 'available' => (int)$live['available'], 'on_hold' => (int)$live['on_hold'], 'pending' => (int)$live['pending'], 'at' => date('Y-m-d H:i:s')]);
        } else {
            echo json_encode(['ok' => false, 'error' => $live['error'] ?: 'Gagal membaca saldo.']);
        }
        exit;
    }
    if ($ajax === 'items') {
        $source = (string)($_GET['source'] ?? 'all');
        $brand = trim((string)($_GET['brand'] ?? ''));
        $search = trim((string)($_GET['q'] ?? ''));
        $pg = max(1, (int)($_GET['page'] ?? 1));
        $res = a2_catalog_query($source, $brand, $search, $pg);
        echo json_encode([
            'ok' => true,
            'rows' => a2_items_html($res['items'], $csrf),
            'brands' => ($pg === 1 ? a2_brand_options_html($source, $brand) : ''),
            'total' => $res['total'],
            'pages' => $res['pages'],
            'page' => $res['page'],
        ]);
        exit;
    }
    echo json_encode(['ok' => false, 'error' => 'Aksi AJAX tidak dikenal.']);
    exit;
}

// KPI ringan
$unpaid = 0;
$q = mysqli_query($conn, "SELECT COALESCE(SUM(amount_gross),0) s FROM arbakti_payments WHERE status='PENDING'");
if ($q) $unpaid = (float)(mysqli_fetch_assoc($q)['s'] ?? 0);
$tabLazy = $tab;

// Katalog lapis 3 hanya dimuat saat tab katalog dibuka.
$fSource = (string)($_GET['f_source'] ?? 'all');
$fBrand = trim((string)($_GET['f_brand'] ?? ''));
$fSearch = trim((string)($_GET['f_q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$items = [];
$totalItems = 0;
$totalPages = 1;
$brandOptions = [];
if ($tabLazy === 'katalog') {
    $res = a2_catalog_query($fSource, $fBrand, $fSearch, $page);
    $items = $res['items'];
    $totalItems = $res['total'];
    $totalPages = $res['pages'];
    $page = $res['page'];
    $q = mysqli_query($conn, "SELECT source, brand, COUNT(*) c FROM arbakti_products WHERE brand<>'' GROUP BY source, brand ORDER BY brand ASC");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $brandOptions[] = $r;
}

$evStatus = (string)($_GET['ev_status'] ?? 'all');
$evQ = trim((string)($_GET['ev_q'] ?? ''));
$evPage = max(1, (int)($_GET['ev_page'] ?? 1));
$evTotal = 0;
$evPages = 1;
$events = [];
$billStatus = (string)($_GET['bill_status'] ?? 'all');
$billQ = trim((string)($_GET['bill_q'] ?? ''));
$bills = [];
if ($tabLazy === 'webhook') {
    $evPer = 12;
    $evWhere = ["1=1"];
    if ($evStatus === 'ok') $evWhere[] = "verified=1";
    if ($evStatus === 'fail') $evWhere[] = "verified=0";
    if ($evQ !== '') $evWhere[] = "(ref_id LIKE '%" . a2_esc($evQ) . "%' OR event LIKE '%" . a2_esc($evQ) . "%')";
    $evW = implode(' AND ', $evWhere);
    $q = mysqli_query($conn, "SELECT COUNT(*) c FROM arbakti_events WHERE $evW");
    if ($q) $evTotal = (int)(mysqli_fetch_assoc($q)['c'] ?? 0);
    $evPages = max(1, (int)ceil($evTotal / $evPer));
    if ($evPage > $evPages) $evPage = $evPages;
    $evOffset = ($evPage - 1) * $evPer;
    $q = mysqli_query($conn, "SELECT event, ref_id, verified, handled, note, created_at FROM arbakti_events WHERE $evW ORDER BY id DESC LIMIT $evOffset, $evPer");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $events[] = $r;

    $billWhere = ["1=1"];
    if ($billStatus !== 'all') $billWhere[] = "status='" . a2_esc(strtoupper($billStatus)) . "'";
    if ($billQ !== '') $billWhere[] = "(reference_id LIKE '%" . a2_esc($billQ) . "%' OR trx_local LIKE '%" . a2_esc($billQ) . "%')";
    $q = mysqli_query($conn, "SELECT * FROM arbakti_payments WHERE " . implode(' AND ', $billWhere) . " ORDER BY id DESC LIMIT 20");
    if ($q) while ($r = mysqli_fetch_assoc($q)) $bills[] = $r;
}

$tabLabels = [
    'katalog' => 'Katalog & Harga',
    'webhook' => 'Log Webhook & Tagihan',
    'api' => 'Pengaturan API',
];
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Arbakti Â· <?= htmlspecialchars(ark_setting('web_name', 'ArkPrem')) ?></title>
    <meta name="theme-color" content="#121212">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        :root { color-scheme: dark; }
        body { background:#121212; color:#fff; font-family:'Plus Jakarta Sans',system-ui,sans-serif; }
        .card { background:#1E1E20; border:1px solid #323236; border-radius:16px; }
        .field { width:100%; background:#151517; border:1px solid #34343A; border-radius:10px; padding:9px 11px; font-size:12.5px; color:#fff; }
        .field:focus { outline:none; border-color:#0E9594; }
        .btn { display:inline-flex; align-items:center; justify-content:center; gap:7px; padding:9px 14px; border-radius:10px; font-size:12px; font-weight:800; border:1px solid transparent; cursor:pointer; }
        .btn-primary { background:#0E9594; color:#08201f; }
        .btn-primary:hover { background:#12b3b2; }
        .btn-ghost { background:#232327; border-color:#34343A; color:#E4E4E7; }
        .btn-danger { background:#3a1414; border-color:#7f1d1d; color:#FCA5A5; }
        .tab-btn { padding:10px 16px; border-radius:999px; font-size:12px; font-weight:800; color:#A1A1AA; background:#1B1B1E; border:1px solid #323236; white-space:nowrap; }
        .tab-btn[aria-selected="true"] { color:#5EEAD4; border-color:#0E9594; background:rgba(14,149,148,.12); }
        table.tbl { width:100%; border-collapse:collapse; font-size:12px; }
        table.tbl th { text-align:left; padding:9px 10px; font-size:10.5px; letter-spacing:.05em; text-transform:uppercase; color:#9A9AA4; border-bottom:1px solid #323236; }
        table.tbl td { padding:9px 10px; border-bottom:1px solid #26262A; vertical-align:middle; }
        .pill { display:inline-flex; align-items:center; gap:5px; padding:2px 8px; border-radius:999px; font-size:10px; font-weight:800; }
        .pill-ok { background:rgba(14,149,148,.14); color:#5EEAD4; border:1px solid rgba(14,149,148,.4); }
        .pill-warn { background:rgba(245,158,11,.12); color:#FCD34D; border:1px solid rgba(245,158,11,.35); }
        .pill-bad { background:rgba(248,113,113,.12); color:#FCA5A5; border:1px solid rgba(248,113,113,.35); }
        .switch { position:relative; display:inline-block; width:38px; height:20px; }
        .switch input { opacity:0; width:0; height:0; }
        .switch span { position:absolute; inset:0; border-radius:999px; background:#3F3F46; transition:.15s; }
        .switch span::after { content:""; position:absolute; width:14px; height:14px; left:3px; top:3px; border-radius:50%; background:#fff; transition:.15s; }
        .switch input:checked + span { background:#0E9594; }
        .switch input:checked + span::after { transform:translateX(18px); }
    </style>
</head>
<body>
<header class="border-b border-[#26262A] bg-[#151517]">
    <div class="max-w-[1360px] mx-auto px-4 md:px-8 h-16 flex items-center justify-between gap-4">
        <a href="admin.php" class="flex items-center gap-2.5">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-7">
            <span class="text-[10px] font-bold tracking-widest text-[#9A9AA4] uppercase hidden sm:block">Command Center</span>
        </a>
        <div class="flex items-center gap-2">
            <a href="index.php" target="_blank" class="btn btn-ghost"><i class="fa-solid fa-arrow-up-right-from-square text-[11px]"></i><span class="hidden md:inline">Cek Web</span></a>
            <a href="admin.php" class="btn btn-primary"><i class="fa-solid fa-gauge-high text-[11px]"></i><span>Command Center</span></a>
            <a href="logout.php?type=admin" class="btn btn-danger"><i class="fa-solid fa-power-off text-[11px]"></i><span class="hidden md:inline">Logout</span></a>
        </div>
    </div>
</header>

<div class="max-w-[1360px] mx-auto px-4 md:px-8 py-5">
    <?php foreach ($flash as $f): ?>
    <div class="mb-3 px-4 py-3 rounded-xl text-xs font-bold <?= $f[0] === 'ok' ? 'bg-[#0E9594]/10 border border-[#0E9594]/40 text-[#5EEAD4]' : 'bg-[#C9411F]/10 border border-[#C9411F]/40 text-[#FF9B86]' ?>"><?= htmlspecialchars($f[1]) ?></div>
    <?php endforeach; ?>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
        <div class="card p-4">
            <p class="text-[10px] font-bold uppercase tracking-wide text-[#9A9AA4]">Saldo Arbakti (cache)</p>
            <h2 class="text-xl font-extrabold mt-1" id="balanceValue"><?= a2_money($bal['available']) ?></h2>
            <button type="button" id="refreshBalance" class="text-[10.5px] font-bold text-[#5EEAD4] hover:underline mt-1.5"><i class="fa-solid fa-rotate text-[9px]"></i> Muat Ulang Saldo</button>
            <p class="text-[10px] text-[#6E707A]" id="balanceAt"><?= $bal['at'] !== '' ? 'Cache ' . htmlspecialchars($bal['at']) : 'Belum ada cache saldo' ?></p>
        </div>
        <div class="card p-4">
            <p class="text-[10px] font-bold uppercase tracking-wide text-[#9A9AA4]">Tagihan Belum Dibayar</p>
            <h2 class="text-xl font-extrabold mt-1"><?= a2_money($unpaid) ?></h2>
            <p class="text-[10.5px] text-[#9A9AA4] mt-1">Status PENDING</p>
        </div>
    </div>

<div class="card px-4 py-3 mb-4 flex flex-wrap gap-2">
        <?php foreach ($tabLabels as $key => $label): ?>
        <a href="?tab=<?= $key ?>" class="tab-btn" role="tab" aria-selected="<?= $tab === $key ? 'true' : 'false' ?>"><?= htmlspecialchars($label) ?></a>
        <?php endforeach; ?>
    </div>

<?php if ($tab === 'katalog'): ?>
    <div class="space-y-4">
        <section class="card p-4 md:p-5">
            <div class="flex items-start justify-between gap-3 flex-wrap">
                <div>
                    <h2 class="text-sm font-extrabold">Lapis 1 Â· Global Default Markup &amp; Pembulatan</h2>
                    <p class="text-[11px] text-[#9A9AA4] mt-1">Berlaku untuk semua produk yang tidak punya aturan brand atau override item.</p>
                </div>
            </div>
            <form method="post" class="grid grid-cols-2 lg:grid-cols-6 gap-3 mt-4">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="price_global">
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Top Up Â· Reseller %</label><input class="field mt-1" type="number" step="any" name="topup_reseller" value="<?= (float)$pricing['topup']['reseller'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Top Up Â· Buyer %</label><input class="field mt-1" type="number" step="any" name="topup_buyer" value="<?= (float)$pricing['topup']['buyer'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Sosmed Â· Reseller %</label><input class="field mt-1" type="number" step="any" name="sosmed_reseller" value="<?= (float)$pricing['sosmed']['reseller'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Sosmed Â· Buyer %</label><input class="field mt-1" type="number" step="any" name="sosmed_buyer" value="<?= (float)$pricing['sosmed']['buyer'] ?>"></div>
                <div class="col-span-2">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">Pembulatan Top Up</label>
                    <select name="round" class="field mt-1">
                        <option value="none"<?= $pricing['round'] === 'none' ? ' selected' : '' ?>>Tanpa pembulatan</option>
                        <option value="100"<?= $pricing['round'] === '100' ? ' selected' : '' ?>>Bulatkan ke atas Rp 100</option>
                        <option value="500"<?= $pricing['round'] === '500' ? ' selected' : '' ?>>Bulatkan ke atas Rp 500</option>
                    </select>
                </div>
                <div class="col-span-2 lg:col-span-6"><button class="btn btn-primary">Simpan Global</button></div>
            </form>
        </section>

        <section class="card p-4 md:p-5">
            <h2 class="text-sm font-extrabold">Lapis 2 Â· Aturan Markup per Brand / Platform</h2>
            <p class="text-[11px] text-[#9A9AA4] mt-1">Isi salah satu atau keduanya. Kosongkan keduanya lalu simpan untuk kembali ke global.</p>
            <form method="post" class="grid grid-cols-2 lg:grid-cols-5 gap-3 mt-4">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="price_brand">
                <div class="col-span-2">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">Brand / Platform</label>
                    <input class="field mt-1" name="brand" list="brandList" placeholder="Ketik atau pilih merek" required autocomplete="off">
                    <datalist id="brandList">
                        <?php foreach ($brandOptions as $b): ?>
                        <option value="<?= htmlspecialchars($b['brand']) ?>"><?= htmlspecialchars($b['source'] === 'sosmed' ? 'Sosmed' : 'Top Up') ?></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Reseller %</label><input class="field mt-1" type="number" step="any" name="reseller"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Buyer %</label><input class="field mt-1" type="number" step="any" name="buyer"></div>
                <div class="flex items-end"><button class="btn btn-primary w-full">Simpan Aturan</button></div>
            </form>
            <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-2">
                <?php foreach ($pricing['rules'] as $brand => $rule): ?>
                <form method="post" class="flex items-center gap-2 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="price_brand">
                    <input type="hidden" name="brand" value="<?= htmlspecialchars($brand) ?>">
                    <input type="hidden" name="reseller" value="">
                    <input type="hidden" name="buyer" value="">
                    <span class="flex-1 text-[11.5px] font-bold truncate"><?= htmlspecialchars($brand) ?></span>
                    <span class="text-[10.5px] text-[#9A9AA4]">R <?= $rule['reseller'] === null ? '-' : (float)$rule['reseller'] . '%' ?> Â· B <?= $rule['buyer'] === null ? '-' : (float)$rule['buyer'] . '%' ?></span>
                    <button class="text-[10px] font-bold text-[#FCA5A5] hover:underline" title="Reset ke global">Reset</button>
                </form>
                <?php endforeach; ?>
                <?php if (empty($pricing['rules'])): ?><p class="text-[11.5px] text-[#9A9AA4]">Belum ada aturan khusus. Semua brand memakai nilai global.</p><?php endif; ?>
            </div>
        </section>

        <section class="card p-4 md:p-5">
            <div class="flex items-center justify-between gap-3 flex-wrap">
                <h2 class="text-sm font-extrabold">Lapis 3 Â· Override Harga Manual per Item</h2>
                <span class="text-[11px] text-[#9A9AA4]" id="itemTotal"><?= number_format($totalItems, 0, ',', '.') ?> produk</span>
            </div>
            <div class="grid grid-cols-2 lg:grid-cols-3 gap-2 mt-3">
                <select id="fSource" class="field">
                    <option value="all">Semua jenis</option>
                    <option value="topup"<?= $fSource === 'topup' ? ' selected' : '' ?>>Top Up Game</option>
                    <option value="sosmed"<?= $fSource === 'sosmed' ? ' selected' : '' ?>>Sosmed Booster</option>
                </select>
                <select id="fBrand" class="field"><?= a2_brand_options_html($fSource, $fBrand) ?></select>
                <input id="fQ" class="field" value="<?= htmlspecialchars($fSearch) ?>" placeholder="Cari nama atau ID" autocomplete="off">
            </div>
            <div class="overflow-x-auto mt-3">
                <table class="tbl">
                    <thead><tr>
                        <th>ID &amp; Layanan</th><th>Modal</th><th>Auto Reseller</th><th>Auto Buyer</th><th>Manual Reseller</th><th>Manual Buyer</th><th>Aksi</th>
                    </tr></thead>
                    <tbody id="itemRows">
                    <?= a2_items_html($items, $csrf) ?>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center gap-2 mt-3" id="itemPager"></div>
        </section>
    </div>

<?php elseif ($tab === 'webhook'): ?>
    <div class="space-y-4">
        <section class="card p-4 md:p-5">
            <h2 class="text-sm font-extrabold">Log Webhook</h2>
            <form method="get" class="grid grid-cols-2 lg:grid-cols-4 gap-2 mt-3">
                <input type="hidden" name="tab" value="webhook">
                <select name="ev_status" class="field">
                    <option value="all">Semua status</option>
                    <option value="ok"<?= $evStatus === 'ok' ? ' selected' : '' ?>>Verified</option>
                    <option value="fail"<?= $evStatus === 'fail' ? ' selected' : '' ?>>Gagal</option>
                </select>
                <input class="field" name="ev_q" value="<?= htmlspecialchars($evQ) ?>" placeholder="Cari invoice / event">
                <button class="btn btn-ghost">Filter</button>
            </form>
            <div class="overflow-x-auto mt-3">
                <table class="tbl">
                    <thead><tr><th>Waktu</th><th>Event</th><th>Ref</th><th>Status</th><th>Catatan</th></tr></thead>
                    <tbody>
                    <?php foreach ($events as $ev): ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$ev['created_at']) ?></td>
                        <td class="font-bold"><?= htmlspecialchars((string)$ev['event']) ?></td>
                        <td><?= htmlspecialchars((string)$ev['ref_id']) ?></td>
                        <td><span class="pill <?= !empty($ev['verified']) ? 'pill-ok' : 'pill-bad' ?>"><?= !empty($ev['verified']) ? 'Verified' : 'Gagal' ?></span></td>
                        <td class="text-[#9A9AA4] truncate max-w-[280px]"><?= htmlspecialchars((string)($ev['note'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($events)): ?><tr><td colspan="5" class="text-center text-[#9A9AA4] py-5">Belum ada log.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($evPages > 1): $qs = $_GET; ?>
            <div class="flex items-center gap-2 mt-3">
                <?php for ($p = max(1, $evPage - 2); $p <= min($evPages, $evPage + 2); $p++): $qs['ev_page'] = $p; ?>
                <a href="?<?= htmlspecialchars(http_build_query($qs)) ?>" class="btn btn-ghost !py-1.5 !px-3 <?= $p === $evPage ? '!border-[#0E9594] !text-[#5EEAD4]' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <span class="text-[11px] text-[#9A9AA4]">Halaman <?= $evPage ?> / <?= $evPages ?></span>
            </div>
            <?php endif; ?>
        </section>

        <section class="card p-4 md:p-5">
            <h2 class="text-sm font-extrabold">Tagihan &amp; Pembayaran</h2>
            <form method="get" class="grid grid-cols-2 lg:grid-cols-4 gap-2 mt-3">
                <input type="hidden" name="tab" value="webhook">
                <select name="bill_status" class="field">
                    <option value="all">Semua status</option>
                    <option value="PAID"<?= $billStatus === 'PAID' ? ' selected' : '' ?>>PAID</option>
                    <option value="PENDING"<?= $billStatus === 'PENDING' ? ' selected' : '' ?>>PENDING</option>
                    <option value="EXPIRED"<?= $billStatus === 'EXPIRED' ? ' selected' : '' ?>>EXPIRED</option>
                </select>
                <input class="field" name="bill_q" value="<?= htmlspecialchars($billQ) ?>" placeholder="Cari invoice">
                <button class="btn btn-ghost">Filter</button>
            </form>
            <div class="overflow-x-auto mt-3">
                <table class="tbl">
                    <thead><tr><th>Referensi</th><th>Invoice Lokal</th><th>Channel</th><th>Nominal</th><th>Status</th><th>Dibuat</th></tr></thead>
                    <tbody>
                    <?php foreach ($bills as $bl): ?>
                    <tr>
                        <td class="font-bold"><?= htmlspecialchars((string)$bl['reference_id']) ?></td>
                        <td><?= htmlspecialchars((string)$bl['trx_local']) ?></td>
                        <td><?= htmlspecialchars((string)$bl['channel']) ?></td>
                        <td><?= a2_money($bl['amount_gross'] ?? 0) ?></td>
                        <td><span class="pill <?= strtoupper((string)$bl['status']) === 'PAID' ? 'pill-ok' : (strtoupper((string)$bl['status']) === 'PENDING' ? 'pill-warn' : 'pill-bad') ?>"><?= htmlspecialchars((string)$bl['status']) ?></span></td>
                        <td><?= htmlspecialchars((string)$bl['created_at']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($bills)): ?><tr><td colspan="6" class="text-center text-[#9A9AA4] py-5">Belum ada tagihan.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

<?php else: ?>
    <form method="post" class="space-y-4">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save_api">

        <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
            <section class="card p-4 md:p-5">
                <h2 class="text-sm font-extrabold">Integrasi Arbakti</h2>
                <p class="text-[11px] text-[#9A9AA4] mt-1">Kunci produk &amp; order dipakai saat pesanan dikirim ke Arbakti. Saldo modal Arbakti yang terpakai, bukan saldo PG.</p>
                <label class="flex items-center justify-between gap-3 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2 mt-3">
                    <span class="text-[12px] font-bold">Aktifkan Integrasi Arbakti</span>
                    <span class="switch"><input type="checkbox" name="enabled" <?= $cfg['enabled'] ? 'checked' : '' ?>><span></span></span>
                </label>
                <div class="mt-3"><label class="text-[10px] font-bold text-[#9A9AA4]">Base URL API</label><input class="field mt-1" name="base" value="<?= htmlspecialchars($cfg['base']) ?>"></div>
                <?php foreach ([
                    'api' => ['API Key Produk & Order', $cfg['api_key']],
                    'secret' => ['Webhook Secret Arbakti', $cfg['secret']],
                ] as $field => $info): ?>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]"><?= htmlspecialchars($info[0]) ?></label>
                    <div class="flex gap-2 mt-1">
                        <input class="field cred-input" type="password" name="<?= $field ?>" data-field="<?= $field ?>"
                               value="<?= htmlspecialchars($info[1]) ?>" placeholder="Belum diisi" autocomplete="new-password">
                        <button type="button" class="btn btn-ghost !px-2.5 cred-toggle" data-target="<?= $field ?>" aria-label="Tampilkan <?= htmlspecialchars($info[0]) ?>">
                            <i class="fa-solid fa-eye text-[11px]"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="grid grid-cols-2 gap-2 mt-3">
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Timeout API (detik)</label><input class="field mt-1" type="number" name="timeout" value="<?= (int)$cfg['timeout'] ?>"></div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Kedaluwarsa tagihan (jam)</label><input class="field mt-1" type="number" name="expiry" value="<?= (int)$cfg['expiry'] ?>"></div>
                    <label class="col-span-2 flex items-center justify-between gap-2 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2">
                        <span class="text-[11px] font-bold">Wajib Cek ID Game</span>
                        <span class="switch"><input type="checkbox" name="idgame" <?= ark_setting('arbakti_idgame', '0') === '1' ? 'checked' : '' ?>><span></span></span>
                    </label>
                </div>
            </section>

            <section class="card p-4 md:p-5">
                <h2 class="text-sm font-extrabold">Payment Gateway Mandiri</h2>
                <p class="text-[11px] text-[#9A9AA4] mt-1">Kredensial PG milik admin sendiri (QRIS gateway, Shopee, atau agregator lain). Tagihan checkout memakai kredensial ini.</p>
                <label class="flex items-center justify-between gap-3 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2 mt-3">
                    <span class="text-[12px] font-bold">Pakai Payment Gateway Mandiri</span>
                    <span class="switch"><input type="checkbox" name="pg_enabled" <?= $pg['enabled'] ? 'checked' : '' ?>><span></span></span>
                </label>
                <div class="grid grid-cols-2 gap-2 mt-3">
                    <div class="col-span-2"><label class="text-[10px] font-bold text-[#9A9AA4]">Base URL PG</label>
                        <input class="field mt-1" name="pg_base" value="<?= htmlspecialchars($pg['base']) ?>" placeholder="https://api.pg-anda.com">
                    </div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Partner / Merchant ID</label>
                        <input class="field mt-1" name="pg_partner_id" value="<?= htmlspecialchars($pg['partner']) ?>" placeholder="opsional">
                    </div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Nama PG</label>
                        <select class="field mt-1" name="pg_provider">
                            <option value="generic"<?= $pg['provider'] === 'generic' ? ' selected' : '' ?>>Generik (JSON API)</option>
                            <option value="shopee"<?= $pg['provider'] === 'shopee' ? ' selected' : '' ?>>Shopee / QRIS gateway</option>
                        </select>
                    </div>
                </div>
                <?php foreach ([
                    'pg_api_key' => ['API Key', $pg['api_key']],
                    'pg_secret' => ['Secret Key (penanda tangan request)', $pg['secret']],
                    'pg_webhook_secret' => ['Webhook Secret (verifikasi callback)', $pg['webhook_secret']],
                ] as $field => $info): ?>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]"><?= htmlspecialchars($info[0]) ?></label>
                    <div class="flex gap-2 mt-1">
                        <input class="field cred-input" type="password" name="<?= $field ?>" data-field="<?= $field ?>"
                               value="<?= htmlspecialchars($info[1]) ?>" placeholder="Belum diisi" autocomplete="new-password">
                        <button type="button" class="btn btn-ghost !px-2.5 cred-toggle" data-target="<?= $field ?>" aria-label="Tampilkan <?= htmlspecialchars($info[0]) ?>">
                            <i class="fa-solid fa-eye text-[11px]"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="grid grid-cols-2 gap-2 mt-3">
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Path buat tagihan</label><input class="field mt-1" name="pg_create_path" value="<?= htmlspecialchars($pg['create_path']) ?>"></div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Path cek status</label><input class="field mt-1" name="pg_status_path" value="<?= htmlspecialchars($pg['status_path']) ?>"></div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Mode auth</label>
                        <select class="field mt-1" name="pg_auth_mode">
                            <option value="bearer"<?= $pg['auth'] === 'bearer' ? ' selected' : '' ?>>Authorization: Bearer</option>
                            <option value="x-api-key"<?= $pg['auth'] === 'x-api-key' ? ' selected' : '' ?>>X-Api-Key</option>
                            <option value="none"<?= $pg['auth'] === 'none' ? ' selected' : '' ?>>Tanpa header kunci</option>
                        </select>
                    </div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Tanda tangan request</label>
                        <select class="field mt-1" name="pg_sign_mode">
                            <option value="hmac"<?= $pg['sign'] === 'hmac' ? ' selected' : '' ?>>HMAC SHA256 (X-Signature)</option>
                            <option value="none"<?= $pg['sign'] === 'none' ? ' selected' : '' ?>>Tanpa tanda tangan</option>
                        </select>
                    </div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Channel</label>
                        <select class="field mt-1" name="pg_channel">
                            <?php foreach (['QRIS' => 'QRIS', 'VIRTUAL_ACCOUNT' => 'Virtual Account', 'EWALLET' => 'E-Wallet', 'RETAIL_OUTLET' => 'Gerai retail'] as $k => $v): ?>
                            <option value="<?= $k ?>"<?= $pg['channel'] === $k ? ' selected' : '' ?>><?= $v ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Timeout PG (detik)</label><input class="field mt-1" type="number" name="pg_timeout" value="<?= (int)$pg['timeout'] ?>"></div>
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Kedaluwarsa PG (jam)</label><input class="field mt-1" type="number" name="pg_expiry" value="<?= (int)$pg['expiry'] ?>"></div>
                </div>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">URL Webhook Callback</label>
                    <div class="flex gap-2 mt-1">
                        <input class="field" value="<?= htmlspecialchars($pgCallback) ?>" readonly id="pgWhUrl">
                        <button type="button" class="btn btn-ghost" onclick="copyFrom('pgWhUrl', this)">Salin</button>
                    </div>
                    <p class="text-[10.5px] text-[#6E707A] mt-1.5 leading-relaxed">Daftarkan URL ini di dashboard PG. Callback dikirim ke endpoint yang memverifikasi X-Signature memakai webhook secret lalu menjalankan pesanan otomatis.</p>
                </div>
            </section>
        </div>

        <section class="card p-4 md:p-5">
            <h2 class="text-sm font-extrabold">Status Integrasi</h2>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-2 text-[12px]">
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Kunci produk &amp; order</span><span class="pill <?= $cfg['api_key'] !== '' ? 'pill-ok' : 'pill-bad' ?>"><?= $cfg['api_key'] !== '' ? 'Terpasang' : 'Kosong' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Payment Gateway mandiri</span><span class="pill <?= arb_own_pg_ready() ? 'pill-ok' : 'pill-warn' ?>"><?= arb_own_pg_ready() ? 'Aktif' : 'Belum siap' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Webhook secret Arbakti</span><span class="pill <?= $cfg['secret'] !== '' ? 'pill-ok' : 'pill-warn' ?>"><?= $cfg['secret'] !== '' ? 'Terpasang' : 'Belum' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Webhook secret PG</span><span class="pill <?= ($pg['webhook_secret'] !== '' || $pg['secret'] !== '') ? 'pill-ok' : 'pill-warn' ?>"><?= ($pg['webhook_secret'] !== '' || $pg['secret'] !== '') ? 'Terpasang' : 'Belum' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Cek ID wajib</span><span class="pill <?= ark_setting('arbakti_idgame', '0') === '1' ? 'pill-ok' : 'pill-warn' ?>"><?= ark_setting('arbakti_idgame', '0') === '1' ? 'Aktif' : 'Nonaktif' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Sumber tagihan aktif</span><span class="pill <?= arb_own_pg_ready() ? 'pill-ok' : 'pill-warn' ?>"><?= arb_own_pg_ready() ? 'PG mandiri' : 'PG internal Arbakti' ?></span></div>
            </div>
            <p class="text-[11px] text-[#9A9AA4] mt-4 leading-relaxed">Kunci disimpan di tabel settings dan hanya ditampilkan tersamarkan. Kosongkan isian kalau tidak ingin mengubah nilai lama.</p>
            <div class="flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary">Simpan Pengaturan</button>
                <button type="submit" name="action" value="test" class="btn btn-ghost">Tes Koneksi</button>
            </div>
        </section>
    </form>
<?php endif; ?>
</div>

<script>
function copyFrom(id, btn) {
    var el = document.getElementById(id);
    if (!el || !navigator.clipboard) return;
    navigator.clipboard.writeText(el.value).then(function () {
        if (!btn) return;
        var old = btn.textContent;
        btn.textContent = 'Tersalin';
        setTimeout(function () { btn.textContent = old; }, 1400);
    });
}

(function () {
    // ---------- Lapis 3: filter real-time via AJAX ----------
    var src = document.getElementById('fSource');
    var brand = document.getElementById('fBrand');
    var q = document.getElementById('fQ');
    var rows = document.getElementById('itemRows');
    var pager = document.getElementById('itemPager');
    var total = document.getElementById('itemTotal');
    var wrap = document.querySelector('.card:has(#itemRows)');
    var timer = null;
    var page = 1;

    function renderPager(pages, cur) {
        if (!pager) return;
        pager.innerHTML = '';
        if (pages <= 1) return;
        for (var p = Math.max(1, cur - 2); p <= Math.min(pages, cur + 2); p++) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-ghost !py-1.5 !px-3' + (p === cur ? ' !border-[#0E9594] !text-[#5EEAD4]' : '');
            b.textContent = p;
            b.addEventListener('click', function (v) { return function () { load(v); }; }(p));
            pager.appendChild(b);
        }
        var info = document.createElement('span');
        info.className = 'text-[11px] text-[#9A9AA4]';
        info.textContent = 'Halaman ' + cur + ' / ' + pages;
        pager.appendChild(info);
    }

    function load(p) {
        if (!rows || !src) return;
        page = p || 1;
        var url = 'admin_arbakti.php?ajax=items&source=' + encodeURIComponent(src.value)
            + '&brand=' + encodeURIComponent(brand ? brand.value : '')
            + '&q=' + encodeURIComponent(q ? q.value : '')
            + '&page=' + page;
        rows.style.opacity = '.55';
        fetch(url, { headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || !j.ok) return;
                rows.innerHTML = j.rows;
                if (brand && j.brands) brand.innerHTML = j.brands;
                if (total) total.textContent = j.total.toLocaleString('id-ID') + ' produk';
                renderPager(j.pages, j.page);
            })
            .finally(function () { rows.style.opacity = '1'; });
    }

    if (rows) renderPager(<?= (int)$totalPages ?>, <?= (int)$page ?>);

    if (src) src.addEventListener('change', function () { load(1); });
    if (brand) brand.addEventListener('change', function () { load(1); });
    if (q) q.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { load(1); }, 300);
    });

    // ---------- Saldo: cache + muat ulang via AJAX ----------
    function refreshBalance(btn) {
        if (btn) btn.disabled = true;
        fetch('admin_arbakti.php?ajax=balance', { headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                var val = document.getElementById('balanceValue');
                var at = document.getElementById('balanceAt');
                if (!j || !j.ok) return;
                if (val) val.textContent = 'Rp ' + Number(j.available).toLocaleString('id-ID');
                if (at) at.textContent = 'Cache ' + j.at;
            })
            .finally(function () { if (btn) btn.disabled = false; });
    }
    var rb = document.getElementById('refreshBalance');
    if (rb) rb.addEventListener('click', function () { refreshBalance(rb); });
    document.querySelectorAll('[data-refresh-balance]').forEach(function (b) {
        b.addEventListener('click', function () { refreshBalance(b); });
    });

    // ---------- Kredensial: tombol intip ----------
    document.querySelectorAll('.cred-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.querySelector('.cred-input[data-field="' + btn.getAttribute('data-target') + '"]');
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            var icon = btn.querySelector('i');
            if (icon) icon.className = show ? 'fa-solid fa-eye-slash text-[11px]' : 'fa-solid fa-eye text-[11px]';
        });
    });
})();

</script></script>
</body>
</html>
