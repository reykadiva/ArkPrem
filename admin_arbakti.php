<?php
/**
 * ====================================================================
 * ArkPrem - ADMIN: INTEGRASI ARBAKTI
 * ====================================================================
 * Panel pengaturan kunci API, pemantauan saldo, uji koneksi,
 * sinkronisasi produk, dan riwayat webhook.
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
$notice = (string)($_GET['msg'] ?? '');

function arb_admin_mask($value) {
    $value = (string)$value;
    if ($value === '') return '';
    if (strlen($value) <= 8) return str_repeat('•', strlen($value));
    return substr($value, 0, 4) . str_repeat('•', max(4, strlen($value) - 8)) . substr($value, -4);
}

function arb_admin_post_ok() {
    return isset($_POST['csrf']) && hash_equals((string)$_SESSION['admin_csrf'], (string)$_POST['csrf']);
}

// ============================================================
// AKSI
// ============================================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!arb_admin_post_ok()) {
        $flash[] = ['err', 'Sesi form kedaluwarsa. Muat ulang halaman lalu coba lagi.'];
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save') {
            ark_save_setting('arbakti_enabled', isset($_POST['enabled']) ? '1' : '0');
            $base = trim((string)($_POST['base'] ?? ''));
            ark_save_setting('arbakti_base', $base !== '' ? rtrim($base, '/') : ARB_DEFAULT_BASE);
            $channel = strtoupper(trim((string)($_POST['channel'] ?? 'QRIS')));
            $allowedChannel = ['QRIS', 'VIRTUAL_ACCOUNT', 'EWALLET', 'RETAIL_OUTLET'];
            ark_save_setting('arbakti_channel', in_array($channel, $allowedChannel, true) ? $channel : 'QRIS');
            ark_save_setting('arbakti_bank', strtoupper(trim((string)($_POST['bank'] ?? ''))));
            ark_save_setting('arbakti_expiry_hours', (string)max(1, min(720, (int)($_POST['expiry'] ?? 24))));
            ark_save_setting('arbakti_markup', (string)max(0, min(500, (float)($_POST['markup'] ?? 30))));
            ark_save_setting('arbakti_markup_reseller', (string)max(0, min(500, (float)($_POST['markup_reseller'] ?? 15))));
            ark_save_setting('arbakti_timeout', (string)max(5, min(60, (int)($_POST['timeout'] ?? 25))));

            foreach (['arbakti_api_key' => 'api', 'arbakti_pg_key' => 'pg', 'arbakti_secret' => 'secret'] as $key => $field) {
                $value = trim((string)($_POST[$field] ?? ''));
                if ($value !== '') ark_save_setting($key, $value);
            }
            if (!empty($_POST['clear_api'])) ark_save_setting('arbakti_api_key', '');
            if (!empty($_POST['clear_pg'])) ark_save_setting('arbakti_pg_key', '');
            if (!empty($_POST['clear_secret'])) ark_save_setting('arbakti_secret', '');

            ark_save_setting('arbakti_idgame', isset($_POST['idgame']) ? '1' : '0');            $mapRaw = trim((string)($_POST['idgame_map'] ?? ''));
            if ($mapRaw === '') {
                ark_save_setting('arbakti_idgame_map', '');
            } else {
                $decodedMap = json_decode($mapRaw, true);
                if (is_array($decodedMap)) {
                    ark_save_setting('arbakti_idgame_map', json_encode($decodedMap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                } else {
                    $flash[] = ['err', 'Peta ID game bukan JSON yang sah. Peta lama tetap dipakai.'];
                }
            }

            arb_cfg(true);

            $allowRaw = trim((string)($_POST['allow_brands'] ?? ''));
            if ($allowRaw !== '') {
                $lines = preg_split('/[\r\n]+/', $allowRaw) ?: [];
                $list = [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line !== '') $list[] = $line;
                }
                if (!empty($list)) {
                    ark_save_setting('arbakti_allow_brands', json_encode(array_values(array_unique($list)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    $purgedAllow = arb_purge_disallowed();
                    if ($purgedAllow > 0) $flash[] = ['ok', (int)$purgedAllow . ' produk di luar daftar dibersihkan dari katalog.'];
                }
            }

            $flash[] = ['ok', 'Pengaturan Arbakti disimpan.'];
        }

        if ($action === 'idgame_scan') {
            $scan = arb_idgame_scan();
            if (!empty($scan['ok'])) {
                $st = $scan['stats'];
                $flash[] = ['ok', sprintf('Pindai selesai: %d merek, %d cocok yakin, %d butuh peta manual, %d game memakai zona. Arbakti menyediakan %d game.', (int)$st['brands'], (int)$st['confident'], (int)$st['brands'] - (int)$st['confident'], (int)$st['zone'], (int)$st['games'])];
            } else {
                $flash[] = ['err', 'Pindai gagal: ' . $scan['error']];
            }
        }

        if ($action === 'idgame_map_auto') {
            $added = arb_idgame_apply_map();
            $flash[] = ['ok', 'Peta cek ID diperbarui: ' . (int)$added . ' merek ditambahkan.'];
        }

        if ($action === 'idgame_test') {
            $sku = trim((string)($_POST['idg_sku'] ?? ''));
            $target = trim((string)($_POST['idg_target'] ?? ''));
            if ($sku === '' || $target === '') {
                $flash[] = ['err', 'SKU dan ID game wajib diisi untuk uji cek ID.'];
            } else {
                $brand = '';
                $name = '';
                $sq = mysqli_real_escape_string($conn, $sku);
                $qr = mysqli_query($conn, "SELECT brand, name FROM arbakti_products WHERE source='topup' AND ext_id='$sq' LIMIT 1");
                if ($qr && ($row = mysqli_fetch_assoc($qr))) {
                    $brand = (string)($row['brand'] ?? '');
                    $name = (string)($row['name'] ?? '');
                }
                $res = arb_idgame_check($sku, $target, $brand, $name);
                if (empty($res['ok'])) {
                    $flash[] = ['err', 'Cek ID gagal: ' . $res['error']];
                } elseif (!empty($res['valid'])) {
                    $flash[] = ['ok', 'ID valid · ' . $res['name'] . ' · slug ' . ($res['slug'] !== '' ? $res['slug'] : '-')];
                } else {
                    $flash[] = ['err', 'ID ditolak: ' . $res['error']];
                }
            }
        }

        if ($action === 'idgame_games') {
            $g = arb_idgame_games(true);
            if (!empty($g['ok'])) {
                $flash[] = ['ok', 'Daftar game idgame terbaca: ' . count($g['items']) . ' game siap cek ID.'];
            } else {
                $flash[] = ['err', 'Daftar game idgame gagal: ' . $g['error']];
            }
        }

        if ($action === 'test') {
            $who = arb_whoami();
            $bal = arb_balance();
            $ch = arb_channels();
            if (!empty($who['ok'])) $flash[] = ['ok', 'Kunci produk & order valid. Akun: ' . (string)($who['data']['username'] ?? '-')];
            else $flash[] = ['err', 'Kunci produk & order gagal: ' . $who['error']];
            if (!empty($bal['ok'])) $flash[] = ['ok', 'Kunci Payment Gateway valid. Saldo tersedia Rp ' . number_format($bal['available'], 0, ',', '.')];
            else $flash[] = ['err', 'Kunci Payment Gateway gagal: ' . $bal['error']];
            if (!empty($ch['ok'])) $flash[] = ['ok', 'Channel aktif: ' . count($ch['items']) . ' terdaftar.'];
        }

        if ($action === 'sync') {
            // Sinkron sosmed menarik puluhan ribu baris. Batas waktu dan memori
            // dilonggarkan supaya proses tidak berhenti dengan HTTP 500.
            @set_time_limit(0);
            @ini_set('memory_limit', '512M');
            @ignore_user_abort(true);
            $res = [];
            try {
                $res = arb_sync_products(['topup']);
            } catch (Throwable $e) {
                $res['topup'] = ['ok' => false, 'error' => $e->getMessage(), 'total' => 0, 'inserted' => 0, 'updated' => 0];
            }
            try {
                $res['sosmed'] = arb_sosmed_sync();
            } catch (Throwable $e) {
                $res['sosmed'] = ['ok' => false, 'error' => 'Sinkron sosmed gagal: ' . $e->getMessage(), 'total' => 0, 'inserted' => 0, 'updated' => 0];
            }
            $labels = ['topup' => 'Top up', 'sosmed' => 'Sosmed'];
            foreach ($res as $source => $row) {
                $label = $labels[$source] ?? ucfirst($source);
                if (!empty($row['ok']) && (int)$row['total'] > 0) {
                    $extra = !empty($row['skipped']) ? ', ' . (int)$row['skipped'] . ' merek diblokir dilewati' : '';
                    $flash[] = ['ok', $label . ': ' . (int)$row['total'] . ' produk (' . (int)$row['inserted'] . ' baru, ' . (int)$row['updated'] . ' diperbarui' . $extra . ').'];
                } elseif (!empty($row['ok'])) {
                    $flash[] = ['err', $label . ': nol produk terbaca. ' . $row['error']];
                } else {
                    $flash[] = ['err', $label . ' gagal: ' . $row['error']];
                }
            }
        }

        if ($action === 'block') {
            $lines = preg_split('/[\r\n]+/', (string)($_POST['blocked'] ?? '')) ?: [];
            $clean = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line !== '') $clean[] = $line;
            }
            ark_save_setting('arbakti_block_brands', json_encode(array_values(array_unique($clean)), JSON_UNESCAPED_SLASHES));
            $purged = arb_purge_blocked();
            $flash[] = ['ok', count($clean) . ' merek diblokir. ' . $purged . ' produk dibersihkan dari katalog.'];
        }

        if ($action === 'withdraw') {
            $res = arb_withdraw_create($_POST['amount'] ?? 0, $_POST['bank'] ?? '', $_POST['account'] ?? '', $_POST['holder'] ?? '');
            if (!empty($res['ok'])) {
                $wdRef = (string)($res['data']['reference_id'] ?? '');
                $flash[] = ['ok', 'Penarikan Rp ' . number_format((int)($_POST['amount'] ?? 0), 0, ',', '.') . ' diajukan ke Arbakti' . ($wdRef !== '' ? ' · ref ' . $wdRef : '') . '.'];
            } else {
                $flash[] = ['err', 'Penarikan gagal: ' . $res['error']];
            }
        }

        if ($action === 'withdraw_sync') {
            $n = arb_withdraw_sync();
            $flash[] = ['ok', 'Status penarikan disegarkan (' . (int)$n . ' perubahan).'];
        }

        if ($action === 'renew') {
            $flash[] = ['ok', 'Saldo dimuat ulang.'];
        }
    }
}

// ============================================================
// DATA TAMPILAN
// ============================================================
$cfg = arb_cfg(true);
$who = arb_whoami();
$bal = arb_balance();
$channels = arb_channels();

$eventCount24 = 0;
$q = mysqli_query($conn, "SELECT COUNT(*) c FROM arbakti_events WHERE created_at >= (NOW() - INTERVAL 1 DAY)");
if ($q) $eventCount24 = (int)(mysqli_fetch_assoc($q)['c'] ?? 0);
$eventFail = 0;
$q = mysqli_query($conn, "SELECT COUNT(*) c FROM arbakti_events WHERE verified=1 AND handled=0 AND created_at >= (NOW() - INTERVAL 1 DAY)");
if ($q) $eventFail = (int)(mysqli_fetch_assoc($q)['c'] ?? 0);

$events = [];
$q = mysqli_query($conn, "SELECT event, ref_id, verified, handled, note, created_at FROM arbakti_events ORDER BY id DESC LIMIT 12");
if ($q) while ($r = mysqli_fetch_assoc($q)) $events[] = $r;

$payments = [];
$q = mysqli_query($conn, "SELECT reference_id, channel, channel_code, amount_gross, status, created_at FROM arbakti_payments ORDER BY id DESC LIMIT 8");
if ($q) while ($r = mysqli_fetch_assoc($q)) $payments[] = $r;

$synced = [];
$q = mysqli_query($conn, "SELECT source, total, inserted, updated, ok, message, created_at FROM arbakti_syncs WHERE source IN ('topup','sosmed') ORDER BY id DESC LIMIT 9");
if ($q) while ($r = mysqli_fetch_assoc($q)) $synced[] = $r;

$productCounts = ['topup' => 0, 'sosmed' => 0];
$q = mysqli_query($conn, "SELECT source, COUNT(*) c FROM arbakti_products GROUP BY source");
if ($q) while ($r = mysqli_fetch_assoc($q)) $productCounts[$r['source']] = (int)$r['c'];

$blockList = arb_block_brands();
$withdrawals = arb_withdrawals(8);
$idgameOn = ark_setting('arbakti_idgame', '0') === '1';
$idgameMapRaw = (string)ark_setting('arbakti_idgame_map', '');
$idgReport = arb_idgame_report();
$idgStats = is_array($idgReport['stats'] ?? null) ? $idgReport['stats'] : [];
$idgRows = is_array($idgReport['rows'] ?? null) ? $idgReport['rows'] : [];

$mapped = 0;
$q = mysqli_query($conn, "SELECT COUNT(*) c FROM services WHERE arb_product_id IS NOT NULL");
if ($q) $mapped = (int)(mysqli_fetch_assoc($q)['c'] ?? 0);

$webhookUrl = (ark_is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'arkprem.web.id') . '/webhook.php';
$channelLabels = [
    'QRIS' => 'QRIS',
    'VIRTUAL_ACCOUNT' => 'Virtual Account',
    'EWALLET' => 'E-Wallet',
    'RETAIL_OUTLET' => 'Gerai retail',
];
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Arbakti - Admin <?= htmlspecialchars(ark_setting('web_name', 'ArkPrem')) ?></title>
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        :root { color-scheme: dark; }
        body {
            background: #121212;
            color: #fff;
            font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
        }
        .card { background: #1E1E20; border: 1px solid #323236; border-radius: 16px; }
        .field {
            width: 100%; background: #151517; border: 1px solid #34343A; border-radius: 10px;
            padding: 10px 12px; font-size: 13px; color: #fff;
        }
        .field:focus { outline: none; border-color: #0E9594; }
        .field::placeholder { color: #6B6B73; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            min-height: 42px; padding: 0 16px; border-radius: 10px; font-size: 12.5px;
            font-weight: 800; border: 1px solid transparent; cursor: pointer; transition: background-color .16s ease, border-color .16s ease;
        }
        .btn-primary { background: #0B7B7A; color: #fff; }
        .btn-primary:hover { background: #096A69; }
        .btn-ghost { background: #232326; color: #E4E4E7; border-color: #34343A; }
        .btn-ghost:hover { background: #2C2C30; }
        .btn-danger { background: rgba(237, 85, 53, .14); color: #FFB1A0; border-color: rgba(237, 85, 53, .4); }
        .label { display: block; font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: #9A9AA3; margin-bottom: 6px; }
        .hint { font-size: 11.5px; color: #8B8B93; line-height: 1.55; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 9px; border-radius: 7px; font-size: 10.5px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .pill-ok { background: rgba(16, 185, 129, .12); color: #6EE7B7; border: 1px solid rgba(16, 185, 129, .3); }
        .pill-warn { background: rgba(237, 85, 53, .12); color: #FFB1A0; border: 1px solid rgba(237, 85, 53, .3); }
        .pill-mute { background: #27272A; color: #C7C7CE; border: 1px solid #3F3F46; }
        .money { font-variant-numeric: tabular-nums; letter-spacing: -.01em; }
        table.flat { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.flat th { text-align: left; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: #9A9AA3; font-weight: 800; padding: 8px 10px; border-bottom: 1px solid #323236; }
        table.flat td { padding: 10px; border-bottom: 1px solid #27272A; color: #E4E4E7; vertical-align: top; }
        table.flat tr:last-child td { border-bottom: 0; }
        @media (max-width: 767px) {
            table.flat thead { display: none; }
            table.flat tr { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 12px; padding: 12px; border-bottom: 1px solid #27272A; }
            table.flat td { border: 0; padding: 0; }
            table.flat td::before { content: attr(data-label); display: block; font-size: 10px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #8B8B93; margin-bottom: 2px; }
            .field { font-size: 16px; }
        }
    </style>
</head>
<body class="min-h-screen">
<div class="max-w-6xl mx-auto px-4 sm:px-6 py-8">

    <header class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <div class="flex items-center gap-3">
            <a href="admin.php" class="w-10 h-10 rounded-xl bg-[#232326] border border-[#34343A] text-white flex items-center justify-center hover:bg-[#2C2C30]" aria-label="Kembali ke admin">
                <i class="fa-solid fa-arrow-left text-sm"></i>
            </a>
            <div>
                <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight leading-tight">Integrasi Arbakti</h1>
                <p class="text-[12px] text-[#9A9AA3] mt-0.5">Supplier produk dan Payment Gateway Otomatis</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <span class="pill <?= $cfg['enabled'] ? 'pill-ok' : 'pill-mute' ?>">
                <i class="fa-solid fa-circle text-[7px]"></i>
                <?= $cfg['enabled'] ? 'Aktif' : 'Nonaktif' ?>
            </span>
            <span class="pill <?= ($who['ok'] && $bal['ok']) ? 'pill-ok' : 'pill-warn' ?>">
                <?= ($who['ok'] && $bal['ok']) ? 'Koneksi sehat' : 'Perlu dicek' ?>
            </span>
        </div>
    </header>

    <?php foreach ($flash as $f): ?>
    <div class="mb-4 rounded-xl px-4 py-3 text-[12.5px] font-semibold <?= $f[0] === 'ok' ? 'bg-emerald-500/10 border border-emerald-500/30 text-emerald-200' : 'bg-red-500/10 border border-red-500/30 text-red-200' ?>">
        <?= htmlspecialchars($f[1]) ?>
    </div>
    <?php endforeach; ?>

    <!-- SALDO -->
    <section class="grid gap-3 sm:grid-cols-3 mb-6">
        <div class="card p-4">
            <div class="flex items-center justify-between mb-1">
                <span class="text-[11px] font-bold tracking-widest text-[#9A9AA3] uppercase">Saldo PG siap tarik</span>
                <i class="fa-solid fa-wallet text-[#5EEAD4] text-xs"></i>
            </div>
            <div class="money text-2xl font-extrabold <?= $bal['ok'] ? 'text-white' : 'text-[#6B6B73]' ?>">
                <?= $bal['ok'] ? 'Rp ' . number_format($bal['available'], 0, ',', '.') : '—' ?>
            </div>
            <p class="hint mt-1"><?= $bal['ok'] ? 'Dana yang sudah cair dan bisa ditarik ke rekening.' : htmlspecialchars($bal['error']) ?></p>
        </div>
        <div class="card p-4">
            <div class="flex items-center justify-between mb-1">
                <span class="text-[11px] font-bold tracking-widest text-[#9A9AA3] uppercase">Tertahan</span>
                <i class="fa-solid fa-hourglass-half text-[#FCD34D] text-xs"></i>
            </div>
            <div class="money text-2xl font-extrabold <?= $bal['ok'] ? 'text-white' : 'text-[#6B6B73]' ?>">
                <?= $bal['ok'] ? 'Rp ' . number_format($bal['on_hold'], 0, ',', '.') : '—' ?>
            </div>
            <p class="hint mt-1">Sudah dibayar, menunggu settlement.</p>
        </div>
        <div class="card p-4">
            <div class="flex items-center justify-between mb-1">
                <span class="text-[11px] font-bold tracking-widest text-[#9A9AA3] uppercase">Tagihan belum dibayar</span>
                <i class="fa-solid fa-receipt text-[#C4B5FD] text-xs"></i>
            </div>
            <div class="money text-2xl font-extrabold <?= $bal['ok'] ? 'text-white' : 'text-[#6B6B73]' ?>">
                <?= $bal['ok'] ? 'Rp ' . number_format($bal['pending'], 0, ',', '.') : '—' ?>
            </div>
            <p class="hint mt-1">Tagihan aktif yang belum masuk pembayaran.</p>
        </div>
    </section>

    <section class="card p-4 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-[13px] font-bold">Saldo akun Arbakti (bahan order)</p>
                <p class="hint mt-0.5">
                    <?php if ($who['ok']): ?>
                        Akun <span class="text-white font-semibold"><?= htmlspecialchars((string)($who['data']['username'] ?? '-')) ?></span>
                        · saldo <span class="money text-white font-semibold">Rp <?= number_format((int)($who['data']['saldo'] ?? 0), 0, ',', '.') ?></span>
                    <?php else: ?>
                        <?= htmlspecialchars($who['error']) ?>
                    <?php endif; ?>
                </p>
            </div>
            <form method="post" class="flex items-center gap-2">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="renew">
                <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-rotate-right text-[11px]"></i> Muat ulang saldo</button>
            </form>
        </div>
    </section>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] items-start">
        <!-- PENGATURAN -->
        <section class="card p-5">
            <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3] mb-4">Pengaturan kunci</h2>
            <form method="post" class="space-y-4">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="save">

                <label class="flex items-center gap-3 p-3 rounded-xl bg-[#151517] border border-[#34343A]">
                    <input type="checkbox" name="enabled" value="1" class="w-4 h-4 accent-[#0E9594]" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                    <span class="text-[12.5px] font-semibold">Aktifkan Arbakti sebagai supplier dan payment gateway</span>
                </label>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="label" for="base">Base URL</label>
                        <input id="base" class="field" name="base" value="<?= htmlspecialchars($cfg['base']) ?>" placeholder="https://arbakti.id">
                        <p class="hint mt-1">Ubah hanya untuk pengujian. Produksi memakai https://arbakti.id</p>
                    </div>

                    <div class="sm:col-span-2">
                        <label class="label" for="api">Kunci produk &amp; order</label>
                        <input id="api" class="field" name="api" type="text" autocomplete="off" placeholder="<?= $cfg['api_key'] !== '' ? htmlspecialchars(arb_admin_mask($cfg['api_key'])) : 'ARB-...' ?>">
                        <p class="hint mt-1">Dipakai untuk katalog, pesanan, OTP, dan sosmed. Kosongkan bila tidak diubah.</p>
                    </div>

                    <div class="sm:col-span-2">
                        <label class="label" for="pg">Kunci payment gateway</label>
                        <input id="pg" class="field" name="pg" type="text" autocomplete="off" placeholder="<?= $cfg['pg_key'] !== '' ? htmlspecialchars(arb_admin_mask($cfg['pg_key'])) : 'ARB-...' ?>">
                        <p class="hint mt-1">Hanya untuk tagihan QRIS/VA dan penarikan saldo.</p>
                    </div>

                    <div class="sm:col-span-2">
                        <label class="label" for="secret">Signing secret webhook</label>
                        <input id="secret" class="field" name="secret" type="text" autocomplete="off" placeholder="<?= $cfg['secret'] !== '' ? htmlspecialchars(arb_admin_mask($cfg['secret'])) : 'whsec_...' ?>">
                        <p class="hint mt-1">Dipakai menghitung HMAC SHA-256 pada setiap webhook. Kosongkan bila tidak diubah.</p>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label" for="channel">Channel tagihan</label>
                        <select id="channel" name="channel" class="field">
                            <?php foreach ($channelLabels as $val => $text): ?>
                            <option value="<?= $val ?>" <?= $cfg['channel'] === $val ? 'selected' : '' ?>><?= htmlspecialchars($text) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="label" for="bank">Kode bank / e-wallet</label>
                        <input id="bank" name="bank" class="field" value="<?= htmlspecialchars($cfg['bank']) ?>" placeholder="BCA / DANA / ALFAMART">
                    </div>
                    <div>
                        <label class="label" for="expiry">Masa berlaku tagihan (jam)</label>
                        <input id="expiry" name="expiry" type="number" min="1" max="720" class="field" value="<?= (int)$cfg['expiry'] ?>">
                    </div>
                    <div>
                        <label class="label" for="markup">Markup harga buyer (%)</label>
                        <input id="markup" name="markup" type="number" min="0" max="500" step="0.5" class="field" value="<?= htmlspecialchars((string)$cfg['markup']) ?>">
                    </div>
                    <div>
                        <label class="label" for="markup_reseller">Markup harga reseller (%)</label>
                        <input id="markup_reseller" name="markup_reseller" type="number" min="0" max="500" step="0.5" class="field" value="<?= htmlspecialchars((string)$cfg['markup_reseller']) ?>">
                    </div>
                    <div>
                        <label class="label" for="timeout">Timeout request (detik)</label>
                        <input id="timeout" name="timeout" type="number" min="5" max="60" class="field" value="<?= (int)$cfg['timeout'] ?>">
                    </div>
                </div>

                <div class="pt-1">
                    <label class="flex items-center gap-3 p-3 rounded-xl bg-[#151517] border border-[#34343A]">
                        <input type="checkbox" name="idgame" value="1" class="w-4 h-4 accent-[#0E9594]" <?= $idgameOn ? 'checked' : '' ?>>
                        <span class="text-[12.5px] font-semibold">Cek ID game sebelum menagih</span>
                    </label>
                    <label class="label mt-3" for="idgame_map">Peta SKU ke slug game (opsional)</label>
                    <textarea id="idgame_map" name="idgame_map" class="field font-mono text-[11.5px]" rows="3" placeholder='{"MLBB":"mobile-legends","FF":"free-fire-indonesia-gp"}'><?= htmlspecialchars($idgameMapRaw) ?></textarea>
                    <p class="hint mt-1">Butuh cakupan idgame pada kunci. Kalau slug tidak ditemukan atau cakupan belum ada, pesanan tetap lanjut tanpa cek.</p>
                </div>

                <div class="pt-1">
                    <label class="label" for="allow_brands">Merek game yang dijual</label>
                    <textarea id="allow_brands" name="allow_brands" class="field font-mono text-[11.5px]" rows="5" placeholder="Satu merek per baris"><?= htmlspecialchars(implode("\n", array_map(function ($b) { return $b; }, (array)(json_decode((string)ark_setting('arbakti_allow_brands', ''), true) ?: arb_default_allow_brands())))) ?></textarea>
                    <p class="hint mt-1">Satu merek per baris. Sinkron berikutnya hanya mengisi merek di daftar ini, sisanya dibuang dari katalog.</p>
                </div>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk text-[11px]"></i> Simpan pengaturan</button>
                    <span class="hint">Perubahan berlaku langsung setelah disimpan.</span>
                </div>
            </form>

            <div class="mt-5 pt-4 border-t border-[#323236]">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <h3 class="text-[11px] font-extrabold tracking-widest uppercase text-[#9A9AA3]">Cakupan cek ID</h3>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="idgame_scan">
                        <button class="btn btn-ghost !min-h-0 !py-2 !px-2.5 text-[11px]" type="submit"><i class="fa-solid fa-magnifying-glass text-[10px]"></i> Pindai</button>
                    </form>
                </div>
                <?php if (!empty($idgStats)): ?>
                <p class="hint"><?= (int)$idgStats['brands'] ?> merek · <?= (int)$idgStats['confident'] ?> cocok yakin · <?= (int)$idgStats['zone'] ?> memakai zona · Arbakti punya <?= (int)$idgStats['games'] ?> game · <?= htmlspecialchars((string)$idgStats['at']) ?></p>
                <div class="mt-2 max-h-64 overflow-auto rounded-lg border border-[#34343A]">
                    <table class="w-full text-[11.5px]">
                        <thead class="sticky top-0 bg-[#1B1B1E] text-[#9A9AA3]">
                            <tr>
                                <th class="text-left font-semibold px-2.5 py-1.5">Merek</th>
                                <th class="text-left font-semibold px-2.5 py-1.5">Game Arbakti</th>
                                <th class="text-right font-semibold px-2.5 py-1.5">Zona</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($idgRows as $row): ?>
                            <tr class="border-t border-[#2A2A2E]">
                                <td class="px-2.5 py-1.5 text-white font-semibold"><?= htmlspecialchars((string)$row['brand']) ?></td>
                                <td class="px-2.5 py-1.5 <?= !empty($row['confident']) ? 'text-[#C7C7CE]' : 'text-[#8B8B93]' ?>">
                                    <?= htmlspecialchars(!empty($row['confident']) ? (string)$row['game'] : 'perlu peta manual') ?>
                                </td>
                                <td class="px-2.5 py-1.5 text-right <?= !empty($row['has_zone']) ? 'text-[#0E9594] font-semibold' : 'text-[#5B5B63]' ?>"><?= !empty($row['has_zone']) ? 'ya' : '-' ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <form method="post" class="mt-2">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="idgame_map_auto">
                    <button class="btn btn-ghost w-full text-[11px]" type="submit"><i class="fa-solid fa-wand-magic-sparkles text-[10px]"></i> Isi peta otomatis</button>
                </form>
                <?php $idgGames = arb_cache_get('idgame_games_report'); ?>
                <?php if (is_array($idgGames) && $idgGames): ?>
                <details class="mt-2 rounded-lg border border-[#34343A] px-2.5 py-2">
                    <summary class="text-[11.5px] font-semibold text-[#C7C7CE] cursor-pointer">Daftar <?= count($idgGames) ?> game Arbakti</summary>
                    <div class="mt-2 max-h-56 overflow-auto">
                        <ul class="space-y-1">
                            <?php foreach ($idgGames as $g): ?>
                            <li class="text-[11px] leading-snug flex items-start justify-between gap-2">
                                <span class="text-[#C7C7CE] min-w-0"><?= htmlspecialchars((string)$g['name']) ?></span>
                                <span class="shrink-0 text-[#6B6B73] font-mono text-[10.5px]"><?= htmlspecialchars((string)$g['slug']) ?><?= !empty($g['has_zone']) ? ' · zona' : '' ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </details>
                <?php endif; ?>
                <?php else: ?>
                <p class="hint">Pindai dulu untuk melihat merek mana yang bisa dicek ID-nya.</p>
                <?php endif; ?>
            </div>

            <div class="mt-5 pt-4 border-t border-[#323236]">
                <h3 class="text-[11px] font-extrabold tracking-widest uppercase text-[#9A9AA3] mb-3">Cek ID game</h3>
                <form method="post" class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-end">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="idgame_test">
                    <div>
                        <label class="label" for="idg_sku">SKU</label>
                        <input id="idg_sku" name="idg_sku" class="field" placeholder="Mlcek.1" autocomplete="off" required>
                    </div>
                    <div>
                        <label class="label" for="idg_target">ID game</label>
                        <input id="idg_target" name="idg_target" class="field" placeholder="12345678 1234" inputmode="numeric" autocomplete="off" required>
                    </div>
                    <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-magnifying-glass text-[11px]"></i> Cek</button>
                </form>
            </div>

            <div class="mt-5 pt-4 border-t border-[#323236]">
                <h3 class="text-[11px] font-extrabold tracking-widest uppercase text-[#9A9AA3] mb-3">Aksi cepat</h3>
                <div class="flex flex-wrap gap-2">
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="idgame_games">
                        <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-id-card-clip text-[11px]"></i> Muat daftar game</button>
                    </form>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="test">
                        <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-plug-circle-check text-[11px]"></i> Uji koneksi</button>
                    </form>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="sync">
                        <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-arrows-rotate text-[11px]"></i> Sinkron produk</button>
                    </form>
                </div>
                <p class="hint mt-2">Sinkronisasi menarik top up game dan sosmed booster sekaligus. Merek pada daftar blokir tidak akan masuk katalog.</p>
            </div>

            <div class="mt-5 pt-4 border-t border-[#323236]">
                <h3 class="text-[11px] font-extrabold tracking-widest uppercase text-[#9A9AA3] mb-1">Merek yang tidak dijual</h3>
                <p class="hint mb-3">Satu merek per baris. Produk dengan merek ini dibuang setiap sinkron, termasuk sisa sinkron sebelumnya.</p>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="block">
                    <label class="sr-only" for="blocked">Daftar merek diblokir</label>
                    <textarea id="blocked" name="blocked" rows="6" class="field font-mono text-[12px] leading-relaxed" spellcheck="false"><?= htmlspecialchars(implode("\n", $blockList)) ?></textarea>
                    <div class="flex flex-wrap items-center gap-2 mt-2">
                        <button class="btn btn-ghost" type="submit"><i class="fa-solid fa-ban text-[11px]"></i> Simpan daftar</button>
                        <span class="hint"><?= count($blockList) ?> merek aktif diblokir</span>
                    </div>
                </form>
            </div>
        </section>

        <!-- WEBHOOK + STATUS -->
        <div class="space-y-6">
            <section class="card p-5">
                <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3] mb-3">Webhook</h2>
                <label class="label" for="whurl">URL endpoint</label>
                <div class="flex gap-2">
                    <input id="whurl" class="field font-mono text-[12px]" value="<?= htmlspecialchars($webhookUrl) ?>" readonly>
                    <button type="button" class="btn btn-ghost shrink-0" onclick="copyWebhook()"><i class="fa-regular fa-copy text-[11px]"></i></button>
                </div>
                <p class="hint mt-2">Tempel URL ini di halaman Webhook Setting Arbakti. Signing secret sudah <?= $cfg['secret'] !== '' ? '<span class="text-emerald-300 font-semibold">terpasang</span>' : '<span class="text-[#FFB1A0] font-semibold">belum diisi</span>' ?>.</p>

                <div class="grid grid-cols-2 gap-2 mt-4">
                    <div class="rounded-xl bg-[#151517] border border-[#34343A] p-3">
                        <div class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93]">Event 24 jam</div>
                        <div class="money text-lg font-extrabold"><?= $eventCount24 ?></div>
                    </div>
                    <div class="rounded-xl bg-[#151517] border border-[#34343A] p-3">
                        <div class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93]">Belum tertangani</div>
                        <div class="money text-lg font-extrabold <?= $eventFail > 0 ? 'text-[#FFB1A0]' : 'text-white' ?>"><?= $eventFail ?></div>
                    </div>
                </div>
            </section>

            <section class="card p-5">
                <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3] mb-3">Katalog tersinkron</h2>
                <div class="grid grid-cols-2 gap-2">
                    <div class="rounded-xl bg-[#151517] border border-[#34343A] p-3">
                        <div class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93]">Top up game</div>
                        <div class="money text-lg font-extrabold"><?= (int)($productCounts['topup'] ?? 0) ?></div>
                    </div>
                    <div class="rounded-xl bg-[#151517] border border-[#34343A] p-3">
                        <div class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93]">Sosmed</div>
                        <div class="money text-lg font-extrabold"><?= (int)($productCounts['sosmed'] ?? 0) ?></div>
                    </div>
                    <div class="rounded-xl bg-[#151517] border border-[#34343A] p-3">
                        <div class="text-[10.5px] font-bold uppercase tracking-widest text-[#8B8B93]">Terpetakan</div>
                        <div class="money text-lg font-extrabold"><?= (int)$mapped ?></div>
                    </div>
                </div>
                <ul class="mt-3 space-y-1.5">
                    <?php if (empty($synced)): ?>
                    <li class="hint">Belum ada sinkronisasi.</li>
                    <?php endif; ?>
                    <?php foreach ($synced as $s): ?>
                    <li class="text-[11.5px] leading-snug">
                        <span class="flex items-center justify-between gap-2">
                            <span class="truncate">
                                <span class="text-white font-semibold"><?= htmlspecialchars($s['source']) ?></span>
                                <span class="text-[#8B8B93]">· <?= (int)$s['total'] ?> baris</span>
                            </span>
                            <span class="<?= $s['ok'] ? 'text-emerald-300' : 'text-[#FFB1A0]' ?> font-semibold shrink-0"><?= date('d/m H:i', strtotime($s['created_at'])) ?></span>
                        </span>
                        <?php if (empty($s['ok']) || (int)$s['total'] === 0): ?>
                        <span class="block mt-0.5 text-[#FFB1A0]"><?= htmlspecialchars(mb_substr((string)$s['message'], 0, 220)) ?></span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="card p-5">
                <div class="flex items-center justify-between gap-2 mb-3">
                    <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3]">Tarik saldo</h2>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="withdraw_sync">
                        <button class="btn btn-ghost !min-h-0 !py-2 !px-2.5 text-[11px]" type="submit" aria-label="Segarkan status penarikan"><i class="fa-solid fa-rotate text-[10px]"></i></button>
                    </form>
                </div>
                <form method="post" class="space-y-2.5">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="withdraw">
                    <div>
                        <label class="label" for="wd_amount">Nominal (Rp)</label>
                        <input id="wd_amount" name="amount" type="number" min="10000" step="1000" class="field" placeholder="100000" required>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="label" for="wd_bank">Bank (catatan)</label>
                            <input id="wd_bank" name="bank" class="field" placeholder="BCA" maxlength="20">
                        </div>
                        <div>
                            <label class="label" for="wd_acc">No rekening (catatan)</label>
                            <input id="wd_acc" name="account" class="field" placeholder="1234567890" inputmode="numeric" maxlength="30">
                        </div>
                    </div>
                    <div>
                        <label class="label" for="wd_holder">Nama pemilik (catatan)</label>
                        <input id="wd_holder" name="holder" class="field" placeholder="Nama sesuai rekening" maxlength="80">
                    </div>
                    <button class="btn btn-primary w-full" type="submit"><i class="fa-solid fa-money-bill-transfer text-[11px]"></i> Ajukan penarikan</button>
                    <p class="hint">Rekening tujuan dikunci dari dashboard PG Otomatis. Kolom di atas hanya dicatat di riwayat panel.</p>
                </form>

                <?php if (!empty($withdrawals)): ?>
                <ul class="mt-3 pt-3 border-t border-[#323236] space-y-1.5">
                    <?php foreach ($withdrawals as $w): ?>
                    <li class="flex items-center justify-between gap-2 text-[11.5px]">
                        <span class="min-w-0">
                            <span class="money font-bold text-white">Rp <?= number_format((int)$w['amount'], 0, ',', '.') ?></span>
                            <?php $wdAcc = trim((string)$w['bank_code'] . ' ' . (string)$w['account_number']); ?>
                            <span class="text-[#8B8B93]">· <?= htmlspecialchars($wdAcc !== '' ? $wdAcc : (string)($w['reference_id'] ?? '—')) ?></span>
                        </span>
                        <span class="shrink-0 font-semibold <?= strtoupper((string)$w['status']) === 'SUCCEEDED' ? 'text-emerald-300' : (strtoupper((string)$w['status']) === 'FAILED' ? 'text-[#FFB1A0]' : 'text-[#C7C7CE]') ?>"><?= htmlspecialchars(strtolower((string)$w['status'])) ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </section>
        </div>
    </div>

    <!-- EVENT -->
    <section class="card mt-6 overflow-hidden">
        <div class="px-5 py-4 border-b border-[#323236] flex items-center justify-between">
            <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3]">Webhook terakhir</h2>
            <span class="hint">Event terbaru di atas</span>
        </div>
        <div class="overflow-x-auto">
            <table class="flat">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Ref</th>
                        <th>Status</th>
                        <th>Catatan</th>
                        <th>Waktu</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($events)): ?>
                    <tr><td colspan="5" class="hint">Belum ada event masuk.</td></tr>
                <?php endif; ?>
                <?php foreach ($events as $e): ?>
                    <tr>
                        <td data-label="Event"><span class="font-semibold"><?= htmlspecialchars($e['event']) ?></span></td>
                        <td data-label="Ref"><span class="font-mono text-[11px] text-[#C7C7CE]"><?= htmlspecialchars($e['ref_id'] !== '' ? $e['ref_id'] : '—') ?></span></td>
                        <td data-label="Status">
                            <?php if (!$e['verified']): ?>
                            <span class="pill pill-warn">Signature</span>
                            <?php elseif ($e['handled']): ?>
                            <span class="pill pill-ok">Ditangani</span>
                            <?php else: ?>
                            <span class="pill pill-warn">Tertunda</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Catatan"><span class="text-[11.5px] text-[#A1A1AA]"><?= htmlspecialchars($e['note'] !== '' ? $e['note'] : '—') ?></span></td>
                        <td data-label="Waktu"><span class="text-[11.5px] text-[#8B8B93] whitespace-nowrap"><?= date('d/m H:i:s', strtotime($e['created_at'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- TAGIHAN -->
    <section class="card mt-6 overflow-hidden">
        <div class="px-5 py-4 border-b border-[#323236]">
            <h2 class="text-[13px] font-extrabold tracking-wide uppercase text-[#9A9AA3]">Tagihan terakhir</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="flat">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Channel</th>
                        <th>Nominal</th>
                        <th>Status</th>
                        <th>Dibuat</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($payments)): ?>
                    <tr><td colspan="5" class="hint">Belum ada tagihan.</td></tr>
                <?php endif; ?>
                <?php foreach ($payments as $p): ?>
                    <tr>
                        <td data-label="Reference"><span class="font-mono text-[11px]"><?= htmlspecialchars($p['reference_id']) ?></span></td>
                        <td data-label="Channel"><span class="text-[11.5px]"><?= htmlspecialchars(trim($p['channel'] . ' ' . $p['channel_code'])) ?></span></td>
                        <td data-label="Nominal"><span class="money font-semibold">Rp <?= number_format((int)$p['amount_gross'], 0, ',', '.') ?></span></td>
                        <td data-label="Status">
                            <?php $st = strtoupper($p['status']); ?>
                            <span class="pill <?= in_array($st, ['SUCCEEDED', 'SETTLED'], true) ? 'pill-ok' : ($st === 'PENDING' ? 'pill-mute' : 'pill-warn') ?>"><?= htmlspecialchars($st) ?></span>
                        </td>
                        <td data-label="Dibuat"><span class="text-[11.5px] text-[#8B8B93] whitespace-nowrap"><?= date('d/m H:i', strtotime($p['created_at'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <p class="hint mt-6 text-center">Kunci API disimpan di tabel settings. Halaman ini hanya bisa dibuka setelah login admin.</p>
</div>

<script>
function copyWebhook() {
    const input = document.getElementById('whurl');
    if (!input) return;
    input.select();
    input.setSelectionRange(0, 99999);
    const done = () => {
        const btn = event && event.currentTarget ? event.currentTarget : null;
        if (navigator.clipboard) navigator.clipboard.writeText(input.value).catch(() => {});
        if (btn) {
            const old = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-check text-[11px]"></i>';
            setTimeout(() => { btn.innerHTML = old; }, 1400);
        }
    };
    try { document.execCommand('copy'); } catch (e) {}
    done();
}
</script>
</body>
</html>
