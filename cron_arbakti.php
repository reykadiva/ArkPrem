<?php
/**
 * ====================================================================
 * ArkPrem - CRON ARBAKTI
 * ====================================================================
 * Jaring pengaman kalau webhook telat atau gagal masuk:
 *   - cek ulang tagihan PENDING ke Arbakti
 *   - tandai transaksi yang tagihannya kedaluwarsa
 *   - sinkron katalog produk berkala
 *
 * Jalankan lewat cron hosting, contoh tiap 5 menit:
 *   php /home/user/public_html/cron_arbakti.php
 * ====================================================================
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/includes/arbakti/init.php';
arb_migrate();

$lockFile = __DIR__ . '/_cron_arbakti.lock';
$lock = @fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "cron lain masih berjalan\n";
    exit;
}

function arb_cron_line($msg) {
    echo '[' . date('H:i:s') . '] ' . $msg . PHP_EOL;
}

$cfg = arb_cfg();
if (!$cfg['enabled']) {
    arb_cron_line('Arbakti nonaktif, cron dilewati.');
    flock($lock, LOCK_UN);
    fclose($lock);
    exit;
}

$checked = 0;
$synced = 0;
$failed = 0;

// ------------------------------------------------------------
// 1. Tagihan PENDING: cek ulang ke Arbakti
// ------------------------------------------------------------
$q = mysqli_query($conn, "SELECT * FROM arbakti_payments
                          WHERE status='PENDING'
                            AND created_at >= (NOW() - INTERVAL 3 DAY)
                          ORDER BY id ASC LIMIT 40");
$pending = [];
if ($q) while ($r = mysqli_fetch_assoc($q)) $pending[] = $r;

foreach ($pending as $bill) {
    $ref = (string)$bill['reference_id'];
    $res = arb_bill_status($ref);
    $checked++;
    if (empty($res['ok'])) {
        arb_cron_line('cek gagal ' . $ref . ' -> ' . $res['error']);
        continue;
    }

    $remote = $res['bill'];
    $status = strtoupper((string)($remote['status'] ?? 'PENDING'));
    if ($status === 'PENDING') continue;

    $payload = [
        'id' => (string)($remote['id'] ?? $bill['ext_id']),
        'reference_id' => $ref,
        'status' => $status,
        'amount_gross' => (int)($remote['amount_gross'] ?? $bill['amount_gross']),
        'fee' => (int)($remote['fee'] ?? $bill['fee']),
        'amount_net' => (int)($remote['amount_net'] ?? $bill['amount_net']),
        'channel' => (string)($remote['channel'] ?? $bill['channel']),
        'channel_code' => (string)($remote['channel_code'] ?? $bill['channel_code']),
        'expires_at' => $remote['expires_at'] ?? $bill['expires_at'],
        'paid_at' => $remote['paid_at'] ?? null,
        'settled_at' => $remote['settled_at'] ?? null,
        'action' => $bill['action'],
    ];
    arb_payment_save($payload, (string)$bill['trx_local']);

    $trx = arb_trx_by_ref($ref);
    if (!$trx) continue;

    if (in_array($status, ['SUCCEEDED', 'SETTLED'], true)) {
        if (!in_array($trx['status'], ['COMPLETED', 'PROCESSING'], true)) {
            arb_trx_set_status($ref, 'PAID', null, 'PAID');
            $trx['status'] = 'PAID';
            $fulfil = arb_fulfil($trx);
            arb_cron_line('bayar terdeteksi ' . $ref . ' -> ' . $fulfil['note']);
            if (empty($fulfil['ok'])) $failed++;
        }
    } elseif (in_array($status, ['EXPIRED', 'FAILED'], true)) {
        if ($trx['status'] === 'WAITING') {
            arb_trx_set_status($ref, 'FAILED', 'Tagihan ' . strtolower($status) . ' sebelum dibayar.', $status);
            arb_cron_line('tagihan ' . strtolower($status) . ' ' . $ref);
        }
    }
}

// ------------------------------------------------------------
// 2. Transaksi PROCESSING yang menggantung: minta status ke supplier
// ------------------------------------------------------------
$q = mysqli_query($conn, "SELECT * FROM transactions
                          WHERE arb_source='topup' AND status='PROCESSING'
                            AND created_at >= (NOW() - INTERVAL 3 DAY)
                          ORDER BY id ASC LIMIT 20");
$processing = [];
if ($q) while ($r = mysqli_fetch_assoc($q)) $processing[] = $r;

foreach ($processing as $trx) {
    $ref = (string)$trx['trx_local'];
    $res = arb_get('/api/v1/check-status', ['ref_id' => $ref]);
    if (empty($res['ok']) || !is_array($res['data']['data'] ?? null)) continue;
    $remote = $res['data']['data'];
    $status = (string)($remote['status'] ?? '');
    $map = arb_status_map($status);
    if ($map === 'PROCESSING') continue;
    if ($map === 'COMPLETED') {
        $sn = trim((string)($remote['sn'] ?? ''));
        $msg = trim((string)($remote['message'] ?? 'Transaksi sukses.'));
        $text = $msg !== '' ? $msg : 'Transaksi sukses.';
        if ($sn !== '') $text .= "\nSN: " . $sn;
        arb_trx_set_status($ref, 'COMPLETED', $text, $status !== '' ? $status : 'Sukses');
    } else {
        $msg = trim((string)($remote['message'] ?? 'Transaksi gagal di supplier.'));
        arb_trx_set_status($ref, 'FAILED', $msg !== '' ? $msg : 'Transaksi gagal di supplier.', $status !== '' ? $status : 'Gagal');
    }
    arb_cron_line('status supplier ' . $ref . ' -> ' . $map);
}

// ------------------------------------------------------------
// 3. Sinkron katalog maksimal tiap 6 jam
// ------------------------------------------------------------
$lastSync = null;
$q = mysqli_query($conn, "SELECT created_at FROM arbakti_syncs WHERE ok=1 ORDER BY id DESC LIMIT 1");
if ($q) $lastSync = mysqli_fetch_assoc($q)['created_at'] ?? null;
$needSync = true;
if ($lastSync) {
    $needSync = (time() - strtotime($lastSync)) > 6 * 3600;
}

if ($needSync) {
    $sync = arb_sync_products(['topup']);
    $sync['otp'] = arb_otp_sync();
    $sync['sosmed'] = arb_sosmed_sync();
    foreach ($sync as $source => $row) {
        if (!empty($row['ok'])) {
            $synced += (int)$row['total'];
            arb_cron_line('sinkron ' . $source . ': ' . (int)$row['total'] . ' baris');
        } else {
            arb_cron_line('sinkron ' . $source . ' gagal: ' . $row['error']);
        }
    }
}

arb_cron_line('selesai. tagihan dicek=' . $checked . ' produk=' . $synced . ' gagal=' . $failed);

flock($lock, LOCK_UN);
fclose($lock);
