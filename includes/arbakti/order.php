<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: transaksi lokal dan pesanan ke supplier
 * ====================================================================
 */

// ============================================================
// TRANSAKSI LOKAL
// ============================================================
if (!function_exists('arb_trx_by_ref')) {
    function arb_trx_by_ref($ref) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $q = mysqli_query($conn, "SELECT * FROM transactions WHERE trx_local='$r' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_trx_by_inv')) {
    function arb_trx_by_inv($invOrder) {
        global $conn;
        $v = mysqli_real_escape_string($conn, (string)$invOrder);
        if ($v === '') return null;
        $q = mysqli_query($conn, "SELECT * FROM transactions WHERE inv_order='$v' LIMIT 1");
        return $q ? mysqli_fetch_assoc($q) : null;
    }
}

if (!function_exists('arb_trx_set_status')) {
    function arb_trx_set_status($ref, $status, $accountData = null, $supplierStatus = null) {
        global $conn;
        $allowed = ['WAITING', 'PAID', 'PROCESSING', 'COMPLETED', 'FAILED', 'GUARD_HOLD'];
        $status = strtoupper((string)$status);
        if (!in_array($status, $allowed, true)) return false;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $st = mysqli_real_escape_string($conn, $status);
        $sets = ["status='$st'"];
        if ($accountData !== null) {
            $ad = mysqli_real_escape_string($conn, (string)$accountData);
            $sets[] = "account_data='$ad'";
        }
        if ($supplierStatus !== null) {
            $ss = mysqli_real_escape_string($conn, mb_substr((string)$supplierStatus, 0, 32));
            $sets[] = "supplier_status='$ss'";
        }
        if ($status === 'PAID') $sets[] = "paid_at=IFNULL(paid_at, NOW())";
        return mysqli_query($conn, "UPDATE transactions SET " . implode(', ', $sets) . " WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_trx_set_inv')) {
    function arb_trx_set_inv($ref, $invOrder) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $v = mysqli_real_escape_string($conn, mb_substr((string)$invOrder, 0, 50));
        if ($v === '') return false;
        return mysqli_query($conn, "UPDATE transactions SET inv_order='$v' WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_trx_append_account')) {
    function arb_trx_append_account($ref, $text) {
        global $conn;
        $r = mysqli_real_escape_string($conn, (string)$ref);
        $t = mysqli_real_escape_string($conn, (string)$text);
        if (trim((string)$text) === '') return false;
        $q = mysqli_query($conn, "SELECT account_data FROM transactions WHERE trx_local='$r' LIMIT 1");
        $old = $q ? (string)(mysqli_fetch_assoc($q)['account_data'] ?? '') : '';
        $new = $old === '' ? $t : rtrim($old) . "\n" . $t;
        return mysqli_query($conn, "UPDATE transactions SET account_data='$new' WHERE trx_local='$r' LIMIT 1");
    }
}

if (!function_exists('arb_status_map')) {
    function arb_status_map($supplierStatus) {
        $s = strtolower(trim((string)$supplierStatus));
        if (in_array($s, ['sukses', 'success', 'completed'], true)) return 'COMPLETED';
        if (in_array($s, ['gagal', 'failed', 'cancel', 'canceled', 'cancelled'], true)) return 'FAILED';
        return 'PROCESSING';
    }
}

if (!function_exists('arb_mark_paid')) {
    /**
     * Pembayaran terkonfirmasi (webhook PG atau cron): tandai PAID, lalu
     * langsung kirim pesanan ke Product & Order API Arbakti. Saldo modal
     * Arbakti yang dipakai, bukan saldo PG. Status COMPLETED diisi begitu
     * supplier menjawab sukses.
     */
    function arb_mark_paid($ref, array $data = []) {
        global $conn;
        $trx = arb_trx_by_ref((string)$ref);
        if (!$trx) {
            $alt = (string)($data['reference_id'] ?? '');
            if ($alt !== '' && $alt !== (string)$ref) $trx = arb_trx_by_ref($alt);
        }
        if (!$trx) return ['ok' => true, 'note' => 'transaksi lokal tidak ditemukan'];

        $localRef = (string)$trx['trx_local'];
        $rEsc = mysqli_real_escape_string($conn, $localRef);
        mysqli_query(
            $conn,
            "UPDATE transactions
             SET status='PROCESSING', paid_at=IFNULL(paid_at, NOW()), supplier_status='PAID'
             WHERE trx_local='{$rEsc}' AND status IN ('WAITING','PAID') AND (inv_order IS NULL OR inv_order='')
             LIMIT 1"
        );
        if (mysqli_affected_rows($conn) !== 1) {
            return ['ok' => true, 'note' => 'sudah diproses'];
        }

        $trx['status'] = 'PROCESSING';
        return arb_fulfil($trx);
    }
}

// ============================================================
// PRICE GUARD: Validasi Harga Modal
// ============================================================
if (!function_exists('arb_price_guard_decision')) {
    function arb_price_guard_decision($source, $unitPrice, $qty, $amountPay) {
        if (!is_numeric($unitPrice) || (float)$unitPrice <= 0) return ['ok' => false, 'unverified' => true];
        $qty = max(1, (int)$qty);
        $cost = $source === 'sosmed' ? (int)ceil((float)$unitPrice * $qty / 1000) : (int)ceil((float)$unitPrice);
        $amountPay = max(0, (int)$amountPay);
        return ['ok' => $amountPay > 0 && $cost <= $amountPay, 'modal_cost' => $cost, 'amount_pay' => $amountPay, 'diff' => max(0, $cost - $amountPay)];
    }
}

if (!function_exists('arb_payment_net_amount')) {
    function arb_payment_net_amount(array $trx) {
        $gross = max(0, (int)($trx['amount_pay'] ?? 0));
        if (function_exists('shopee_invoice_find')) {
            $invoice = shopee_invoice_find((string)($trx['trx_local'] ?? ''));
            if (is_array($invoice)) {
                $charged = isset($invoice['amount']) ? (int)$invoice['amount'] : $gross;
                $fee = max(0, (int)($invoice['fee'] ?? 0));
                if ($charged > 0) return max(0, $charged - $fee);
            }
        }
        return $gross;
    }
}

if (!function_exists('arb_check_price_before_order')) {
    function arb_check_price_before_order(array $trx) {
        $source = (string)($trx['arb_source'] ?? '');
        $qty = max(1, (int)($trx['qty'] ?? 1));
        $amountPay = arb_payment_net_amount($trx);
        $extId = (string)($trx['arb_ext_id'] ?? '');
        if ($source === '' || $extId === '' || $amountPay <= 0) return ['ok' => false, 'unverified' => true];

        $meta = json_decode((string)($trx['arb_variant'] ?? ''), true);
        if (!is_array($meta)) $meta = [];
        if ($source === 'sosmed') {
            $id = (string)((int)($meta['service'] ?? 0) ?: (int)$extId);
            $res = arb_get('/api/v1/sosmed/services');
            $items = !empty($res['ok']) ? arb_rows_from($res['data'], ['data', 'services', 'items', 'result']) : [];
            $idKeys = ['id', 'service'];
            $priceKeys = ['price', 'rate'];
        } elseif ($source === 'topup') {
            $id = $extId;
            $res = arb_get('/api/v1/products');
            $items = !empty($res['ok']) ? arb_rows_from($res['data'], ['data', 'products', 'items', 'result']) : [];
            if (!$items) {
                $res = arb_get('/api/v1/topup/products');
                $items = !empty($res['ok']) ? arb_rows_from($res['data'], ['data', 'products', 'items', 'result']) : [];
            }
            $idKeys = ['sku', 'id'];
            $priceKeys = ['price', 'price_seller'];
        } else {
            return ['ok' => false, 'unverified' => true];
        }

        if (!$items || $id === '0') return ['ok' => false, 'unverified' => true];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $match = false;
            foreach ($idKeys as $key) if ((string)($item[$key] ?? '') === $id) { $match = true; break; }
            if (!$match) continue;
            foreach ($priceKeys as $key) {
                if (isset($item[$key]) && is_numeric($item[$key])) return arb_price_guard_decision($source, $item[$key], $qty, $amountPay);
            }
            return ['ok' => false, 'unverified' => true];
        }
        return ['ok' => false, 'unverified' => true];
    }
}

// ============================================================
// PESANAN KE SUPPLIER
// ============================================================
if (!function_exists('arb_place_order')) {
    /**
     * Kirim pesanan ke Arbakti sesuai sumber produk transaksi.
     * $trx: baris transactions (butuh arb_source, arb_ext_id, arb_variant, arb_target, qty, trx_local).
     *
     * PRICE GUARD: Validasi harga modal real-time sebelum order untuk prevent rugi.
     */
    function arb_place_order(array $trx) {
        $source = (string)($trx['arb_source'] ?? '');
        $ref = (string)($trx['trx_local'] ?? '');
        $qty = max(1, (int)($trx['qty'] ?? 1));
        $target = (string)($trx['arb_target'] ?? ($trx['target_wa'] ?? ''));
        $amountPay = (int)($trx['amount_pay'] ?? 0);

        if ($source === '' || $ref === '') {
            return ['ok' => false, 'error' => 'Transaksi belum dipetakan ke produk Arbakti.', 'ref' => '', 'data' => null];
        }

        // ============================================================
        if (($trx['supplier_status'] ?? '') === 'PRICE_GUARD' || ($trx['status'] ?? '') === 'GUARD_HOLD') {
            return ['ok' => false, 'error' => 'PRICE GUARD: Pesanan sudah ditahan dan tidak boleh dikirim ulang.', 'ref' => '', 'data' => null, 'price_guard' => true];
        }

        // PRICE GUARD wajib dijalankan setiap kali sebelum create order.
        // inv_order tidak boleh menjadi jalan pintas karena retry dapat memakai data modal terbaru.
        $priceCheck = arb_check_price_before_order($trx);
        if (!$priceCheck['ok']) {
            // Modal lebih besar dari bayar = RUGI
            $modalCost = (int)($priceCheck['modal_cost'] ?? 0);
            $diff = (int)($priceCheck['diff'] ?? 0);
            $errMsg = !empty($priceCheck['unverified'])
                ? 'PRICE GUARD: Pesanan dibatalkan karena harga modal terkini tidak dapat diverifikasi.'
                : "PRICE GUARD: Pesanan dibatalkan. Modal terkini Rp " . number_format($modalCost, 0, ',', '.')
                    . " melebihi pembayaran Rp " . number_format($amountPay, 0, ',', '.')
                    . ". Selisih Rp " . number_format($diff, 0, ',', '.') . ".";

            // Log ke system
            if (function_exists('ark_log_system')) {
                ark_log_system('Arbakti Price Guard', $errMsg, [
                    'provider' => 'Arbakti',
                    'event' => 'price_guard.blocked',
                    'trx' => $ref,
                    'source' => $source,
                    'service_id' => (string)($trx['arb_ext_id'] ?? ''),
                    'qty' => $qty,
                    'amount_pay' => $amountPay,
                    'modal_cost' => $modalCost,
                    'diff' => $diff,
                    'unverified' => !empty($priceCheck['unverified']),
                ]);
            }

            return ['ok' => false, 'error' => $errMsg, 'ref' => '', 'data' => null, 'price_guard' => true,
                'modal_cost' => $modalCost, 'amount_pay' => $amountPay, 'diff' => $diff];
        }

        // ============================================================
        // Lanjut order ke Arbakti
        // ============================================================
        if ($source === 'topup') {
            $r = arb_post('/api/v1/transaction', [
                'sku' => (string)$trx['arb_ext_id'],
                'target' => $target,
                'ref_id' => $ref,
            ]);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null, 'raw' => (string)($r['raw'] ?? '')];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            $sRef = (string)($data['ref_id'] ?? ($data['order_id'] ?? ($data['id'] ?? $ref)));
            return ['ok' => true, 'error' => '', 'ref' => $sRef, 'data' => $data];
        }

        if ($source === 'sosmed') {
            $meta = json_decode((string)($trx['arb_variant'] ?? ''), true);
            $serviceId = (int)($meta['service'] ?? 0);
            if ($serviceId <= 0) $serviceId = (int)($trx['arb_ext_id'] ?? 0);
            if ($serviceId <= 0) {
                return ['ok' => false, 'error' => 'Service ID sosmed tidak valid.', 'ref' => '', 'data' => null, 'raw' => ''];
            }
            $body = [
                'service' => $serviceId,
                'target' => $target,
                'quantity' => $qty,
                'ref_id' => $ref,
            ];
            // Layanan custom_comments memakai nama field additional, satu komentar per baris.
            // Daftar komentar dari form disimpan di arb_note.
            $additional = (string)($meta['additional'] ?? ($meta['comments'] ?? ($trx['arb_note'] ?? '')));
            if (trim($additional) !== '') $body['additional'] = $additional;
            $r = arb_post('/api/v1/sosmed/order', $body);
            if (!$r['ok']) return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null, 'raw' => (string)($r['raw'] ?? '')];
            $data = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [];
            $sRef = (string)($data['ref_id'] ?? ($data['order_id'] ?? ($data['id'] ?? $ref)));
            return ['ok' => true, 'error' => '', 'ref' => $sRef, 'data' => $data];
        }

        return ['ok' => false, 'error' => 'Sumber produk tidak dikenal: ' . $source, 'ref' => '', 'data' => null];
    }
}

if (!function_exists('arb_order_items_text')) {
    function arb_order_items_text(array $data) {
        $items = $data['items'] ?? [];
        if (!is_array($items)) $items = [$items];
        $lines = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item !== '') $lines[] = $item;
        }
        return implode("\n", $lines);
    }
}
