<?php
require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require_once __DIR__ . '/includes/shopee.php';
require_once __DIR__ . '/includes/wallet.php';
require_once __DIR__ . '/includes/log_center.php';

$reseller = ark_require_reseller();
$resellerId = (int)$reseller['id'];
if (empty($_SESSION['wallet_csrf'])) $_SESSION['wallet_csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['wallet_csrf'];
$walletLogoutCsrf = ark_logout_csrf();
$message = '';
$messageTone = 'info';
$activeDeposit = null;
$depositReady = ark_wallet_schema_ready($conn);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_GET['ajax'] ?? '') === 'wallet_status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$csrf || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok'=>false,'status'=>'csrf_invalid','message'=>'Sesi form tidak valid.']);
        exit;
    }
    if (!$depositReady) {
        http_response_code(503);
        echo json_encode(['ok'=>false,'status'=>'migration_missing','message'=>'Fitur saldo belum tersedia.']);
        exit;
    }
    $invoice = trim((string)($_POST['invoice_code'] ?? ''));
    if (!preg_match('/^DEP-[0-9]{12}-[A-F0-9]{6}$/', $invoice)) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'status'=>'invalid_invoice','message'=>'Kode invoice deposit tidak valid.']);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $currentDeposit=ark_wallet_query_one($conn,'SELECT status FROM reseller_deposits WHERE reseller_id=? AND invoice_code=? LIMIT 1','is',[$resellerId,$invoice]);
    if (!$currentDeposit) { http_response_code(404); echo json_encode(['ok'=>false,'status'=>'invoice_not_found','message'=>'Invoice deposit tidak ditemukan.']); exit; }
    $check = ark_wallet_check_deposit_status($conn, $invoice, $resellerId);
    $freshBalance = ark_wallet_query_one($conn, 'SELECT balance FROM resellers WHERE id=? LIMIT 1', 'i', [$resellerId]);
    $currentDeposit=ark_wallet_query_one($conn,'SELECT status FROM reseller_deposits WHERE reseller_id=? AND invoice_code=? LIMIT 1','is',[$resellerId,$invoice]);
    $jsonStatus=(string)($currentDeposit['status']??($check['status']??'failed'));
    if ($jsonStatus==='credited') $jsonStatus='paid';
    echo json_encode(['ok'=>!empty($check['ok']),'status'=>$jsonStatus,'deposit_status'=>(string)($currentDeposit['status']??''),'message'=>(string)($check['message'] ?? ''),'balance'=>$freshBalance['balance'] ?? null]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = (string)($_POST['csrf'] ?? '');
    if ($csrf === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(403);
        $message = 'Sesi form tidak valid. Muat ulang halaman lalu coba lagi.';
        $messageTone = 'error';
    } elseif (!$depositReady) {
        $message = 'Fitur deposit belum tersedia. Silakan hubungi admin.';
        $messageTone = 'error';
    } elseif (isset($_POST['create_deposit']) || isset($_POST['check_deposit'])) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (isset($_POST['create_deposit'])) {
            $rawAmount = trim((string)($_POST['amount'] ?? ''));
            if ($rawAmount === '' || !preg_match('/^[0-9]{1,7}$/', $rawAmount)) {
                ark_log_anomaly('rate_limit', 'reseller_deposit', 'invalid', ['reason' => 'Format nominal deposit tidak valid']);
                $message = 'Masukkan nominal bulat antara Rp10.000 dan Rp1.000.000.';
                $messageTone = 'error';
            } else {
                $result = ark_wallet_create_deposit($conn, $resellerId, (int)$rawAmount);
                if (!empty($result['ok'])) {
                    header('Location: reseller_deposit.php?invoice=' . rawurlencode((string)$result['invoice_code']) . '&created=1');
                    exit;
                } else { $message=(string)($result['message']??'Invoice deposit gagal dibuat.'); $messageTone='error'; }
            }
        } else {
            $invoiceCode=trim((string)($_POST['invoice_code']??''));
            if (!preg_match('/^DEP-[0-9]{12}-[A-F0-9]{6}$/',$invoiceCode)) { $message='Kode invoice deposit tidak valid.'; $messageTone='error'; }
            else { $result=ark_wallet_check_deposit_status($conn,$invoiceCode,$resellerId); header('Location: reseller_deposit.php?invoice=' . rawurlencode($invoiceCode) . '&checked=' . rawurlencode((string)($result['status']??'failed'))); exit; }
        }
    }
}

if ($depositReady && isset($_GET['invoice']) && preg_match('/^DEP-[0-9]{12}-[A-F0-9]{6}$/', (string)$_GET['invoice'])) {
    $activeDeposit = ark_wallet_query_one($conn, 'SELECT * FROM reseller_deposits WHERE reseller_id=? AND invoice_code=? LIMIT 1', 'is', [$resellerId,(string)$_GET['invoice']]);
    if (!empty($_GET['created'])) { $message='Invoice QRIS dibuat. Bayar sebelum masa berlaku berakhir.'; $messageTone='success'; }
    elseif (isset($_GET['checked'])) { $checkStatus=(string)$_GET['checked']; $message='Status deposit: ' . $checkStatus; $messageTone=in_array($checkStatus,['credited','paid','duplicate'],true)?'success':'info'; }
} elseif ($depositReady && $activeDeposit === null) {
    $recent = ark_wallet_query_one($conn, "SELECT * FROM reseller_deposits WHERE reseller_id=? AND status='pending' ORDER BY id DESC LIMIT 1", 'i', [$resellerId]);
    if ($recent) $activeDeposit = $recent;
}

$balance = null;
$balanceRow = $depositReady ? ark_wallet_query_one($conn, 'SELECT balance FROM resellers WHERE id=? LIMIT 1', 'i', [$resellerId]) : null;
if ($balanceRow && isset($balanceRow['balance'])) $balance = (float)$balanceRow['balance'];
$deposits = [];
$mutations = [];
$depositPage = max(1, (int)($_GET['deposit_page'] ?? 1));
$mutationPage = max(1, (int)($_GET['mutation_page'] ?? 1));
$perPage = 25;
$depositTotal = 0;
$mutationTotal = 0;
if ($depositReady) {
    $countDeposit = ark_wallet_query_one($conn, 'SELECT COUNT(*) AS c FROM reseller_deposits WHERE reseller_id=?', 'i', [$resellerId]);
    $depositTotal = (int)($countDeposit['c'] ?? 0);
    $depositPage = min($depositPage, max(1, (int)ceil($depositTotal / $perPage)));
    $offset = ($depositPage - 1) * $perPage;
    $sql = 'SELECT invoice_code,amount,fee,total_pay,status,provider_ref,created_at,paid_at,expires_at FROM reseller_deposits WHERE reseller_id=? ORDER BY id DESC LIMIT ? OFFSET ?';
    try {
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('iii', $resellerId, $perPage, $offset);
            if ($stmt->execute()) { $rs=$stmt->get_result(); while ($rs && ($row=$rs->fetch_assoc())) $deposits[]=$row; if($rs)$rs->free(); }
            $stmt->close();
        }
    } catch (Throwable $e) { error_log('reseller_deposit history query: ' . $e->getMessage()); }
    $countMutation = ark_wallet_query_one($conn, 'SELECT COUNT(*) AS c FROM wallet_mutations WHERE reseller_id=?', 'i', [$resellerId]);
    $mutationTotal = (int)($countMutation['c'] ?? 0);
    $mutationPage = min($mutationPage, max(1, (int)ceil($mutationTotal / $perPage)));
    $offset = ($mutationPage - 1) * $perPage;
    try {
        $stmt = $conn->prepare('SELECT type,amount,balance_before,balance_after,ref_type,ref_id,note,created_at FROM wallet_mutations WHERE reseller_id=? ORDER BY id DESC LIMIT ? OFFSET ?');
        if ($stmt) {
            $stmt->bind_param('iii', $resellerId, $perPage, $offset);
            if ($stmt->execute()) { $rs=$stmt->get_result(); while ($rs && ($row=$rs->fetch_assoc())) $mutations[]=$row; if($rs)$rs->free(); }
            $stmt->close();
        }
    } catch (Throwable $e) { error_log('reseller_deposit mutation query: ' . $e->getMessage()); }
}

$statusLabels = ['pending'=>'Menunggu pembayaran','paid'=>'Berhasil','expired'=>'Kedaluwarsa','failed'=>'Gagal'];
$formatWib = static function ($value): string {
    if (!$value) return '—';
    try { return (new DateTimeImmutable((string)$value, new DateTimeZone('Asia/Jakarta')))->format('d M Y, H:i') . ' WIB'; }
    catch (Throwable $e) { return (string)$value; }
};
$money = static function ($value): string { return 'Rp ' . number_format((float)$value, 0, ',', '.'); };
$expiry = $activeDeposit['expires_at'] ?? null;
$expiryMs = $expiry ? ((int)strtotime((string)$expiry) * 1000) : 0;
$activeServiceFee = 0.0;
$activeProviderFee = 0.0;
if ($activeDeposit) {
    $activeFeeCalc = ark_wallet_calc_deposit_fee((int)$activeDeposit['amount']);
    if (!empty($activeFeeCalc['ok'])) {
        $activeServiceFee = (float)$activeFeeCalc['fee'];
        $activeProviderFee = max(0.0, (float)$activeDeposit['fee'] - $activeServiceFee);
    }
}
$webName = ark_setting('web_name', 'ArkPrem');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deposit Reseller - <?= htmlspecialchars($webName, ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="robots" content="noindex,nofollow">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="<?= ark_asset('assets/css/app.css') ?>" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <style>
        .wallet-page { padding-bottom:40px; }
        .wallet-grid { display:grid; grid-template-columns:minmax(0,1.3fr) minmax(280px,.7fr); gap:16px; }
        .wallet-panel { background:#191A1D; border:1px solid #2E3036; border-radius:14px; padding:18px; }
        .wallet-balance { font-size:clamp(28px,5vw,42px); font-weight:800; letter-spacing:-.03em; margin:4px 0 0; }
        .wallet-note { color:#B4B6BD; font-size:12px; line-height:1.55; }
        .wallet-quick { display:flex; flex-wrap:wrap; gap:7px; margin:10px 0; }
        .wallet-quick button { min-height:36px; border:1px solid #3B3E46; border-radius:9px; background:#202126; color:#D4D4D8; padding:0 10px; font-size:11px; font-weight:800; cursor:pointer; }
        .wallet-quick button:hover { border-color:#0E9594; color:#5EEAD4; }
        .wallet-calc { display:grid; gap:9px; padding:12px; border:1px solid #2E3036; border-radius:10px; background:#141517; margin-top:12px; }
        .wallet-line { display:flex; justify-content:space-between; gap:12px; font-size:12px; color:#B4B6BD; }
        .wallet-line strong { color:#F5F5F7; text-align:right; }
        .wallet-warning { background:rgba(14,149,148,.08); border:1px solid rgba(14,149,148,.25); border-radius:10px; padding:11px 12px; color:#B4B6BD; font-size:11px; line-height:1.55; }
        .wallet-message { border-radius:10px; padding:12px 14px; margin-bottom:14px; font-size:12px; font-weight:700; }
        .wallet-message.success { color:#99F6E4; border:1px solid #115E59; background:#10312A; }
        .wallet-message.error { color:#FCA5A5; border:1px solid #7F2C22; background:#3A1B1B; }
        .wallet-message.info { color:#D4D4D8; border:1px solid #323236; background:#1E1E20; }
        .wallet-qr { display:grid; place-items:center; background:#fff; border-radius:10px; padding:12px; width:max-content; max-width:100%; margin:14px auto; }
        .wallet-qr img,.wallet-qr canvas { width:220px; height:220px; max-width:100%; display:block; image-rendering:pixelated; }
        .wallet-table-wrap { overflow-x:auto; border:1px solid #323236; border-radius:12px; }
        .wallet-table { border-collapse:collapse; width:100%; min-width:850px; font-size:11px; }
        .wallet-table th,.wallet-table td { padding:10px 12px; border-bottom:1px solid #2E3036; text-align:left; vertical-align:middle; white-space:nowrap; }
        .wallet-table th { background:#202126; color:#D4D4D8; font-size:10px; }
        .wallet-table .numeric { text-align:right; }
        .wallet-table .center { text-align:center; }
        .wallet-status { display:inline-block; border-radius:999px; padding:3px 8px; border:1px solid #3B3E46; background:#202126; color:#D4D4D8; font-size:10px; font-weight:800; }
        .wallet-status.paid { border-color:#115E59; background:#10312A; color:#5EEAD4; }
        .wallet-status.expired,.wallet-status.failed { border-color:#7F2C22; background:#3A1B1B; color:#FF9B86; }
        .wallet-subnav { display:flex; gap:8px; margin:26px 0 12px; }
        .wallet-subnav a { display:inline-flex; align-items:center; min-height:38px; padding:0 12px; border:1px solid #323236; border-radius:9px; background:#191A1D; color:#B4B6BD; font-size:11px; font-weight:800; }
        .wallet-subnav a.active { color:#5EEAD4; border-color:#0E9594; background:rgba(14,149,148,.12); }
        @media(max-width:760px) { .wallet-grid { grid-template-columns:1fr; } .wallet-panel { padding:14px; } .wallet-qr img,.wallet-qr canvas { width:200px;height:200px; } }
    </style>
</head>
<body>
<header class="topbar">
    <div class="wrap topbar-in">
        <a class="brand" href="index.php" aria-label="<?= htmlspecialchars($webName, ENT_QUOTES, 'UTF-8') ?>"><img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="<?= htmlspecialchars($webName, ENT_QUOTES, 'UTF-8') ?>" width="112" height="36"></a>
        <div class="top-actions">
            <?= ark_head_badge('css', $reseller) ?>
            <a class="top-tab" href="index.php" aria-label="Kembali ke katalog"><span class="top-label">Katalog</span></a>
            <form method="post" action="logout.php" style="display:contents"><input type="hidden" name="csrf" value="<?= htmlspecialchars($walletLogoutCsrf, ENT_QUOTES, 'UTF-8') ?>"><button type="submit" class="top-exit"><span class="top-label">Logout</span></button></form>
        </div>
    </div>
</header>
<main class="wrap wallet-page">
    <nav class="crumb" aria-label="Breadcrumb"><a href="index.php">Katalog</a><em>/</em><span>Deposit Reseller</span></nav>
    <div class="page-head"><div><p class="eyebrow">Saldo Belanja Reseller</p><h1 style="font-size:clamp(26px,5vw,34px)">Deposit Reseller</h1><p class="lede">Top up saldo belanja lewat QRIS ShopeePay.</p></div></div>
    <?php if ($message !== ''): ?><div class="wallet-message <?= htmlspecialchars($messageTone, ENT_QUOTES, 'UTF-8') ?>" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if (!$depositReady): ?><div class="wallet-message error" role="alert">Database belum disiapkan untuk fitur saldo. Silakan hubungi admin.</div><?php endif; ?>
    <div class="wallet-grid">
        <section class="wallet-panel" aria-labelledby="walletBalanceTitle">
            <p class="eyebrow" id="walletBalanceTitle">Saldo Deposit Belanja</p>
            <p class="wallet-balance"><?= $balance === null ? 'Belum tersedia' : htmlspecialchars($money($balance), ENT_QUOTES, 'UTF-8') ?></p>
            <p class="wallet-note">Saldo ini hanya dapat digunakan untuk transaksi di ArkPrem, tidak dapat ditarik tunai, dan tidak dapat ditransfer antar akun.</p>
            <div class="wallet-warning">Saldo belum digunakan untuk pembayaran order otomatis pada Fase 1A. Integrasi debit pembelian direncanakan pada fase berikutnya.</div>
        </section>
        <section class="wallet-panel" aria-labelledby="depositCreateTitle">
            <h2 id="depositCreateTitle">Buat Deposit QRIS</h2>
            <?php if ($activeDeposit && (string)($activeDeposit['status'] ?? '') === 'paid'): ?>
            <p class="wallet-note" style="margin-top:8px">Invoice <strong><?= htmlspecialchars((string)$activeDeposit['invoice_code'], ENT_QUOTES, 'UTF-8') ?></strong> · pembayaran diterima</p>
            <div class="wallet-warning" style="border-color:#115E59;color:#99F6E4;background:#10312A">Deposit sudah dikreditkan ke saldo belanja sebesar <?= htmlspecialchars($money($activeDeposit['amount']), ENT_QUOTES, 'UTF-8') ?>.</div>
            <?php elseif ($activeDeposit && in_array((string)($activeDeposit['status'] ?? ''), ['expired','failed'], true)): ?>
            <p class="wallet-note" style="margin-top:8px">Invoice <strong><?= htmlspecialchars((string)$activeDeposit['invoice_code'], ENT_QUOTES, 'UTF-8') ?></strong></p>
            <div class="wallet-message error" role="status">Invoice ini sudah <?= htmlspecialchars((string)$activeDeposit['status'], ENT_QUOTES, 'UTF-8') ?>. Buat invoice baru untuk mencoba kembali.</div>
            <?php elseif ($activeDeposit && (string)($activeDeposit['status'] ?? '') === 'pending'): ?>
            <p class="wallet-note" style="margin-top:8px">Invoice <strong><?= htmlspecialchars((string)$activeDeposit['invoice_code'], ENT_QUOTES, 'UTF-8') ?></strong> · status menunggu pembayaran</p>
            <div class="wallet-line"><span>Nominal deposit</span><strong><?= htmlspecialchars($money($activeDeposit['amount']), ENT_QUOTES, 'UTF-8') ?></strong></div>
            <div class="wallet-line"><span>Biaya layanan ArkPrem</span><strong><?= htmlspecialchars($money($activeServiceFee), ENT_QUOTES, 'UTF-8') ?></strong></div>
            <div class="wallet-line"><span>Fee QRIS dari PG</span><strong><?= htmlspecialchars($money($activeProviderFee), ENT_QUOTES, 'UTF-8') ?></strong></div>
            <div class="wallet-line"><span>Total bayar akhir (dari PG)</span><strong><?= htmlspecialchars($money($activeDeposit['total_pay']), ENT_QUOTES, 'UTF-8') ?></strong></div>
            <?php if (!empty($activeDeposit['qr_payload'])): ?><div class="wallet-qr"><div id="walletQr" aria-label="Kode QRIS deposit"></div></div><?php elseif (!empty($activeDeposit['payment_url'])): ?><p class="wallet-note" style="text-align:center;margin:14px 0"><a class="btn btn-primary" href="<?= htmlspecialchars((string)$activeDeposit['payment_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">Buka Pembayaran QRIS</a></p><?php else: ?><div class="wallet-message info" role="status">Kode QR belum tersedia dari PG. Klik Cek Status untuk memeriksa ulang invoice.</div><?php endif; ?>
            <p class="wallet-note" style="text-align:center">Batas bayar: <?= htmlspecialchars($formatWib($expiry), ENT_QUOTES, 'UTF-8') ?> · <span id="walletCountdown" data-expiry="<?= (int)$expiryMs ?>">Memeriksa masa berlaku…</span></p>
            <form method="post" style="margin-top:12px;display:grid;gap:8px"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="invoice_code" value="<?= htmlspecialchars((string)$activeDeposit['invoice_code'], ENT_QUOTES, 'UTF-8') ?>"><button class="btn btn-primary" type="submit" id="walletCheckButton" name="check_deposit" value="1">Cek Status</button><p class="field-help" id="walletCheckNote" role="status" aria-live="polite" style="margin:0"></p></form>
            <?php else: ?>
            <form method="post" id="walletDepositForm" style="margin-top:12px" <?= (!$depositReady || $activeDeposit) ? 'aria-disabled="true"' : '' ?>>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <label for="walletAmount" class="wallet-note" style="font-weight:800">Nominal deposit (Rp10.000–Rp1.000.000)</label>
                <input id="walletAmount" name="amount" type="number" min="10000" max="1000000" step="1" inputmode="numeric" required class="field" placeholder="Contoh: 50000" <?= (!$depositReady || $activeDeposit) ? 'disabled' : '' ?>>
                <div class="wallet-quick" aria-label="Nominal cepat">
                    <?php foreach ([20000,50000,100000,200000] as $quick): ?><button type="button" class="wallet-quick-btn" data-amount="<?= (int)$quick ?>" <?= (!$depositReady || $activeDeposit) ? 'disabled' : '' ?>><?= htmlspecialchars($money($quick), ENT_QUOTES, 'UTF-8') ?></button><?php endforeach; ?>
                </div>
                <div class="wallet-calc" aria-live="polite">
                    <div class="wallet-line"><span>Nominal Deposit</span><strong id="walletPreviewAmount">Rp 0</strong></div>
                    <div class="wallet-line"><span>Estimasi biaya layanan ArkPrem</span><strong id="walletPreviewFee">Rp 0</strong></div>
                    <div class="wallet-line"><span>Estimasi total sebelum fee PG</span><strong id="walletPreviewTotal">Rp 0</strong></div>
                    <div class="wallet-line"><span>Total bayar akhir</span><strong>Dikonfirmasi setelah invoice dibuat</strong></div>
                    <div class="wallet-line"><span>Tier biaya</span><strong id="walletPreviewTier">Pilih nominal</strong></div>
                </div>
                <p class="wallet-note" style="margin-top:8px">Estimasi di atas belum termasuk fee QRIS tambahan dari PG. Total bayar akhir dapat lebih tinggi dan mengikuti nominal invoice dari ShopeePay.</p>
                <button class="btn btn-primary btn-block" style="margin-top:12px" type="submit" name="create_deposit" value="1" <?= (!$depositReady || $activeDeposit) ? 'disabled' : '' ?>>Buat Invoice QRIS</button>
            </form>
            <?php endif; ?>
        </section>
    </div>

    <nav class="wallet-subnav" aria-label="Riwayat saldo">
        <a class="active" href="#deposit-history">Deposit</a>
        <a href="#mutation-history">Mutasi Saldo</a>
    </nav>
    <section id="deposit-history" class="wallet-panel">
        <div class="row-between" style="margin-bottom:12px"><h2>Riwayat Deposit</h2><span class="wallet-note"><?= (int)$depositTotal ?> catatan</span></div>
        <div class="wallet-table-wrap"><table class="wallet-table"><thead><tr><th>Waktu</th><th>Invoice</th><th>Nominal Deposit</th><th>Biaya</th><th>Total Bayar</th><th class="center">Status</th><th class="center">Aksi</th></tr></thead><tbody>
        <?php foreach ($deposits as $item): ?>
            <tr><td><?= htmlspecialchars($formatWib($item['created_at']), ENT_QUOTES, 'UTF-8') ?></td><td class="mono"><?= htmlspecialchars((string)$item['invoice_code'], ENT_QUOTES, 'UTF-8') ?></td><td class="numeric"><?= htmlspecialchars($money($item['amount']), ENT_QUOTES, 'UTF-8') ?></td><td class="numeric"><?= htmlspecialchars($money($item['fee']), ENT_QUOTES, 'UTF-8') ?></td><td class="numeric"><?= htmlspecialchars($money($item['total_pay']), ENT_QUOTES, 'UTF-8') ?></td><td class="center"><span class="wallet-status <?= htmlspecialchars((string)$item['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($statusLabels[$item['status']] ?? (string)$item['status'], ENT_QUOTES, 'UTF-8') ?></span></td><td class="center"><?php if ($item['status'] === 'pending'): ?><form method="post"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="invoice_code" value="<?= htmlspecialchars((string)$item['invoice_code'], ENT_QUOTES, 'UTF-8') ?>"><button class="btn btn-ghost" type="submit" name="check_deposit" value="1">Cek</button></form><?php else: ?>—<?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$deposits): ?><tr><td colspan="7" style="text-align:center">Belum ada riwayat deposit.</td></tr><?php endif; ?>
        </tbody></table></div>
                <?php if ($depositTotal > $perPage): ?><div class="wallet-note" style="margin-top:10px">Halaman <?= (int)$depositPage ?> dari <?= (int)ceil($depositTotal/$perPage) ?> · <a href="?deposit_page=<?= max(1,$depositPage-1) ?><?= $activeDeposit ? '&amp;invoice=' . rawurlencode((string)$activeDeposit['invoice_code']) : '' ?>#deposit-history">Sebelumnya</a> · <a href="?deposit_page=<?= min((int)ceil($depositTotal/$perPage),$depositPage+1) ?><?= $activeDeposit ? '&amp;invoice=' . rawurlencode((string)$activeDeposit['invoice_code']) : '' ?>#deposit-history">Berikutnya</a></div><?php endif; ?>
    </section>
    <section id="mutation-history" class="wallet-panel" style="margin-top:14px">
        <div class="row-between" style="margin-bottom:12px"><h2>Mutasi Saldo</h2><span class="wallet-note"><?= (int)$mutationTotal ?> catatan</span></div>
        <div class="wallet-table-wrap"><table class="wallet-table"><thead><tr><th>Waktu</th><th>Jenis</th><th>Referensi</th><th>Catatan</th><th class="numeric">Jumlah</th><th class="numeric">Saldo Sesudah</th></tr></thead><tbody>
        <?php foreach ($mutations as $item): ?>
            <tr><td><?= htmlspecialchars($formatWib($item['created_at']), ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars((string)$item['type'], ENT_QUOTES, 'UTF-8') ?></td><td class="mono"><?= htmlspecialchars((string)$item['ref_id'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars((string)$item['note'], ENT_QUOTES, 'UTF-8') ?></td><td class="numeric"><?= htmlspecialchars($money($item['amount']), ENT_QUOTES, 'UTF-8') ?></td><td class="numeric"><?= htmlspecialchars($money($item['balance_after']), ENT_QUOTES, 'UTF-8') ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$mutations): ?><tr><td colspan="6" style="text-align:center">Belum ada mutasi saldo.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($mutationTotal > $perPage): ?><div class="wallet-note" style="margin-top:10px">Halaman <?= (int)$mutationPage ?> dari <?= (int)ceil($mutationTotal/$perPage) ?> · <a href="?mutation_page=<?= max(1,$mutationPage-1) ?><?= $activeDeposit ? '&amp;invoice=' . rawurlencode((string)$activeDeposit['invoice_code']) : '' ?>#mutation-history">Sebelumnya</a> · <a href="?mutation_page=<?= min((int)ceil($mutationTotal/$perPage),$mutationPage+1) ?><?= $activeDeposit ? '&amp;invoice=' . rawurlencode((string)$activeDeposit['invoice_code']) : '' ?>#mutation-history">Berikutnya</a></div><?php endif; ?>
    </section>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
<script>
(function(){
 var amount=document.getElementById('walletAmount');
 var fmt=function(n){return 'Rp '+Math.round(n||0).toLocaleString('id-ID');};
 var feeFor=function(n){n=Math.floor(Number(n)||0);if(n<10000||n>1000000)return 0;if(n<=50000)return 400+Math.ceil(n*.02);return 1000+Math.ceil(n*.03);};
 var update=function(){if(!amount)return;var n=Math.floor(Number(amount.value)||0),f=feeFor(n),tier=n<10000||n>1000000?'Nominal di luar batas':(n<=50000?'Rp10.000–Rp50.000':(n<=150000?'Rp50.001–Rp150.000':'Rp150.001–Rp1.000.000'));document.getElementById('walletPreviewAmount').textContent=fmt(n);document.getElementById('walletPreviewFee').textContent=fmt(f);document.getElementById('walletPreviewTotal').textContent=fmt(n+f);document.getElementById('walletPreviewTier').textContent=tier;};
 if(amount){amount.addEventListener('input',update);document.querySelectorAll('.wallet-quick-btn').forEach(function(b){b.addEventListener('click',function(){amount.value=b.getAttribute('data-amount');update();});});update();}
 var qrText=<?= json_encode((string)($activeDeposit['qr_payload'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
 var qrTarget=document.getElementById('walletQr');if(qrTarget&&qrText){if(typeof QRCode!=='undefined')new QRCode(qrTarget,{text:qrText,width:220,height:220,correctLevel:QRCode.CorrectLevel.M,colorDark:'#000000',colorLight:'#FFFFFF'});else qrTarget.textContent='QR tidak dapat ditampilkan. Muat ulang halaman.';}
 var countdown=document.getElementById('walletCountdown');if(countdown){var deadline=Number(countdown.getAttribute('data-expiry')||0);var tick=function(){if(!deadline){countdown.textContent='Masa berlaku QRIS dari PG.';return;}var left=deadline-Date.now();if(left<=0){countdown.textContent='Masa berlaku invoice berakhir.';return;}var m=Math.floor(left/60000),s=Math.floor(left%60000/1000);countdown.textContent='Sisa '+m+' menit '+(s<10?'0':'')+s+' detik';};tick();setInterval(tick,1000);}
})();
</script>
<?php if (!empty($activeDeposit) && (string)($activeDeposit['status'] ?? '') === 'pending'): ?>
<script>
(function(){
 var invoice=<?= json_encode((string)$activeDeposit['invoice_code'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
 var csrf=<?= json_encode($csrf,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
 var statusUrl='reseller_deposit.php?ajax=wallet_status';
 var polling=true;
 var btn=document.getElementById('walletCheckButton');
 function check(silent){
  if(document.hidden)return;
  var note=document.getElementById('walletCheckNote');
  if(btn)btn.disabled=true;
  fetch(statusUrl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({csrf:csrf,invoice_code:invoice})})
   .then(function(r){return r.json();})
   .then(function(j){if(j&&(j.status==='credited'||j.status==='duplicate'||j.status==='paid')){polling=false;if(note)note.textContent='Deposit sudah dikonfirmasi. Memperbarui saldo...';setTimeout(function(){location.reload();},800);return;}if(j&&(j.deposit_status==='expired'||j.deposit_status==='failed')){polling=false;location.reload();return;}if(note&&!silent)note.textContent=(j&&j.message)||'Pembayaran belum terdeteksi. Coba cek kembali beberapa saat lagi.';})
   .catch(function(){if(note&&!silent)note.textContent='Status belum dapat diperiksa. Coba lagi.';})
   .finally(function(){if(btn)btn.disabled=false;});
 }
 if(btn)btn.addEventListener('click',function(e){e.preventDefault();check(false);});
 setInterval(function(){if(polling)check(true);},20000);
})();
</script>
<?php endif; ?>
</body>
</html>
