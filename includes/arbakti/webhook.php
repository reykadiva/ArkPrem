<?php
/**
 * ====================================================================
 * ArkPrem - PEMROSES WEBHOOK ARBAKTI
 * ====================================================================
 * Dipanggil oleh webhook.php setelah signature terverifikasi.
 * Setiap fungsi mengembalikan ['ok' => bool, 'note' => string].
 * ====================================================================
 */

if (!defined('ARB_WEBHOOK_LOADED')) {
    define('ARB_WEBHOOK_LOADED', true);
}

if (!function_exists('arb_find_trx')) {
    function arb_find_trx($ref, array $data = []) {
        $trx = arb_trx_by_ref($ref);
        if ($trx) return $trx;
        $alt = (string)($data['reference_id'] ?? '');
        if ($alt !== '' && $alt !== $ref) {
            $trx = arb_trx_by_ref($alt);
            if ($trx) return $trx;
        }
        return arb_trx_by_inv($ref);
    }
}

if (!function_exists('arb_webhook_process')) {
    function arb_webhook_process($event, array $body, $ref) {
        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $event = (string)$event;

        switch ($event) {
            case 'order.success':
            case 'order.failed':
                return arb_handle_topup($event, $data, $ref);

            case 'sosmed.success':
            case 'sosmed.partial':
            case 'sosmed.failed':
                return arb_handle_sosmed($event, $data, $ref);

            case 'manual.success':
            case 'manual.shipped':
            case 'manual.failed':
                return arb_handle_manual($event, $data, $ref);

            case 'deposit.success':
            case 'deposit.expired':
                return ['ok' => true, 'note' => 'dicatat tanpa aksi lokal'];

            case 'report.replied':
            case 'report.closed':
                return ['ok' => true, 'note' => 'dicatat tanpa aksi lokal'];

            default:
                return ['ok' => true, 'note' => 'event tidak dikenal'];
        }
    }
}

if (!function_exists('arb_fulfil')) {
    /**
     * Teruskan pesanan ke supplier setelah pembayaran masuk.
     */
    function arb_fulfil(array $trx) {
        $localRef = (string)$trx['trx_local'];

        if (($trx['status'] ?? '') === 'COMPLETED') {
            return ['ok' => true, 'note' => 'sudah selesai'];
        }

        $res = arb_place_order($trx);
        if (empty($res['ok'])) {
            $errMsg = trim((string)($res['error'] ?? 'Pesanan gagal dikirim ke Arbakti.'));

            // Price guard menolak bila modal melebihi bayar atau tarif tidak bisa diverifikasi.
            if (!empty($res['price_guard'])) {
                $accountData = $errMsg;
                if (isset($res['modal_cost'], $res['amount_pay'], $res['diff']) && (int)$res['modal_cost'] > 0) {
                    $accountData .= ' Modal: Rp ' . number_format((int)$res['modal_cost'], 0, ',', '.')
                        . '; pembayaran: Rp ' . number_format((int)$res['amount_pay'], 0, ',', '.')
                        . '; selisih: Rp ' . number_format((int)$res['diff'], 0, ',', '.') . '.';
                }
                arb_trx_set_status($localRef, 'GUARD_HOLD', $accountData, 'PRICE_GUARD');
                arb_log('price_guard', 'order blocked ' . $localRef, ['error' => $errMsg]);
                if (function_exists('ark_log_system')) {
                    ark_log_system('Arbakti Price Guard', $errMsg, [
                        'provider' => 'Arbakti',
                        'event' => 'price_guard.blocked',
                        'product' => (string)($trx['product_name'] ?? ''),
                        'wa' => (string)($trx['target_wa'] ?? ''),
                        'extra' => ['trx' => $localRef, 'source' => (string)($trx['arb_source'] ?? ''), 'service_id' => (string)($trx['arb_ext_id'] ?? '')],
                    ]);
                }
                return ['ok' => true, 'note' => 'blocked by price guard'];
            }

            // Error lain = PROCESSING + ERROR status untuk retry
            arb_trx_set_status($localRef, 'PROCESSING', null, 'ERROR');
            arb_log('fulfil', 'gagal kirim pesanan ' . $localRef, ['error' => $errMsg]);
            if (function_exists('ark_log_system')) {
                ark_log_system('Arbakti - Order', $errMsg, [
                    'provider' => 'Arbakti',
                    'event' => 'order.create',
                    'product' => (string)($trx['product_name'] ?? ''),
                    'wa' => (string)($trx['target_wa'] ?? ''),
                    'extra' => [
                        'trx' => $localRef,
                        'source' => (string)($trx['arb_source'] ?? ''),
                        'raw' => substr((string)($res['raw'] ?? ''), 0, 500),
                    ],
                ]);
            }
            return ['ok' => false, 'note' => 'pesanan gagal dikirim: ' . $errMsg];
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $supplierRef = (string)($res['ref'] ?? '');
        if ($supplierRef !== '') arb_trx_set_inv($localRef, $supplierRef);

        $status = strtolower((string)($data['status'] ?? ''));
        $source = (string)($trx['arb_source'] ?? '');

        if (in_array($status, ['success', 'sukses', 'completed'], true)) {
            $items = arb_order_items_text($data);
            $text = $items !== '' ? $items : (string)($data['sn'] ?? ($data['message'] ?? 'Pesanan selesai.'));
            $meta = ['type' => $source];
            $sn = trim((string)($data['sn'] ?? ''));
            if ($sn !== '') $meta['sn'] = $sn;
            if ($source === 'sosmed') {
                $meta['start_count'] = (int)($data['start_count'] ?? 0);
                $meta['remains'] = (int)($data['remains'] ?? 0);
            }
            $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $accountData = $metaLine . "\n" . $text;
            arb_trx_set_status($localRef, 'COMPLETED', $accountData, $status !== '' ? $status : 'SUCCESS');
            return ['ok' => true, 'note' => 'pesanan selesai'];
        }
        if (in_array($status, ['failed', 'gagal'], true)) {
            $msg = (string)($data['message'] ?? 'Pesanan tidak dapat diproses.');
            $meta = ['type' => $source, 'error' => $msg !== '' ? $msg : 'Pesanan tidak dapat diproses.'];
            $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $accountData = $metaLine . "\n" . ($msg !== '' ? $msg : 'Pesanan tidak dapat diproses.');
            arb_trx_set_status($localRef, 'FAILED', $accountData, 'FAILED');
            return ['ok' => true, 'note' => 'pesanan tidak dapat diproses'];
        }

        $sn = trim((string)($data['sn'] ?? ''));
        arb_trx_set_status($localRef, 'PROCESSING', $sn !== '' ? $sn : null, $status !== '' ? $status : 'PENDING');
        return ['ok' => true, 'note' => 'pesanan diproses supplier'];
    }
}

if (!function_exists('arb_handle_topup')) {
    function arb_handle_topup($event, array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref tidak dikenal'];

        $localRef = (string)$trx['trx_local'];
        $sn = trim((string)($data['sn'] ?? ''));
        $msg = trim((string)($data['msg'] ?? ($data['message'] ?? '')));
        $supplierStatus = (string)($data['status'] ?? '');

        if ($event === 'order.success') {
            $meta = ['type' => 'topup'];
            if ($sn !== '') $meta['sn'] = $sn;
            if ($msg !== '') $meta['message'] = $msg;
            $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $text = $msg;
            if ($sn !== '') $text = ($text !== '' ? $text . "\n" : '') . 'SN: ' . $sn;
            if ($text === '') $text = 'Transaksi sukses.';
            $accountData = $metaLine . "\n" . $text;
            arb_trx_set_status($localRef, 'COMPLETED', $accountData, $supplierStatus !== '' ? $supplierStatus : 'Sukses');
            return ['ok' => true, 'note' => 'topup sukses'];
        }

        $meta = ['type' => 'topup', 'error' => $msg !== '' ? $msg : 'Transaksi tidak dapat diproses.'];
        $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $accountData = $metaLine . "\n" . ($msg !== '' ? $msg : 'Transaksi tidak dapat diproses.');
        arb_trx_set_status($localRef, 'FAILED', $accountData, $supplierStatus !== '' ? $supplierStatus : 'Gagal');
        return ['ok' => true, 'note' => 'topup gagal'];
    }
}

if (!function_exists('arb_handle_sosmed')) {
    function arb_handle_sosmed($event, array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref sosmed tidak dikenal'];
        $localRef = (string)$trx['trx_local'];
        $remains = (int)($data['remains'] ?? 0);
        $startCount = (int)($data['start_count'] ?? 0);

        if ($event === 'sosmed.success') {
            $meta = ['type' => 'sosmed', 'start_count' => $startCount, 'remains' => 0];
            $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $accountData = $metaLine . "\n" . 'Pesanan sosmed terkirim penuh.';
            arb_trx_set_status($localRef, 'COMPLETED', $accountData, 'success');
            return ['ok' => true, 'note' => 'sosmed sukses'];
        }
        if ($event === 'sosmed.partial') {
            $meta = ['type' => 'sosmed', 'start_count' => $startCount, 'remains' => $remains];
            $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $text = 'Terkirim sebagian, sisa ' . ($remains > 0 ? $remains : '-') . '.';
            $accountData = $metaLine . "\n" . $text;
            arb_trx_set_status($localRef, 'PROCESSING', $accountData, 'partial');
            return ['ok' => true, 'note' => 'sosmed partial'];
        }
        $meta = ['type' => 'sosmed', 'error' => 'Pesanan sosmed gagal di provider.'];
        $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $accountData = $metaLine . "\n" . 'Pesanan sosmed gagal di provider.';
        arb_trx_set_status($localRef, 'FAILED', $accountData, 'failed');
        return ['ok' => true, 'note' => 'sosmed gagal'];
    }
}

if (!function_exists('arb_handle_manual')) {
    function arb_handle_manual($event, array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref manual tidak dikenal'];
        $localRef = (string)$trx['trx_local'];

        if ($event === 'manual.success') {
            $text = trim((string)($data['note'] ?? ($data['message'] ?? '')));
            arb_trx_set_status($localRef, 'COMPLETED', $text !== '' ? $text : 'Pesanan manual selesai.', 'success');
            return ['ok' => true, 'note' => 'manual sukses'];
        }
        if ($event === 'manual.shipped') {
            $resi = trim((string)($data['tracking_no'] ?? ''));
            arb_trx_append_account($localRef, 'Resi: ' . ($resi !== '' ? $resi : '-'));
            arb_trx_set_status($localRef, 'COMPLETED', null, 'shipped');
            return ['ok' => true, 'note' => 'manual dikirim'];
        }
        arb_trx_set_status($localRef, 'FAILED', 'Pesanan manual gagal.', 'failed');
        return ['ok' => true, 'note' => 'manual gagal'];
    }
}
