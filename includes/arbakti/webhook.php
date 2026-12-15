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
        if (in_array($status, ['success', 'sukses', 'completed'], true)) {
            $items = arb_order_items_text($data);
            $text = $items !== '' ? $items : (string)($data['sn'] ?? ($data['message'] ?? 'Pesanan selesai.'));
            arb_trx_set_status($localRef, 'COMPLETED', $text, $status !== '' ? $status : 'SUCCESS');
            return ['ok' => true, 'note' => 'pesanan selesai'];
        }
        if (in_array($status, ['failed', 'gagal'], true)) {
            $msg = (string)($data['message'] ?? 'Pesanan ditolak supplier.');
            arb_trx_set_status($localRef, 'FAILED', $msg !== '' ? $msg : 'Pesanan ditolak supplier.', 'FAILED');
            return ['ok' => true, 'note' => 'pesanan gagal di supplier'];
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
            $text = $msg;
            if ($sn !== '') $text = ($text !== '' ? $text . "\n" : '') . 'SN: ' . $sn;
            if ($text === '') $text = 'Transaksi sukses.';
            arb_trx_set_status($localRef, 'COMPLETED', $text, $supplierStatus !== '' ? $supplierStatus : 'Sukses');
            return ['ok' => true, 'note' => 'topup sukses'];
        }

        arb_trx_set_status($localRef, 'FAILED', $msg !== '' ? $msg : 'Transaksi gagal di supplier.', $supplierStatus !== '' ? $supplierStatus : 'Gagal');
        return ['ok' => true, 'note' => 'topup gagal'];
    }
}

if (!function_exists('arb_handle_sosmed')) {
    function arb_handle_sosmed($event, array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref sosmed tidak dikenal'];
        $localRef = (string)$trx['trx_local'];
        $remains = trim((string)($data['remains'] ?? ''));

        if ($event === 'sosmed.success') {
            arb_trx_set_status($localRef, 'COMPLETED', 'Pesanan sosmed terkirim penuh.', 'success');
            return ['ok' => true, 'note' => 'sosmed sukses'];
        }
        if ($event === 'sosmed.partial') {
            arb_trx_set_status($localRef, 'PROCESSING', 'Terkirim sebagian, sisa ' . ($remains !== '' ? $remains : '-') . '.', 'partial');
            return ['ok' => true, 'note' => 'sosmed partial'];
        }
        arb_trx_set_status($localRef, 'FAILED', 'Pesanan sosmed gagal di provider.', 'failed');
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
