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
            case 'payment.succeeded':
            case 'payment.expired':
            case 'payment.settled':
            case 'payment.failed':
                return arb_handle_payment($event, $data, $ref);

            case 'order.success':
            case 'order.failed':
                return arb_handle_topup($event, $data, $ref);

            case 'otp.received':
                return arb_handle_otp_received($data, $ref);

            case 'otp.completed':
            case 'otp.canceled':
                return arb_handle_otp_close($event, $data, $ref);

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

            case 'withdrawal.succeeded':
            case 'withdrawal.failed':
                return arb_handle_withdrawal($event, $data, $ref);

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
            arb_trx_set_status($localRef, 'PROCESSING', null, 'ERROR');
            arb_log('fulfil', 'gagal kirim pesanan ' . $localRef, ['error' => $res['error'] ?? '']);
            return ['ok' => false, 'note' => 'pesanan gagal dikirim: ' . ($res['error'] ?? '')];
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

if (!function_exists('arb_handle_payment')) {
    function arb_handle_payment($event, array $data, $ref) {
        $referenceId = (string)($data['reference_id'] ?? $ref);
        if ($referenceId === '') return ['ok' => false, 'note' => 'reference_id kosong'];

        $bill = arb_payment_find($referenceId);
        $statusMap = [
            'payment.succeeded' => 'SUCCEEDED',
            'payment.expired' => 'EXPIRED',
            'payment.settled' => 'SETTLED',
            'payment.failed' => 'FAILED',
        ];
        $billStatus = $statusMap[$event] ?? 'UNKNOWN';

        $payload = [
            'id' => (string)($data['id'] ?? ($bill['ext_id'] ?? '')),
            'reference_id' => $referenceId,
            'status' => $billStatus,
            'amount_gross' => (int)($data['amount_gross'] ?? ($bill['amount_gross'] ?? 0)),
            'fee' => (int)($data['fee'] ?? ($bill['fee'] ?? 0)),
            'amount_net' => (int)($data['amount_net'] ?? ($bill['amount_net'] ?? 0)),
            'channel' => (string)($data['channel'] ?? ($bill['channel'] ?? '')),
            'channel_code' => (string)($data['channel_code'] ?? ($bill['channel_code'] ?? '')),
            'expires_at' => $bill['expires_at'] ?? null,
            'paid_at' => $event === 'payment.succeeded' ? ($data['paid_at'] ?? date('c')) : ($bill['paid_at'] ?? null),
            'settled_at' => $event === 'payment.settled' ? ($data['settled_at'] ?? date('c')) : ($bill['settled_at'] ?? null),
            'action' => $bill['action'] ?? [],
        ];
        arb_payment_save($payload, (string)($bill['trx_local'] ?? ''));

        $trx = arb_find_trx($referenceId, $data);
        if (!$trx) return ['ok' => true, 'note' => 'tagihan tanpa transaksi lokal'];

        $localRef = (string)$trx['trx_local'];

        if ($event === 'payment.succeeded') {
            if (in_array($trx['status'], ['COMPLETED', 'PROCESSING'], true)) {
                return ['ok' => true, 'note' => 'sudah diproses'];
            }
            arb_trx_set_status($localRef, 'PAID', null, 'PAID');
            $trx['status'] = 'PAID';
            return arb_fulfil($trx);
        }

        if ($event === 'payment.expired' || $event === 'payment.failed') {
            if ($trx['status'] === 'WAITING') {
                arb_trx_set_status($localRef, 'FAILED', 'Tagihan ' . strtolower($billStatus) . ' sebelum dibayar.', $billStatus);
            }
            return ['ok' => true, 'note' => 'tagihan ' . strtolower($billStatus)];
        }

        return ['ok' => true, 'note' => 'dana cair dicatat'];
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

if (!function_exists('arb_handle_otp_received')) {
    function arb_handle_otp_received(array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref otp tidak dikenal'];
        $localRef = (string)$trx['trx_local'];

        $code = trim((string)($data['otp_code'] ?? ($data['code'] ?? '')));
        $number = trim((string)($data['phone_number'] ?? ($data['number'] ?? '')));
        $text = 'Kode OTP: ' . ($code !== '' ? $code : '-');
        if ($number !== '') $text = 'Nomor: ' . $number . "\n" . $text;
        arb_trx_append_account($localRef, $text);
        arb_trx_set_status($localRef, 'PROCESSING', null, 'OTP_RECEIVED');
        return ['ok' => true, 'note' => 'kode otp diterima'];
    }
}

if (!function_exists('arb_handle_otp_close')) {
    function arb_handle_otp_close($event, array $data, $ref) {
        $trx = arb_find_trx($ref, $data);
        if (!$trx) return ['ok' => true, 'note' => 'ref otp tidak dikenal'];
        $localRef = (string)$trx['trx_local'];
        if ($event === 'otp.completed') {
            arb_trx_set_status($localRef, 'COMPLETED', null, 'OTP_DONE');
            return ['ok' => true, 'note' => 'otp selesai'];
        }
        arb_trx_set_status($localRef, 'FAILED', 'Order OTP dibatalkan.', 'OTP_CANCELED');
        return ['ok' => true, 'note' => 'otp batal'];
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


if (!function_exists('arb_handle_withdrawal')) {
    function arb_handle_withdrawal($event, array $data, $ref) {
        global $conn;
        if (!$conn) return ['ok' => true, 'note' => 'db tidak siap'];

        $status = $event === 'withdrawal.succeeded' ? 'SUCCEEDED' : 'FAILED';
        $keys = [
            (string)($data['id'] ?? ''),
            (string)($data['reference_id'] ?? ''),
            (string)$ref,
        ];
        $note = mysqli_real_escape_string($conn, mb_substr((string)($data['note'] ?? $data['message'] ?? ''), 0, 255));
        $hit = 0;
        foreach ($keys as $key) {
            if ($key === '') continue;
            $k = mysqli_real_escape_string($conn, $key);
            mysqli_query($conn, "UPDATE arbakti_withdrawals SET status='$status', note='$note' WHERE ext_id='$k'");
            $hit += mysqli_affected_rows($conn);
            if ($hit > 0) break;
        }
        return ['ok' => true, 'note' => 'penarikan ' . strtolower($status)];
    }
}
