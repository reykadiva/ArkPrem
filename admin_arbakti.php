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
$priceJob = null;

function a2_mask($value) {
    $value = (string)$value;
    if ($value === '') return '';
    if (strlen($value) <= 8) return str_repeat('*', strlen($value));
    return substr($value, 0, 4) . str_repeat('*', max(4, strlen($value) - 8)) . substr($value, -4);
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
    $q = mysqli_query($conn, "SELECT * FROM arbakti_products WHERE id=$id AND source IN ('topup','sosmed') LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    if (!$row) return;
    $prices = ark_arbakti_prices((string)$row['source'], (string)$row['brand'], (float)$row['price_modal'], [
        'reseller' => $row['price_manual_reseller'] !== null ? (float)$row['price_manual_reseller'] : null,
        'buyer' => $row['price_manual_buyer'] !== null ? (float)$row['price_manual_buyer'] : null,
    ]);
    $buy = round((float)$prices['buyer']);
    $res = round((float)$prices['reseller']);
    mysqli_query($conn, "UPDATE arbakti_products SET price_buyer=$buy, price_reseller=$res WHERE id=$id AND source IN ('topup','sosmed') LIMIT 1");
}
// ============================================================
// AKSI
// ============================================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!a2_ok()) {
        $flash[] = ['err', 'Sesi form kedaluwarsa. Muat ulang halaman lalu coba lagi.'];
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'sync_prepare') {
            @ini_set('display_errors', '0');
            while (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json; charset=utf-8');
            try {
                $source = strtolower(trim((string)($_POST['source'] ?? 'topup')));
                $result = arb_sync_prepare($source, ['trigger' => 'manual']);
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                echo json_encode([
                    'ok' => false,
                    'error' => 'PHP Error: ' . arb_censor_error_text($e->getMessage())
                ], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        if ($action === 'sync_batch') {
            @ini_set('display_errors', '0');
            while (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json; charset=utf-8');
            try {
                $source = strtolower(trim((string)($_POST['source'] ?? '')));
                $token = (string)($_POST['token'] ?? '');
                $batchIndex = (int)($_POST['batch'] ?? 0);
                $result = arb_sync_batch($source, $token, $batchIndex);
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                echo json_encode([
                    'ok' => false,
                    'error' => 'PHP Error: ' . arb_censor_error_text($e->getMessage())
                ], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        if ($action === 'price_recalc_batch') {
            @ini_set('display_errors', '0');
            while (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json; charset=utf-8');
            try {
                $afterId = (int)($_POST['after_id'] ?? 0);
                $limit = (int)($_POST['limit'] ?? 200);
                $brand = trim((string)($_POST['brand'] ?? ''));
                $source = strtolower(trim((string)($_POST['source'] ?? '')));
                echo json_encode(arb_price_recalc_batch($afterId, $limit, $brand, $source), JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                echo json_encode(['ok' => false, 'error' => arb_censor_error_text($e->getMessage())], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        if ($action === 'save_api') {
            ark_save_setting('arbakti_enabled', isset($_POST['enabled']) ? '1' : '0');
            $base = trim((string)($_POST['base'] ?? ''));
            ark_save_setting('arbakti_base', $base !== '' ? rtrim($base, '/') : ARB_DEFAULT_BASE);
            ark_save_setting('arbakti_timeout', (string)max(5, min(60, (int)($_POST['timeout'] ?? 25))));
            ark_save_setting('arbakti_idgame', isset($_POST['idgame']) ? '1' : '0');
            // Dua key toko; key lama arbakti_api_key tetap utuh sebagai fallback backend.
            arb_apply_store_keys_post($_POST);
            $secretValue = trim((string)($_POST['secret'] ?? ''));
            if ($secretValue !== '') ark_save_setting('arbakti_secret', $secretValue);
            if (!empty($_POST['clear_secret'])) ark_save_setting('arbakti_secret', '');

            // QRIS ShopeePay Merchant (satu-satunya PG).
            $shopeeKey = trim((string)($_POST['shopee_pg_key'] ?? ''));
            if ($shopeeKey !== '') ark_save_setting('shopee_pg_key', $shopeeKey);
            $shopeeBase = trim((string)($_POST['shopee_pg_base'] ?? ''));
            if ($shopeeBase !== '') ark_save_setting('shopee_pg_base', rtrim($shopeeBase, '/'));
            if (!empty($_POST['clear_shopee'])) ark_save_setting('shopee_pg_key', '');
            arb_cfg(true);
            $flash[] = ['ok', 'Pengaturan API dan Payment Gateway disimpan. Kunci lama tetap tersimpan sebagai fallback.'];
        }

        if ($action === 'price_global') {
            ark_save_setting('arbakti_markup_topup_reseller', (string)max(0, min(500, (float)($_POST['topup_reseller'] ?? 15))));
            ark_save_setting('arbakti_markup_topup_buyer', (string)max(0, min(500, (float)($_POST['topup_buyer'] ?? 30))));
            ark_save_setting('arbakti_markup_sosmed_reseller', (string)max(0, min(500, (float)($_POST['sosmed_reseller'] ?? 12))));
            ark_save_setting('arbakti_markup_sosmed_buyer', (string)max(0, min(500, (float)($_POST['sosmed_buyer'] ?? 20))));
            $round = (string)($_POST['round'] ?? 'none');
            ark_save_setting('arbakti_round_topup', in_array($round, ['none', '100', '500'], true) ? $round : 'none');
            $flash[] = ['ok', 'Markup global disimpan. Penghitungan ulang harga dijalankan bertahap di browser agar tidak timeout.'];
            $priceJob = ['brand' => '', 'source' => '', 'label' => 'semua katalog'];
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
                $flash[] = ['ok', 'Aturan markup untuk ' . $brand . ' disimpan. Penghitungan ulang harga brand ini dijalankan bertahap.'];
                $priceJob = ['brand' => $brand, 'source' => '', 'label' => 'brand ' . $brand];
            }
        }

        if ($action === 'price_item') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id > 0) {
                $res = trim((string)($_POST['manual_reseller'] ?? ''));
                $buy = trim((string)($_POST['manual_buyer'] ?? ''));
                $resSql = $res === '' ? 'NULL' : (string)max(0, (float)$res);
                $buySql = $buy === '' ? 'NULL' : (string)max(0, (float)$buy);
                mysqli_query($conn, "UPDATE arbakti_products SET price_manual_reseller=$resSql, price_manual_buyer=$buySql WHERE id=$id AND source IN ('topup','sosmed') LIMIT 1");
                a2_recalc_item($id);
                $flash[] = ['ok', 'Harga item diperbarui.'];
            }
        }

        if ($action === 'price_item_reset') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id > 0) {
                mysqli_query($conn, "UPDATE arbakti_products SET price_manual_reseller=NULL, price_manual_buyer=NULL WHERE id=$id AND source IN ('topup','sosmed') LIMIT 1");
                a2_recalc_item($id);
                $flash[] = ['ok', 'Override item dihapus, harga kembali ke aturan brand atau global.'];
            }
        }

        if ($action === 'test') {
            foreach ([
                'topup' => 'Topup Game',
                'sosmed' => 'Sosmed Booster',
            ] as $scope => $label) {
                $info = arb_api_key_info($scope);
                $keyLabel = 'API Key Toko - Produk & Order (' . $label . ')';
                if (($info['key'] ?? '') === '') {
                    $flash[] = ['err', $keyLabel . ' belum diisi.'];
                    continue;
                }
                $via = ($info['source'] ?? '') === 'legacy' ? ' (fallback key lama)' : ' (key baru)';
                $who = arb_whoami($scope);
                if (!empty($who['ok'])) {
                    $flash[] = ['ok', $keyLabel . ' valid' . $via . ': ' . (string)($who['data']['username'] ?? '-')];
                } else {
                    $flash[] = ['err', $keyLabel . ' gagal' . $via . ': ' . arb_censor_error_text((string)($who['error'] ?? 'Gagal membaca profil.'))];
                }
            }

            $skey = function_exists('shopee_key') ? shopee_key() : '';
            if ($skey !== '') {
                $flash[] = ['ok', 'API Key ShopeePay Merchant tersimpan (' . strlen($skey) . ' karakter).'];
            } else {
                $flash[] = ['err', 'API Key ShopeePay Merchant belum diisi.'];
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
$shopeeKeyVal = function_exists('shopee_key') ? shopee_key() : '';
$shopeeCallback = function_exists('shopee_callback_url') ? shopee_callback_url() : '';
$shopeeBaseVal = trim((string)ark_setting('shopee_pg_base', 'https://arbakti.id'));
$cronStatus = arb_cron_status_get();
$manualSyncStatus = arb_sync_status_all();
$syncQuota = arb_sync_quota_peek();
$activeSync = arb_sync_active_get();
$nokosLocalStats = $tab === 'katalog' ? arb_nokos_local_stats() : null;
// Sesi admin sudah selesai membaca data, kunci dilepas supaya AJAX tidak antre.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$pricing = ark_arbakti_pricing();

if (!function_exists('a2_items_html')) {
    function a2_items_html(array $items, $csrf) {
        ob_start();
        foreach ($items as $it):
            $iid = (int)$it['id'];
            $server = (string)($it['sosmed_server'] ?? '');
            ?>
            <tr>
                <td data-label="ID &amp; Layanan">
                    <div class="font-bold truncate max-w-[320px]" title="<?= htmlspecialchars($it['name']) ?>"><?= htmlspecialchars($it['name']) ?></div>
                    <div class="text-[10.5px] text-[#8B8B93]">#<?= $iid ?> · <?= htmlspecialchars((string)($it['ext_id'] ?? '')) ?><?= $server !== '' ? ' · ' . htmlspecialchars($server) : '' ?></div>
                </td>
                <td data-label="Modal"><?= a2_money($it['price_modal']) ?></td>
                <td data-label="Auto Reseller" class="text-[#5EEAD4]"><?= a2_money($it['price_reseller']) ?></td>
                <td data-label="Auto Buyer" class="text-[#5EEAD4]"><?= a2_money($it['price_buyer']) ?></td>
                <td data-label="Manual Reseller (%)">
                    <input form="it-<?= $iid ?>" class="field !py-1 !text-[11px] rtable-input" style="width:90px" name="manual_reseller" type="number" step="any" value="<?= ($it['price_manual_reseller'] ?? null) !== null ? (float)$it['price_manual_reseller'] : '' ?>" placeholder="auto">
                </td>
                <td data-label="Manual Buyer (%)">
                    <input form="it-<?= $iid ?>" class="field !py-1 !text-[11px] rtable-input" style="width:90px" name="manual_buyer" type="number" step="any" value="<?= ($it['price_manual_buyer'] ?? null) !== null ? (float)$it['price_manual_buyer'] : '' ?>" placeholder="auto">
                </td>
                <td data-label="Aksi">
                    <form id="it-<?= $iid ?>" method="post" class="inline item-action-form">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="price_item">
                        <input type="hidden" name="item_id" value="<?= $iid ?>">
                        <button class="btn btn-primary !py-1.5 !px-2.5 !text-[11px]">Simpan</button>
                    </form>
                    <form method="post" class="inline item-action-form">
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
        $html = '<option value="">Semua brand</option>';
        if (!in_array($source, ['', 'all', 'topup', 'sosmed'], true)) return $html;
        $sql = "SELECT source, brand, COUNT(*) c FROM arbakti_products WHERE brand<>'' AND source IN ('topup','sosmed')";
        if ($source === 'topup' || $source === 'sosmed') {
            $src = mysqli_real_escape_string($conn, $source);
            $sql .= " AND source='$src'";
        }
        $sql .= " GROUP BY source, brand ORDER BY brand ASC";
        $q = mysqli_query($conn, $sql);
        if ($q) while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
        foreach ($rows as $r) {
            $label = $r['source'] === 'sosmed' ? $r['brand'] . ' · Sosmed' : $r['brand'];
            $sel = (string)$r['brand'] === $selected ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($r['brand']) . '"' . $sel . '>' . htmlspecialchars($label) . ' (' . (int)($r['c'] ?? 0) . ')</option>';
        }
        return $html;
    }
}

if (!function_exists('a2_catalog_query')) {
    function a2_catalog_query($source, $brand, $search, $page, $perPage = 30) {
        if (!in_array($source, ['', 'all', 'topup', 'sosmed'], true)) {
            return ['items' => [], 'total' => 0, 'pages' => 1, 'page' => 1];
        }
        $where = ["source IN ('topup','sosmed')"];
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


// ------------------------------------------------------------
// AJAX: saldo live dan daftar item katalog
// ------------------------------------------------------------
$ajax = (string)($_GET['ajax'] ?? '');
if ($ajax !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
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
$qrisPendingCount = 0;
$qrisPendingSum = 0;
$qrisPaidCount = 0;
$qrisPaidSum = 0;
try {
    $q = mysqli_query($conn, "SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM shopee_invoices WHERE status='pending'");
    if ($q) { $r = mysqli_fetch_assoc($q); $qrisPendingCount = (int)$r['c']; $qrisPendingSum = (int)$r['s']; }
    $q = mysqli_query($conn, "SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM shopee_invoices WHERE status='paid' AND DATE(paid_at)=CURDATE()");
    if ($q) { $r = mysqli_fetch_assoc($q); $qrisPaidCount = (int)$r['c']; $qrisPaidSum = (int)$r['s']; }
} catch (Throwable $e) {
    error_log('admin_arbakti qris stats: ' . $e->getMessage());
}

// Saldo Arbakti
$arbaktiBalance = 0;
$arbaktiBalanceError = '';
try {
    $balanceScope = (arb_api_key_info('topup')['key'] ?? '') !== '' ? 'topup' : 'sosmed';
    $whoami = arb_whoami($balanceScope);
    if (!empty($whoami['ok']) && is_array($whoami['data'])) {
        // Coba berbagai kemungkinan path balance
        if (isset($whoami['data']['balance'])) {
            $arbaktiBalance = (float)$whoami['data']['balance'];
        } elseif (isset($whoami['data']['saldo'])) {
            $arbaktiBalance = (float)$whoami['data']['saldo'];
        } elseif (isset($whoami['data']['wallet_balance'])) {
            $arbaktiBalance = (float)$whoami['data']['wallet_balance'];
        } elseif (isset($whoami['data']['user']['balance'])) {
            $arbaktiBalance = (float)$whoami['data']['user']['balance'];
        } else {
            // Debug: tampilkan structure jika balance tidak ditemukan
            $arbaktiBalanceError = 'Field balance tidak ditemukan. Keys: ' . implode(', ', array_keys($whoami['data']));
        }
    } elseif (!empty($whoami['error'])) {
        $arbaktiBalanceError = $whoami['error'];
    } else {
        $arbaktiBalanceError = 'Response tidak valid atau kosong';
    }
} catch (Throwable $e) {
    $arbaktiBalanceError = 'Exception: ' . $e->getMessage();
}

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
    $q = mysqli_query($conn, "SELECT source, brand, COUNT(*) c FROM arbakti_products WHERE brand<>'' AND source IN ('topup','sosmed') GROUP BY source, brand ORDER BY brand ASC");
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
    if ($billStatus !== 'all') $billWhere[] = "status='" . a2_esc(strtolower($billStatus)) . "'";
    if ($billQ !== '') $billWhere[] = "(transaction_id LIKE '%" . a2_esc($billQ) . "%' OR trx_local LIKE '%" . a2_esc($billQ) . "%')";
    $q = mysqli_query($conn, "SELECT * FROM shopee_invoices WHERE " . implode(' AND ', $billWhere) . " ORDER BY id DESC LIMIT 20");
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
    <title>Arbakti · <?= htmlspecialchars(ark_setting('web_name', 'ArkPrem')) ?></title>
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
        @media (max-width: 767px) {
            table.rtable thead { display:none; }
            table.rtable, table.rtable tbody, table.rtable tr, table.rtable td { display:block; width:100%; }
            table.rtable tr { background:#18181B; border:1px solid #323236; border-radius:12px; padding:10px 12px; margin-bottom:10px; }
            table.rtable td { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:6px 0; border-bottom:1px solid #27272A; text-align:right; }
            table.rtable td:last-child { border-bottom:none; padding-top:10px; }
            table.rtable td::before { content:attr(data-label); font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#9A9AA4; text-align:left; flex-shrink:0; }
            table.rtable td[data-label="ID & Layanan"] { display:block; text-align:left; }
            table.rtable td[data-label="ID & Layanan"]::before { display:none; }
            table.rtable .rtable-input { width:120px !important; }
        }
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
            <form method="post" action="logout.php" class="inline m-0">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(ark_logout_csrf()) ?>">
                <input type="hidden" name="type" value="admin">
                <button type="submit" class="btn btn-danger"><i class="fa-solid fa-power-off text-[11px]"></i><span class="hidden md:inline">Logout</span></button>
            </form>
        </div>
    </div>
</header>

<div class="max-w-[1360px] mx-auto px-4 md:px-8 py-5">
    <?php foreach ($flash as $f): ?>
    <div class="mb-3 px-4 py-3 rounded-xl text-xs font-bold <?= $f[0] === 'ok' ? 'bg-[#0E9594]/10 border border-[#0E9594]/40 text-[#5EEAD4]' : 'bg-[#C9411F]/10 border border-[#C9411F]/40 text-[#FF9B86]' ?>"><?= htmlspecialchars($f[1]) ?></div>
    <?php endforeach; ?>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 mb-4">
        <div class="card p-4">
            <p class="text-[10px] font-bold uppercase tracking-wide text-[#9A9AA4]">QRIS Menunggu Dibayar</p>
            <h2 class="text-xl font-extrabold mt-1"><?= a2_money($qrisPendingSum) ?></h2>
            <p class="text-[10.5px] text-[#9A9AA4] mt-1"><?= (int)$qrisPendingCount ?> tagihan pending</p>
        </div>
        <div class="card p-4">
            <p class="text-[10px] font-bold uppercase tracking-wide text-[#9A9AA4]">QRIS Lunas Hari Ini</p>
            <h2 class="text-xl font-extrabold mt-1"><?= a2_money($qrisPaidSum) ?></h2>
            <p class="text-[10.5px] text-[#9A9AA4] mt-1"><?= (int)$qrisPaidCount ?> tagihan paid</p>
        </div>
        <div class="card p-4">
            <p class="text-[10px] font-bold uppercase tracking-wide text-[#9A9AA4]">Saldo Arbakti</p>
            <?php if ($arbaktiBalanceError): ?>
            <h2 class="text-sm font-bold mt-1 text-[#FF9B86]">Error</h2>
            <p class="text-[10.5px] text-[#9A9AA4] mt-1"><?= htmlspecialchars($arbaktiBalanceError) ?></p>
            <?php else: ?>
            <h2 class="text-xl font-extrabold mt-1"><?= a2_money($arbaktiBalance) ?></h2>
            <p class="text-[10.5px] text-[#9A9AA4] mt-1">Saldo akun Arbakti aktif</p>
            <?php endif; ?>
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
                    <h2 class="text-sm font-extrabold">Sinkronisasi Katalog per Kategori</h2>
                    <p class="text-[11px] text-[#9A9AA4] mt-1">Upsert dibatch agar aman timeout. Produk Nokos/OTP dilewati sebelum masuk database. Produk yang hilang hanya dinonaktifkan bila respons lengkap, HTTP 200, valid, dan tidak terpotong.</p>
                </div>
            </div>
            <div class="grid gap-2 sm:grid-cols-2 mt-3">
                <button type="button" id="btnSyncTopup" class="btn btn-primary w-full" onclick="startBatchSync('topup')">
                    <i class="fa-solid fa-gamepad text-[11px]"></i> Sync Top Up Game
                </button>
                <button type="button" id="btnSyncSosmed" class="btn btn-primary w-full" onclick="startBatchSync('sosmed')">
                    <i class="fa-solid fa-share-nodes text-[11px]"></i> Sync Sosmed Booster
                </button>
            </div>
            <p class="text-[10.5px] text-[#FDBA74] mt-2">Satu kategori satu request. Upsert bertahap per <?= (int)arb_sync_batch_size() ?> baris; tombol tidak mengirim field harga massal sehingga aman dari max_input_vars.</p>

            <div class="mt-4 rounded-xl border border-[#323236] bg-[#1B1B1E] p-3 text-[11px]">
                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <h3 class="text-[12px] font-extrabold text-white">Status Eksekusi Cron &amp; Sinkron</h3>
                    <span class="pill <?= !empty($activeSync) ? 'pill-warn' : 'pill-ok' ?>"><?= !empty($activeSync) ? 'Sinkron berjalan' : 'Siap' ?></span>
                </div>
                <?php if (empty($cronStatus) && empty($manualSyncStatus)): ?>
                <p class="text-[#9A9AA4] mt-2">Belum ada catatan eksekusi. Jalankan <code>php cron_arbakti.php</code> dari CLI atau tekan salah satu tombol sync.</p>
                <?php else: ?>
                    <?php if (!empty($cronStatus)): ?>
                    <div class="mt-2 text-[#E4E4E7]">
                        <span class="text-[#9A9AA4]">Cron terakhir:</span>
                        <strong><?= htmlspecialchars((string)($cronStatus['finished_at'] ?? ($cronStatus['started_at'] ?? '-'))) ?></strong>
                        · status <strong><?= htmlspecialchars((string)($cronStatus['status'] ?? '-')) ?></strong>
                        <?php if (!empty($cronStatus['error'])): ?>
                        · <span class="text-[#FCA5A5]"><?= htmlspecialchars((string)$cronStatus['error']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="mt-2 space-y-1.5">
                    <?php
                    $srcLabels = ['topup' => 'Top Up Game', 'sosmed' => 'Sosmed Booster'];
                    foreach ($srcLabels as $srcKey => $srcLabel):
                        $st = $manualSyncStatus[$srcKey] ?? null;
                        if (empty($st) && isset($cronStatus['categories'][$srcKey]) && is_array($cronStatus['categories'][$srcKey])) $st = $cronStatus['categories'][$srcKey];
                        if (!is_array($st)) continue;
                    ?>
                        <div class="rounded-lg bg-[#151517] border border-[#2A2A2E] px-3 py-2">
                            <div class="font-bold text-[#E4E4E7]"><?= htmlspecialchars($srcLabel) ?>
                                <span class="pill <?= !empty($st['ok']) ? 'pill-ok' : 'pill-bad' ?> ml-1"><?= !empty($st['ok']) ? 'OK' : 'Gagal' ?></span>
                            </div>
                            <div class="text-[#9A9AA4] mt-0.5">
                                <?= htmlspecialchars((string)($st['finished_at'] ?? ($st['at'] ?? '-'))) ?>
                                · HTTP <?= (int)($st['http'] ?? 0) ?>
                                · ditarik <?= (int)($st['pulled'] ?? 0) ?>
                                · baru <?= (int)($st['inserted'] ?? 0) ?>
                                · diperbarui <?= (int)($st['updated'] ?? 0) ?>
                                · dinonaktifkan <?= (int)($st['deactivated'] ?? 0) ?>
                                · Nokos dilewati <?= (int)($st['nokos_skipped'] ?? 0) ?>
                            </div>
                            <?php if (!empty($st['error'])): ?><div class="text-[#FCA5A5] mt-0.5"><?= htmlspecialchars((string)$st['error']) ?></div><?php endif; ?>
                            <?php if (!empty($st['warning'])): ?><div class="text-[#FDBA74] mt-0.5"><?= htmlspecialchars((string)$st['warning']) ?></div><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="mt-2 text-[#9A9AA4] leading-relaxed">
                    Kuota sinkron hari ini: <strong class="text-[#E4E4E7]"><?= (int)($syncQuota['total'] ?? 0) ?>/<?= (int)($syncQuota['limit'] ?? 0) ?></strong> request (sisa <?= (int)($syncQuota['remaining'] ?? 0) ?>).
                    <?php if (is_array($nokosLocalStats) && !empty($nokosLocalStats['ok'])): ?>
                    <br>Sisa data Nokos lokal: <strong class="text-[#E4E4E7]"><?= (int)$nokosLocalStats['total'] ?></strong> baris (<?= (int)$nokosLocalStats['active'] ?> masih aktif). Data tidak dihapus otomatis.
                    <?php endif; ?>
                    <br>Jadwal cron cPanel aman: <code>0 3,15 * * *</code> (2x sehari = 4 request sinkron/hari, di bawah kuota 10). Sinkron juga dibatasi internal 12 jam dan maksimal <?= (int)($syncQuota['limit'] ?? 8) ?> request/hari.
                </div>
            </div>
        </section>

        <section class="card p-4 md:p-5">
            <div class="flex items-start justify-between gap-3 flex-wrap">
                <div>
                    <h2 class="text-sm font-extrabold">Lapis 1 · Global Default Markup &amp; Pembulatan</h2>
                    <p class="text-[11px] text-[#9A9AA4] mt-1">Berlaku untuk semua produk yang tidak punya aturan brand atau override item.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-ghost !py-1.5 !px-2.5 !text-[11px]" onclick="startPriceRecalc('', 'topup')">Hitung Ulang Harga Top Up</button>
                    <button type="button" class="btn btn-ghost !py-1.5 !px-2.5 !text-[11px]" onclick="startPriceRecalc('', 'sosmed')">Hitung Ulang Harga Sosmed</button>
                </div>
            </div>
            <p id="priceRecalcStatus" class="text-[11px] text-[#9A9AA4] mt-2" role="status" aria-live="polite"></p>
            <form method="post" class="grid grid-cols-2 lg:grid-cols-6 gap-3 mt-4">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="price_global">
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Top Up · Reseller %</label><input class="field mt-1" type="number" step="any" name="topup_reseller" value="<?= (float)$pricing['topup']['reseller'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Top Up · Buyer %</label><input class="field mt-1" type="number" step="any" name="topup_buyer" value="<?= (float)$pricing['topup']['buyer'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Sosmed · Reseller %</label><input class="field mt-1" type="number" step="any" name="sosmed_reseller" value="<?= (float)$pricing['sosmed']['reseller'] ?>"></div>
                <div><label class="text-[10px] font-bold text-[#9A9AA4]">Sosmed · Buyer %</label><input class="field mt-1" type="number" step="any" name="sosmed_buyer" value="<?= (float)$pricing['sosmed']['buyer'] ?>"></div>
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
            <h2 class="text-sm font-extrabold">Lapis 2 · Aturan Markup per Brand / Platform</h2>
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
                    <span class="text-[10.5px] text-[#9A9AA4]">R <?= $rule['reseller'] === null ? '-' : (float)$rule['reseller'] . '%' ?> · B <?= $rule['buyer'] === null ? '-' : (float)$rule['buyer'] . '%' ?></span>
                    <button class="text-[10px] font-bold text-[#FCA5A5] hover:underline" title="Reset ke global">Reset</button>
                </form>
                <?php endforeach; ?>
                <?php if (empty($pricing['rules'])): ?><p class="text-[11.5px] text-[#9A9AA4]">Belum ada aturan khusus. Semua brand memakai nilai global.</p><?php endif; ?>
            </div>
        </section>

        <section class="card p-4 md:p-5">
            <div class="flex items-center justify-between gap-3 flex-wrap">
                <h2 class="text-sm font-extrabold">Lapis 3 · Override Harga Manual per Item</h2>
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
                <table class="tbl rtable">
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
                    <option value="paid"<?= $billStatus === 'paid' ? ' selected' : '' ?>>paid</option>
                    <option value="pending"<?= $billStatus === 'pending' ? ' selected' : '' ?>>pending</option>
                    <option value="expired"<?= $billStatus === 'expired' ? ' selected' : '' ?>>expired</option>
                    <option value="cancelled"<?= $billStatus === 'cancelled' ? ' selected' : '' ?>>cancelled</option>
                </select>
                <input class="field" name="bill_q" value="<?= htmlspecialchars($billQ) ?>" placeholder="Cari invoice">
                <button class="btn btn-ghost">Filter</button>
            </form>
            <div class="overflow-x-auto mt-3">
                <table class="tbl">
                    <thead><tr><th>Transaction ID</th><th>Invoice Lokal</th><th>Metode</th><th>Nominal</th><th>Status</th><th>Dibuat</th></tr></thead>
                    <tbody>
                    <?php foreach ($bills as $bl): ?>
                    <tr>
                        <td class="font-bold mono text-[11px]"><?= htmlspecialchars((string)$bl['transaction_id']) ?></td>
                        <td><?= htmlspecialchars((string)$bl['trx_local']) ?></td>
                        <td>QRIS ShopeePay</td>
                        <td><?= a2_money($bl['amount'] ?? 0) ?></td>
                        <td><span class="pill <?= (string)$bl['status'] === 'paid' ? 'pill-ok' : ((string)$bl['status'] === 'pending' ? 'pill-warn' : 'pill-bad') ?>"><?= htmlspecialchars((string)$bl['status']) ?></span></td>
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
                <p class="text-[11px] text-[#9A9AA4] mt-1">Dua API Key Toko dipisah per kategori. Top Up Game, order Top Up, dan Cek ID memakai key Topup Game; Sosmed Booster memakai key Sosmed Booster. Key lama tetap menjadi fallback backend tanpa ditampilkan di form.</p>
                <label class="flex items-center justify-between gap-3 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2 mt-3">
                    <span class="text-[12px] font-bold">Aktifkan Integrasi Arbakti</span>
                    <span class="switch"><input type="checkbox" name="enabled" <?= $cfg['enabled'] ? 'checked' : '' ?>><span></span></span>
                </label>
                <div class="mt-3"><label class="text-[10px] font-bold text-[#9A9AA4]">Base URL API</label><input class="field mt-1" name="base" value="<?= htmlspecialchars($cfg['base']) ?>"></div>
                <?= arb_render_store_key_inputs() ?>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">Webhook Secret Status Pesanan</label>
                    <div class="flex gap-2 mt-1">
                        <input class="field cred-input" type="password" name="secret" data-field="secret"
                               value="" placeholder="<?= $cfg['secret'] !== '' ? 'Terpasang, kosongkan jika tidak ingin mengubah' : 'Belum diisi' ?>" autocomplete="new-password">
                        <button type="button" class="btn btn-ghost !px-2.5 cred-toggle" data-target="secret" aria-label="Tampilkan Webhook Secret Status Pesanan">
                            <i class="fa-solid fa-eye text-[11px]"></i>
                        </button>
                    </div>
                    <label class="flex items-center gap-2 mt-2 text-[10.5px] text-[#9A9AA4]"><input type="checkbox" name="clear_secret" value="1"> Kosongkan webhook secret tersimpan</label>
                </div>
                <div class="grid grid-cols-2 gap-2 mt-3">
                    <div><label class="text-[10px] font-bold text-[#9A9AA4]">Timeout API (detik)</label><input class="field mt-1" type="number" name="timeout" value="<?= (int)$cfg['timeout'] ?>"></div>
                    <label class="col-span-2 flex items-center justify-between gap-2 bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2">
                        <span class="text-[11px] font-bold">Wajib Cek ID Game</span>
                        <span class="switch"><input type="checkbox" name="idgame" <?= ark_setting('arbakti_idgame', '0') === '1' ? 'checked' : '' ?>><span></span></span>
                    </label>
                </div>
            </section>

            <section class="card p-4 md:p-5">
                <h2 class="text-sm font-extrabold">QRIS ShopeePay Merchant</h2>
                <p class="text-[11px] text-[#9A9AA4] mt-1">Satu-satunya jalur pembayaran. Semua invoice memakai QRIS ini, tanpa pilihan channel.</p>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">API Key PG ShopeePay Merchant</label>
                    <div class="flex gap-2 mt-1">
                        <input class="field cred-input" type="password" name="shopee_pg_key" data-field="shopee_pg_key"
                               value="" placeholder="<?= $shopeeKeyVal !== '' ? 'Terpasang, kosongkan jika tidak ingin mengubah' : 'Belum diisi' ?>" autocomplete="new-password">
                        <button type="button" class="btn btn-ghost !px-2.5 cred-toggle" data-target="shopee_pg_key" aria-label="Tampilkan API Key ShopeePay">
                            <i class="fa-solid fa-eye text-[11px]"></i>
                        </button>
                    </div>
                    <label class="flex items-center gap-2 mt-2 text-[10.5px] text-[#9A9AA4]"><input type="checkbox" name="clear_shopee" value="1"> Kosongkan key tersimpan</label>
                </div>
                <div class="mt-3"><label class="text-[10px] font-bold text-[#9A9AA4]">Base URL PG</label>
                    <input class="field mt-1" name="shopee_pg_base" value="<?= htmlspecialchars($shopeeBaseVal) ?>" placeholder="https://arbakti.id">
                </div>
                <div class="mt-3">
                    <label class="text-[10px] font-bold text-[#9A9AA4]">URL Webhook Callback</label>
                    <div class="flex gap-2 mt-1">
                        <input class="field" value="<?= htmlspecialchars($shopeeCallback) ?>" readonly id="pgWhUrl">
                        <button type="button" class="btn btn-ghost" onclick="copyFrom('pgWhUrl', this)">Salin</button>
                    </div>
                    <p class="text-[10.5px] text-[#6E707A] mt-1.5 leading-relaxed">Daftarkan URL ini di dashboard Arbakti. Callback memakai tanda tangan md5(transactionId + status + apikey).</p>
                </div>
                <div class="mt-3 grid grid-cols-2 gap-2 text-[11px]">
                    <div class="bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2"><b class="block text-[10px] text-[#9A9AA4] uppercase">Create</b>POST /api/v1/payment/shopee/create</div>
                    <div class="bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2"><b class="block text-[10px] text-[#9A9AA4] uppercase">Status</b>POST /api/v1/payment/shopee/status</div>
                    <div class="bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2"><b class="block text-[10px] text-[#9A9AA4] uppercase">Cancel</b>POST /api/v1/payment/shopee/cancel</div>
                    <div class="bg-[#1B1B1E] border border-[#323236] rounded-xl px-3 py-2"><b class="block text-[10px] text-[#9A9AA4] uppercase">Event</b>shopee.success / expired / cancelled</div>
                </div>
            </section>
        </div>

        <section class="card p-4 md:p-5">
            <h2 class="text-sm font-extrabold">Status Integrasi</h2>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-2 text-[12px]">
                <?php foreach ([
                    'topup' => 'API Key Toko - Produk & Order (Topup Game)',
                    'sosmed' => 'API Key Toko - Produk & Order (Sosmed Booster)',
                ] as $keyScope => $keyLabel):
                    $keyInfo = arb_api_key_info($keyScope);
                ?>
                <div class="flex items-center justify-between gap-2"><span class="text-[#9A9AA4]"><?= $keyLabel ?></span><span class="pill <?= arb_key_status_pill($keyInfo) ?> whitespace-nowrap"><?= arb_key_status_label($keyInfo) ?></span></div>
                <?php endforeach; ?>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">API Key ShopeePay</span><span class="pill <?= $shopeeKeyVal !== '' ? 'pill-ok' : 'pill-bad' ?>"><?= $shopeeKeyVal !== '' ? 'Terpasang' : 'Kosong' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Webhook secret status pesanan</span><span class="pill <?= $cfg['secret'] !== '' ? 'pill-ok' : 'pill-warn' ?>"><?= $cfg['secret'] !== '' ? 'Terpasang' : 'Belum' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Metode pembayaran</span><span class="pill pill-ok">QRIS ShopeePay</span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Cek ID wajib</span><span class="pill <?= ark_setting('arbakti_idgame', '0') === '1' ? 'pill-ok' : 'pill-warn' ?>"><?= ark_setting('arbakti_idgame', '0') === '1' ? 'Aktif' : 'Nonaktif' ?></span></div>
                <div class="flex items-center justify-between"><span class="text-[#9A9AA4]">Base URL PG</span><span class="text-[11px] mono"><?= htmlspecialchars($shopeeBaseVal) ?></span></div>
            </div>
            <p class="text-[11px] text-[#9A9AA4] mt-4 leading-relaxed">Kunci disimpan di tabel settings dan tidak pernah dicetak ke HTML. Kosongkan isian kalau tidak ingin mengubah nilai lama. Tes Koneksi menguji key Topup Game dan Sosmed Booster secara terpisah.</p>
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
    var page = <?= (int)$page ?>;

    function currentFilterQuery(p) {
        return 'tab=katalog&f_source=' + encodeURIComponent(src ? src.value : 'all')
            + '&f_brand=' + encodeURIComponent(brand ? brand.value : '')
            + '&f_q=' + encodeURIComponent(q ? q.value : '')
            + '&page=' + (p || page || 1);
    }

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
        if (window.history && history.replaceState) {
            history.replaceState(null, '', 'admin_arbakti.php?' + currentFilterQuery(page));
        }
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
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.classList || !form.classList.contains('item-action-form')) return;
        form.action = 'admin_arbakti.php?' + currentFilterQuery(page);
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

// ---------- Batch Sync per kategori ----------
var ADMIN_CSRF = <?= json_encode((string)$csrf) ?>;
var syncModalEl = null;

function setSyncButtons(disabled) {
    ['btnSyncTopup', 'btnSyncSosmed'].forEach(function (id) {
        var b = document.getElementById(id);
        if (b) b.disabled = !!disabled;
    });
}

function ensureSyncModal() {
    if (syncModalEl) return syncModalEl;
    syncModalEl = document.createElement('div');
    syncModalEl.id = 'syncModal';
    syncModalEl.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.85);z-index:9999;display:flex;align-items:center;justify-content:center;padding:16px;';
    var box = document.createElement('div');
    box.style.cssText = 'background:#1E1E20;border:1px solid #323236;border-radius:16px;max-width:640px;width:100%;max-height:90vh;overflow:auto;padding:20px;';
    var head = document.createElement('div');
    head.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;';
    var title = document.createElement('h3');
    title.textContent = 'Sinkronisasi Katalog Bertahap';
    title.style.cssText = 'font-size:14px;font-weight:800;color:#fff;';
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn btn-ghost !py-1.5 !px-3 !text-[11px]';
    close.textContent = 'Tutup';
    close.addEventListener('click', closeSyncModal);
    head.appendChild(title);
    head.appendChild(close);
    var summary = document.createElement('div');
    summary.id = 'syncSummary';
    summary.style.cssText = 'background:#151517;border:1px solid #34343A;border-radius:12px;padding:12px;margin-bottom:14px;font-size:12px;color:#9A9AA4;line-height:1.6;white-space:pre-line;';
    var barOuter = document.createElement('div');
    barOuter.style.cssText = 'background:#151517;border:1px solid #34343A;border-radius:8px;height:24px;overflow:hidden;margin-bottom:14px;';
    var bar = document.createElement('div');
    bar.id = 'syncProgress';
    bar.style.cssText = 'background:#0E9594;height:100%;width:0%;transition:width .25s;color:#08201f;font-size:10px;font-weight:800;display:flex;align-items:center;justify-content:center;';
    barOuter.appendChild(bar);
    var detail = document.createElement('div');
    detail.id = 'syncDetail';
    detail.style.cssText = 'font-size:11px;color:#9A9AA4;line-height:1.6;white-space:pre-line;';
    box.appendChild(head);
    box.appendChild(summary);
    box.appendChild(barOuter);
    box.appendChild(detail);
    syncModalEl.appendChild(box);
    document.body.appendChild(syncModalEl);
    return syncModalEl;
}

function syncPost(params) {
    return fetch('admin_arbakti.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(params).toString()
    }).then(function (r) {
        return r.text().then(function (text) {
            var data = null;
            try { data = JSON.parse(text); } catch (e) {}
            if (!r.ok) throw new Error('HTTP ' + r.status + ': ' + (data && data.error ? data.error : text.substring(0, 200)));
            if (!data) throw new Error('Respons server bukan JSON: ' + text.substring(0, 200));
            return data;
        });
    });
}

function syncFail(message) {
    var summary = document.getElementById('syncSummary');
    if (summary) summary.textContent = 'Gagal: ' + message;
    setSyncButtons(false);
}

function startBatchSync(source) {
    var modal = ensureSyncModal();
    modal.style.display = 'flex';
    setSyncButtons(true);
    document.getElementById('syncProgress').style.width = '0%';
    document.getElementById('syncProgress').textContent = '';
    document.getElementById('syncSummary').textContent = 'Mempersiapkan data ' + (source === 'sosmed' ? 'Sosmed Booster' : 'Top Up Game') + '...';
    document.getElementById('syncDetail').textContent = '';
    syncPost({ csrf: ADMIN_CSRF, action: 'sync_prepare', source: source })
        .then(function (data) {
            if (!data.ok) { syncFail(data.error || 'Gagal mempersiapkan sinkron.'); return; }
            window.syncStats = {
                source: source,
                label: data.label || source,
                token: data.token,
                totalBatches: data.batch_count || 0,
                completed: 0,
                inserted: 0,
                updated: 0,
                startedAt: Date.now()
            };
            var lines = [
                'Kategori: ' + window.syncStats.label,
                'HTTP: ' + data.http + ' · Ditarik: ' + Number(data.pulled || 0).toLocaleString('id-ID') + ' · Lolos filter: ' + Number(data.prepared || 0).toLocaleString('id-ID'),
                'Nokos dilewati: ' + Number(data.nokos_skipped || 0).toLocaleString('id-ID') + ' · Filtered: ' + Number(data.filtered_skipped || 0).toLocaleString('id-ID') + ' · Invalid: ' + Number(data.invalid_skipped || 0).toLocaleString('id-ID'),
                'Batch: ' + window.syncStats.totalBatches + ' × ' + Number(data.batch_size || 0).toLocaleString('id-ID') + ' baris'
            ];
            if (data.warning) lines.push('Peringatan: ' + data.warning);
            document.getElementById('syncSummary').textContent = lines.join('\n');
            if (window.syncStats.totalBatches <= 0) { syncFail('Tidak ada batch untuk diproses.'); return; }
            processBatch(0);
        })
        .catch(function (err) { syncFail(err.message || String(err)); });
}

function processBatch(index) {
    var stats = window.syncStats;
    if (!stats) return;
    if (index >= stats.totalBatches) { finishSync(null); return; }
    var progress = Math.round((index / stats.totalBatches) * 100);
    document.getElementById('syncProgress').style.width = progress + '%';
    document.getElementById('syncProgress').textContent = progress + '%';
    document.getElementById('syncDetail').textContent = 'Memproses batch ' + (index + 1) + ' / ' + stats.totalBatches + '...';
    syncPost({ csrf: ADMIN_CSRF, action: 'sync_batch', source: stats.source, token: stats.token, batch: index })
        .then(function (data) {
            if (!data.ok) { syncFail(data.error || 'Batch gagal diproses.'); return; }
            stats.inserted += Number(data.batch_inserted || 0);
            stats.updated += Number(data.batch_updated || 0);
            stats.completed = Number(data.completed || (index + 1));
            var pct = Math.round((stats.completed / stats.totalBatches) * 100);
            document.getElementById('syncProgress').style.width = pct + '%';
            document.getElementById('syncProgress').textContent = pct + '%';
            document.getElementById('syncDetail').textContent = 'Batch ' + (index + 1) + ' selesai · baru ' + stats.inserted.toLocaleString('id-ID') + ' · diperbarui ' + stats.updated.toLocaleString('id-ID');
            if (data.is_last) finishSync(data.final || null);
            else processBatch(index + 1);
        })
        .catch(function (err) { syncFail(err.message || String(err)); });
}

function finishSync(final) {
    var stats = window.syncStats || { inserted: 0, updated: 0 };
    document.getElementById('syncProgress').style.width = '100%';
    document.getElementById('syncProgress').textContent = '100%';
    var elapsed = stats.startedAt ? ((Date.now() - stats.startedAt) / 1000).toFixed(1) : '0';
    var lines = ['Sinkronisasi selesai dalam ' + elapsed + ' detik.'];
    if (final) {
        lines.push('HTTP: ' + final.http + ' · Ditarik: ' + Number(final.pulled || 0).toLocaleString('id-ID') + ' · Baru: ' + Number(final.inserted || 0).toLocaleString('id-ID') + ' · Diperbarui: ' + Number(final.updated || 0).toLocaleString('id-ID'));
        lines.push('Dinonaktifkan: ' + Number(final.deactivated || 0).toLocaleString('id-ID') + ' · Rekonsiliasi: ' + (final.reconciled ? 'berjalan' : 'dilewati') + ' · Nokos dilewati: ' + Number(final.nokos_skipped || 0).toLocaleString('id-ID'));
        if (final.warning) lines.push('Peringatan: ' + final.warning);
        if (final.error) lines.push('Error: ' + final.error);
    }
    lines.push('Muat ulang halaman untuk melihat ringkasan terbaru.');
    document.getElementById('syncSummary').textContent = lines.join('\n');
    document.getElementById('syncDetail').textContent = '';
    setSyncButtons(false);
}

function closeSyncModal() {
    if (syncModalEl) syncModalEl.style.display = 'none';
}

// ---------- Hitung ulang harga bertahap ----------
function startPriceRecalc(brand, source) {
    var statusEl = document.getElementById('priceRecalcStatus');
    var afterId = 0, scanned = 0, updated = 0, guard = 0;
    var scopeLabel = brand ? ('brand ' + brand) : (source === 'sosmed' ? 'Sosmed' : (source === 'topup' ? 'Top Up' : 'semua katalog'));
    function step() {
        syncPost({
            csrf: ADMIN_CSRF,
            action: 'price_recalc_batch',
            after_id: afterId,
            limit: 200,
            brand: brand || '',
            source: source || ''
        }).then(function (j) {
            if (!j || !j.ok) throw new Error((j && j.error) ? j.error : 'Gagal menghitung ulang harga.');
            scanned += Number(j.scanned || 0);
            updated += Number(j.updated || 0);
            afterId = Number(j.next_id || afterId);
            if (statusEl) statusEl.textContent = 'Menghitung ulang harga ' + scopeLabel + ': ' + scanned.toLocaleString('id-ID') + ' diperiksa, ' + updated.toLocaleString('id-ID') + ' diperbarui...';
            if (j.done) {
                if (statusEl) statusEl.textContent = 'Hitung ulang harga ' + scopeLabel + ' selesai: ' + scanned.toLocaleString('id-ID') + ' diperiksa, ' + updated.toLocaleString('id-ID') + ' diperbarui.';
                return;
            }
            guard++;
            if (guard > 5000) throw new Error('Terlalu banyak batch harga.');
            step();
        }).catch(function (err) {
            if (statusEl) statusEl.textContent = 'Gagal hitung ulang harga: ' + (err.message || String(err));
        });
    }
    step();
}

<?php if (is_array($priceJob)): ?>
startPriceRecalc(<?= json_encode((string)$priceJob['brand'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, <?= json_encode((string)$priceJob['source'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);
<?php endif; ?>
</script>
</body>
</html>
