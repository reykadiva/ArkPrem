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
                                     AND COALESCE(retry_count, 0) < 4
                                     AND created_at >= '$cutoffEsc'
                                   ORDER BY id ASC LIMIT 10");
    $toRetry = [];
    if ($qRetry) while ($r = mysqli_fetch_assoc($qRetry)) $toRetry[] = $r;

    foreach ($toRetry as $rTrx) {
        $rRef = (string)$rTrx['trx_local'];
        $rRefEsc = mysqli_real_escape_string($conn, $rRef);
        $currentRetryCount = max(0, (int)($rTrx['retry_count'] ?? 0));
        mysqli_query(
            $conn,
            "UPDATE transactions
             SET status='PROCESSING', supplier_status='RETRYING', retry_count = COALESCE(retry_count, 0) + 1
             WHERE trx_local='$rRefEsc'
               AND status IN ('PAID','PROCESSING')
               AND (inv_order IS NULL OR inv_order='')
               AND supplier_status IN ('PAID','ERROR')
             LIMIT 1"
        );
        if (mysqli_affected_rows($conn) !== 1) continue;
        $rTrx['status'] = 'PROCESSING';
        $ret = arb_fulfil($rTrx);

        // Jika retry gagal dan sudah mencapai batas maksimal (akan jadi 4 setelah increment)
        if (empty($ret['ok']) && $currentRetryCount >= 3) {
            mysqli_query($conn, "UPDATE transactions SET supplier_status='RETRY_EXHAUSTED' WHERE trx_local='$rRefEsc' LIMIT 1");
            if (function_exists('ark_log_system')) {
                ark_log_system('Arbakti - Retry Exhausted', 'Transaksi gagal setelah 4x retry: ' . ($ret['note'] ?? 'tidak ada catatan'), [
                    'provider' => 'Arbakti',
                    'event' => 'retry.exhausted',
                    'product' => (string)($rTrx['product_name'] ?? ''),
                    'wa' => (string)($rTrx['target_wa'] ?? ''),
                    'extra' => ['trx' => $rRef, 'retry_count' => ($currentRetryCount + 1)]
                ]);
            }
        }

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
// 3. Sinkron katalog per sumber maksimal tiap 5 menit
// ------------------------------------------------------------
$needSources = [];
foreach (['topup', 'sosmed'] as $source) {
    $q = mysqli_query($conn, "SELECT created_at FROM arbakti_syncs WHERE source='" . mysqli_real_escape_string($conn, $source) . "' AND ok=1 ORDER BY id DESC LIMIT 1");
    $lastSync = $q ? (mysqli_fetch_assoc($q)['created_at'] ?? null) : null;
    if (!$lastSync || (time() - strtotime($lastSync)) >= 300) {
        $needSources[] = $source;
    }
}
$syncedTopup = 0;
$syncedSosmed = 0;
if (!empty($needSources)) {
    $syncLockQ = @mysqli_query($conn, "SELECT GET_LOCK('arkprem_arbakti_sync', 0) AS got");
    $gotSyncLock = $syncLockQ ? (int)(mysqli_fetch_assoc($syncLockQ)['got'] ?? 0) : 0;
    if ($gotSyncLock === 1) {
        try {
            $syncRes = arb_sync_products($needSources);
            foreach ($syncRes as $source => $row) {
                if (!empty($row['ok'])) {
                    $cnt = (int)($row['total'] ?? 0);
                    $synced += $cnt;
                    if ($source === 'topup') $syncedTopup = $cnt;
                    if ($source === 'sosmed') $syncedSosmed = $cnt;
                    arb_cron_line('sinkron ' . $source . ': ' . $cnt . ' baris');
                } else {
                    arb_cron_line('sinkron ' . $source . ' gagal: ' . (string)($row['error'] ?? 'balasan tidak dikenal'));
                }
            }
            arb_cron_line('total sinkron katalog: ' . $synced . ' (topup=' . $syncedTopup . ', sosmed=' . $syncedSosmed . ')');
        } finally {
            @mysqli_query($conn, "SELECT RELEASE_LOCK('arkprem_arbakti_sync')");
        }
    } else {
        arb_cron_line('sinkron katalog dilewati: proses sync lain sedang berjalan.');
    }
}

// ------------------------------------------------------------
// 4. Pembersihan manual override yang salah (harga < modal)
// ------------------------------------------------------------
$clearInvalid = mysqli_query($conn, "
    UPDATE arbakti_products
    SET price_manual_reseller = NULL, price_manual_buyer = NULL
    WHERE price_manual_reseller < price_modal OR price_manual_buyer < price_modal
");
$cleared = mysqli_affected_rows($conn);
if ($cleared > 0) {
    arb_cron_line('dibersihkan ' . $cleared . ' manual override yang di bawah modal');
}

// ------------------------------------------------------------
// 5. Recalculate harga produk yang masih di bawah modal
// ------------------------------------------------------------
$fixCount = 0;
$qFix = mysqli_query($conn, "SELECT * FROM arbakti_products 
                             WHERE price_reseller < price_modal OR price_buyer < price_modal
                             LIMIT 100");
if ($qFix) {
    while ($row = mysqli_fetch_assoc($qFix)) {
        $modal = (float)$row['price_modal'];
        if ($modal <= 0) continue;
        
        $over = [
            'reseller' => $row['price_manual_reseller'] !== null ? (float)$row['price_manual_reseller'] : null,
            'buyer' => $row['price_manual_buyer'] !== null ? (float)$row['price_manual_buyer'] : null
        ];
        
        $prices = ark_arbakti_prices($row['source'], (string)$row['brand'], $modal, $over);
        $reseller = round((float)$prices['reseller']);
        $buyer = round((float)$prices['buyer']);
        
        // Apply safeguard
        if ($reseller < $modal) $reseller = ceil($modal * 1.05);
        if ($buyer < $modal) $buyer = ceil($modal * 1.10);
        if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
        
        $id = (int)$row['id'];
        mysqli_query($conn, "UPDATE arbakti_products 
                            SET price_reseller=$reseller, price_buyer=$buyer 
                            WHERE id=$id LIMIT 1");
        $fixCount++;
    }
}
if ($fixCount > 0) {
    arb_cron_line('diperbaiki ' . $fixCount . ' produk dengan harga di bawah modal');
}

arb_cron_line('selesai. tagihan dicek=' . $checked . ' produk=' . $synced . ' gagal=' . $failed . ' dibersihkan=' . $cleared . ' diperbaiki=' . $fixCount);

flock($lock, LOCK_UN);
fclose($lock);
