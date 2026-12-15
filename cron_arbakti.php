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
// 1. Invoice QRIS ShopeePay yang masih pending: sinkron status
// ------------------------------------------------------------
$checked = 0;
$q = mysqli_query($conn, "SELECT trx_local FROM shopee_invoices
                          WHERE status='pending'
                            AND created_at >= (NOW() - INTERVAL 3 DAY)
                          ORDER BY id ASC LIMIT 40");
$pending = [];
if ($q) while ($r = mysqli_fetch_assoc($q)) $pending[] = $r;

foreach ($pending as $inv) {
    $trx = (string)$inv['trx_local'];
    $sync = shopee_sync_status($trx);
    $checked++;
    if (empty($sync['ok'])) {
        arb_cron_line('cek gagal ' . $trx . ' -> ' . $sync['error']);
        continue;
    }
    if ($sync['status'] === 'paid') {
        $fulfil = shopee_pay_invoice($trx);
        arb_cron_line('bayar terdeteksi ' . $trx . ' -> ' . ($fulfil['note'] ?? ''));
        if (empty($fulfil['ok'])) $failed++;
    } elseif (in_array($sync['status'], ['expired', 'cancelled'], true)) {
        $row = arb_trx_by_ref($trx);
        if ($row && $row['status'] === 'WAITING') {
            shopee_set_trx_status($trx, 'FAILED', 'Tagihan QRIS ' . $sync['status'] . ' sebelum dibayar.', strtoupper($sync['status']));
            arb_cron_line('tagihan ' . $sync['status'] . ' ' . $trx);
        }
    }
}

// ------------------------------------------------------------
// 2A. Retry aman transaksi BARU pasca-deploy yang gagal terkirim ke supplier
// ------------------------------------------------------------
$retryCutoff = trim((string)ark_setting('arbakti_retry_cutoff', ''));
if ($retryCutoff === '') {
    // Inisialisasi cutoff saat pertama kali versi ini berjalan: transaksi lama tidak pernah di-retry.
    ark_save_setting('arbakti_retry_cutoff', date('Y-m-d H:i:s'));
} else {
    $cutoffEsc = mysqli_real_escape_string($conn, $retryCutoff);
    $qRetry = mysqli_query($conn, "SELECT * FROM transactions
                                   WHERE arb_source IN ('topup','sosmed')
                                     AND status IN ('PAID','PROCESSING')
                                     AND (inv_order IS NULL OR inv_order='')
                                     AND supplier_status IN ('PAID','ERROR')
                                     AND created_at >= '$cutoffEsc'
                                   ORDER BY id ASC LIMIT 10");
    $toRetry = [];
    if ($qRetry) while ($r = mysqli_fetch_assoc($qRetry)) $toRetry[] = $r;

    foreach ($toRetry as $rTrx) {
        $rRef = (string)$rTrx['trx_local'];
        $rRefEsc = mysqli_real_escape_string($conn, $rRef);
        mysqli_query(
            $conn,
            "UPDATE transactions
             SET status='PROCESSING', supplier_status='RETRYING'
             WHERE trx_local='$rRefEsc'
               AND status IN ('PAID','PROCESSING')
               AND (inv_order IS NULL OR inv_order='')
               AND supplier_status IN ('PAID','ERROR')
             LIMIT 1"
        );
        if (mysqli_affected_rows($conn) !== 1) continue;
        $rTrx['status'] = 'PROCESSING';
        $ret = arb_fulfil($rTrx);
        arb_cron_line('retry supplier ' . $rRef . ' -> ' . ($ret['note'] ?? ''));
    }
}

// ------------------------------------------------------------
// 2B. Transaksi PROCESSING (Top Up & Sosmed): sinkron status ke supplier
// ------------------------------------------------------------
$q = mysqli_query($conn, "SELECT * FROM transactions
                          WHERE arb_source IN ('topup','sosmed') AND status='PROCESSING'
                            AND COALESCE(supplier_status,'') <> 'RETRYING'
                            AND created_at >= (NOW() - INTERVAL 3 DAY)
                          ORDER BY id ASC LIMIT 30");
$processing = [];
if ($q) while ($r = mysqli_fetch_assoc($q)) $processing[] = $r;

foreach ($processing as $trx) {
    $ref = (string)$trx['trx_local'];
    $src = (string)($trx['arb_source'] ?? '');
    if ($src === 'sosmed') {
        $res = arb_get('/api/v1/sosmed/status', ['ref_id' => $ref]);
        if (empty($res['ok']) && (int)($res['status'] ?? 0) === 404) {
            $res = arb_get('/api/v1/check-status', ['ref_id' => $ref]);
        }
    } else {
        $res = arb_get('/api/v1/check-status', ['ref_id' => $ref]);
    }
    if (empty($res['ok'])) continue;
    $remote = is_array($res['data']['data'] ?? null) ? $res['data']['data'] : (is_array($res['data']) ? $res['data'] : null);
    if (!is_array($remote)) continue;
    $status = (string)($remote['status'] ?? '');
    $map = arb_status_map($status);
    if ($src === 'sosmed' && in_array(strtolower(trim($status)), ['error', 'refunded'], true)) {
        $map = 'FAILED';
    }
    if ($map === 'PROCESSING') continue;
    if ($map === 'COMPLETED') {
        $sn = trim((string)($remote['sn'] ?? ''));
        $msg = trim((string)($remote['message'] ?? ($src === 'sosmed' ? 'Pesanan sosmed terkirim penuh.' : 'Transaksi sukses.')));
        $text = $msg !== '' ? $msg : 'Transaksi sukses.';
        if ($sn !== '') $text .= "\nSN: " . $sn;

        $meta = ['type' => $src];
        if ($sn !== '') $meta['sn'] = $sn;
        if ($src === 'sosmed') {
            $meta['start_count'] = (int)($remote['start_count'] ?? 0);
            $meta['remains'] = (int)($remote['remains'] ?? 0);
        }
        $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $accountData = $metaLine . "\n" . $text;

        arb_trx_set_status($ref, 'COMPLETED', $accountData, $status !== '' ? $status : 'Sukses');
    } else {
        $msg = trim((string)($remote['message'] ?? 'Transaksi tidak dapat diproses.'));
        $meta = ['type' => $src, 'error' => $msg !== '' ? $msg : 'Transaksi tidak dapat diproses.'];
        $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $accountData = $metaLine . "\n" . ($msg !== '' ? $msg : 'Transaksi tidak dapat diproses.');
        arb_trx_set_status($ref, 'FAILED', $accountData, $status !== '' ? $status : 'Gagal');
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
