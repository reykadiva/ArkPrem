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
// PESANAN KE SUPPLIER
// ============================================================
if (!function_exists('arb_place_order')) {
    /**
     * Kirim pesanan ke Arbakti sesuai sumber produk transaksi.
     * $trx: baris transactions (butuh arb_source, arb_ext_id, arb_variant, arb_target, qty, trx_local).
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
        // Lanjut order ke Arbakti
        // ============================================================
        if ($source === 'topup') {
            $r = arb_post('/api/v1/transaction', [
                'sku' => (string)$trx['arb_ext_id'],
                'target' => $target,
                'ref_id' => $ref,
            ]);
            if (!$r['ok']) {
                // Deteksi duplicate reference ID
                $errorLower = strtolower($r['error'] ?? '');
                if (strpos($errorLower, 'duplicate') !== false && strpos($errorLower, 'reference') !== false) {
                    arb_log('order', 'Duplicate reference detected, checking existing order', ['ref' => $ref, 'source' => 'topup']);

                    // Query existing order status dari Arbakti
                    $existing = arb_get('/api/v1/check-status', ['ref_id' => $ref]);

                    if (!empty($existing['ok'])) {
                        $existingData = is_array($existing['data']['data'] ?? null) ? $existing['data']['data'] : (is_array($existing['data']) ? $existing['data'] : null);
                        if (is_array($existingData)) {
                            $existingRef = (string)($existingData['ref_id'] ?? ($existingData['order_id'] ?? ($existingData['id'] ?? '')));
                            if ($existingRef === '') $existingRef = $ref;

                            arb_log('order', 'Found existing order after duplicate', [
                                'local_ref' => $ref,
                                'supplier_ref' => $existingRef,
                                'status' => ($existingData['status'] ?? 'unknown')
                            ]);

                            // Update inv_order ke transaksi lokal
                            arb_trx_set_inv($ref, $existingRef);

                            // Return sukses dengan data existing order
                            return ['ok' => true, 'error' => '', 'ref' => $existingRef, 'data' => $existingData];
                        }
                    }

                    arb_log('order', 'Duplicate detected but cannot retrieve existing order', [
                        'ref' => $ref,
                        'check_error' => ($existing['error'] ?? 'query failed'),
                        'check_status' => ($existing['status'] ?? 0)
                    ]);
                }

                // Fallback: return error seperti biasa
                return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null, 'raw' => (string)($r['raw'] ?? '')];
            }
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
            if (!$r['ok']) {
                // Deteksi duplicate reference ID
                $errorLower = strtolower($r['error'] ?? '');
                if (strpos($errorLower, 'duplicate') !== false && strpos($errorLower, 'reference') !== false) {
                    arb_log('order', 'Duplicate reference detected, checking existing order', ['ref' => $ref, 'source' => 'sosmed']);

                    // Query existing order status dari Arbakti (sosmed endpoint, fallback ke check-status)
                    $existing = arb_get('/api/v1/sosmed/status', ['ref_id' => $ref]);
                    if (empty($existing['ok']) && (int)($existing['status'] ?? 0) === 404) {
                        $existing = arb_get('/api/v1/check-status', ['ref_id' => $ref]);
                    }

                    if (!empty($existing['ok'])) {
                        $existingData = is_array($existing['data']['data'] ?? null) ? $existing['data']['data'] : (is_array($existing['data']) ? $existing['data'] : null);
                        if (is_array($existingData)) {
                            $existingRef = (string)($existingData['ref_id'] ?? ($existingData['order_id'] ?? ($existingData['id'] ?? '')));
                            if ($existingRef === '') $existingRef = $ref;

                            arb_log('order', 'Found existing order after duplicate', [
                                'local_ref' => $ref,
                                'supplier_ref' => $existingRef,
                                'status' => ($existingData['status'] ?? 'unknown')
                            ]);

                            // Update inv_order ke transaksi lokal
                            arb_trx_set_inv($ref, $existingRef);

                            // Return sukses dengan data existing order
                            return ['ok' => true, 'error' => '', 'ref' => $existingRef, 'data' => $existingData];
                        }
                    }

                    arb_log('order', 'Duplicate detected but cannot retrieve existing order', [
                        'ref' => $ref,
                        'check_error' => ($existing['error'] ?? 'query failed'),
                        'check_status' => ($existing['status'] ?? 0)
                    ]);
                }

                // Fallback: return error seperti biasa
                return ['ok' => false, 'error' => $r['error'], 'ref' => '', 'data' => null, 'raw' => (string)($r['raw'] ?? '')];
            }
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
