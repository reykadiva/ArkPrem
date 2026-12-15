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
        $allowed = ['WAITING', 'PAID', 'PROCESSING', 'COMPLETED', 'FAILED'];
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
if (!function_exists('arb_check_price_before_order')) {
    /**
     * Cek harga modal real-time dari API Arbakti sebelum order.
     * Return ['ok' => false, 'modal_cost' => X] jika modal > bayar (RUGI)
     */
    function arb_check_price_before_order(array $trx) {
        global $conn;

        $source = (string)($trx['arb_source'] ?? '');
        $qty = max(1, (int)($trx['qty'] ?? 1));
        $amountPay = (int)($trx['amount_pay'] ?? 0);
        $extId = (string)($trx['arb_ext_id'] ?? '');

        if ($source === '' || $extId === '' || $amountPay <= 0) {
            return ['ok' => true]; // Skip validasi kalau data tidak lengkap
        }

        // Ambil harga modal dari database (sudah disync dari API)
        $modalPrice = 0;

        if ($source === 'topup') {
            // Topup: harga flat per SKU
            $extIdEsc = mysqli_real_escape_string($conn, $extId);
            $q = mysqli_query($conn, "SELECT modal FROM arbakti_products WHERE external_id='$extIdEsc' AND source='topup' LIMIT 1");
            if ($q && $row = mysqli_fetch_assoc($q)) {
                $modalPrice = (int)($row['modal'] ?? 0);
            }
            $modalCost = $modalPrice * $qty;

        } elseif ($source === 'sosmed') {
            // Sosmed: harga per 1000 unit
            $meta = json_decode((string)($trx['arb_variant'] ?? ''), true);
            $serviceId = (int)($meta['service'] ?? 0);
            if ($serviceId <= 0) $serviceId = (int)$extId;

            $q = mysqli_query($conn, "SELECT modal FROM arbakti_products WHERE external_id='$serviceId' AND source='sosmed' LIMIT 1");
            if ($q && $row = mysqli_fetch_assoc($q)) {
                $modalPrice = (float)($row['modal'] ?? 0); // per 1000 unit
            }

            // Hitung modal aktual berdasarkan qty
            $modalCost = (int)ceil(($modalPrice * $qty) / 1000);

        } else {
            return ['ok' => true]; // Source tidak dikenal, skip
        }

        // Validasi: modal harus <= bayar
        if ($modalCost > $amountPay) {
            return [
                'ok' => false,
                'modal_cost' => $modalCost,
                'amount_pay' => $amountPay,
                'diff' => $modalCost - $amountPay,
            ];
        }

        return ['ok' => true, 'modal_cost' => $modalCost];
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
        // PRICE GUARD: Cek harga modal aktual sebelum order
        // ============================================================
        $priceCheck = arb_check_price_before_order($trx);
        if (!$priceCheck['ok']) {
            // Modal lebih besar dari bayar = RUGI
            $modalCost = (int)$priceCheck['modal_cost'];
            $diff = $modalCost - $amountPay;
            $errMsg = "PRICE GUARD: Order dibatalkan. Modal supplier Rp " . number_format($modalCost, 0, ',', '.')
                    . " lebih besar dari bayar Rp " . number_format($amountPay, 0, ',', '.')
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
                ]);
            }

            return ['ok' => false, 'error' => $errMsg, 'ref' => '', 'data' => null, 'price_guard' => true];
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
