<?php
/**
 * ====================================================================
 * ArkPrem - PAYMENT GATEWAY SHOPEEPAY MERCHANT
 * ====================================================================
 * Satu-satunya jalur pembayaran QRIS. Kredensial disimpan di tabel
 * settings (shopee_pg_key) dan bisa diubah dari panel admin.
 *
 * Endpoint (base https://arbakti.id):
 *   POST /api/v1/payment/shopee/create
 *   POST /api/v1/payment/shopee/status
 *   POST /api/v1/payment/shopee/cancel
 * Webhook: /webhook.php?source=shopee
 *   sign = md5(transactionId . status . apikey)
 * ====================================================================
 */

if (!defined('SHOPEE_LIB_LOADED')) {
    define('SHOPEE_LIB_LOADED', true);
}

if (!function_exists('shopee_key')) {
    function shopee_key() {
        return trim((string)ark_setting('shopee_pg_key', ''));
    }
}

if (!function_exists('shopee_base')) {
    function shopee_base() {
        $base = trim((string)ark_setting('shopee_pg_base', 'https://arbakti.id'));
        if ($base === '') $base = 'https://arbakti.id';
        return rtrim($base, '/');
    }
}

if (!function_exists('shopee_callback_url')) {
    function shopee_callback_url() {
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') $host = 'arkprem.web.id';
        $https = function_exists('ark_is_https') ? ark_is_https() : true;
        return ($https ? 'https' : 'http') . '://' . $host . '/webhook.php?source=shopee';
    }
}

if (!function_exists('shopee_request')) {
    /**
     * @return array{ok:bool,http:int,data:array,error:string,raw:string}
     */
    function shopee_request($path, array $payload) {
        $out = ['ok' => false, 'http' => 0, 'data' => [], 'error' => '', 'raw' => ''];
        $key = shopee_key();
        if ($key === '') {
            $out['error'] = 'API Key ShopeePay Merchant belum diisi di Pengaturan API.';
            return $out;
        }
        if (!function_exists('curl_init')) {
            $out['error'] = 'Ekstensi curl tidak tersedia di server.';
            return $out;
        }
        $payload['apikey'] = $key;

        $url = shopee_base() . '/' . ltrim((string)$path, '/');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: ArkPrem/1.0 (+https://arkprem.web.id)',
        ]);
        $raw = curl_exec($ch);
        $out['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);

        $out['raw'] = is_string($raw) ? $raw : '';
        $json = json_decode($out['raw'], true);
        if (is_array($json)) {
            $out['data'] = is_array($json['data'] ?? null) ? $json['data'] : $json;
        }

        if ($raw === false || $out['raw'] === '') {
            $out['error'] = $err !== '' ? 'Gagal menghubungi PG: ' . $err : 'Balasan kosong dari PG.';
            return $out;
        }

        if ($out['http'] >= 200 && $out['http'] < 300) {
            $out['ok'] = true;
            return $out;
        }

        $msg = '';
        if (is_array($json)) {
            foreach (['message', 'msg', 'error', 'description'] as $k) {
                if (isset($json[$k]) && is_scalar($json[$k]) && trim((string)$json[$k]) !== '') { $msg = trim((string)$json[$k]); break; }
                if (isset($json[$k]) && is_array($json[$k]) && !empty($json[$k]['message'])) { $msg = (string)$json[$k]['message']; break; }
            }
        }
        $hint = [
            400 => 'Sesi ShopeePay Merchant habis. Login ulang lewat OTP di dashboard Arbakti.',
            401 => 'API Key atau IP server ditolak PG.',
            402 => 'Saldo fee QRIS di Arbakti tidak cukup. Top up dulu di dashboard Arbakti.',
            403 => 'Akses PG ditolak. Periksa API Key dan whitelist IP.',
        ][$out['http']] ?? '';
        $out['error'] = $hint !== '' ? $hint . ($msg !== '' ? ' (' . $msg . ')' : '') : ($msg !== '' ? $msg : 'PG menolak permintaan (HTTP ' . $out['http'] . ').');
        error_log('shopee ' . $path . ' HTTP ' . $out['http'] . ' ' . $out['error']);
        return $out;
    }
}

if (!function_exists('shopee_status_norm')) {
    function shopee_status_norm($value) {
        $s = strtolower(trim((string)$value));
        if (in_array($s, ['paid', 'success', 'succeeded', 'settled', 'completed'], true)) return 'paid';
        if (in_array($s, ['expired', 'expire', 'timeout'], true)) return 'expired';
        if (in_array($s, ['cancelled', 'canceled', 'cancel', 'failed', 'refunded'], true)) return 'cancelled';
        return 'pending';
    }
}

if (!function_exists('shopee_table_ready')) {
    function shopee_table_ready() {
        static $ready = null;
        if ($ready !== null) return $ready;
        global $conn;
        $ready = false;
        try {
            $q = mysqli_query($conn, "SHOW TABLES LIKE 'shopee_invoices'");
            $ready = $q && mysqli_num_rows($q) > 0;
        } catch (Throwable $e) {
            $ready = false;
        }
        return $ready;
    }
}

if (!function_exists('shopee_invoice_save')) {
    function shopee_invoice_save($trx, array $row, array $raw = []) {
        global $conn;
        if (!$conn || !shopee_table_ready()) return false;
        $e = static function ($v) use ($conn) { return mysqli_real_escape_string($conn, (string)$v); };
        $trx = $e($trx);
        $tid = $e($row['transaction_id'] ?? '');
        $status = $e(shopee_status_norm($row['status'] ?? 'pending'));
        $desc = $e(mb_substr((string)($row['description'] ?? ''), 0, 200));
        $base = (int)($row['base_amount'] ?? 0);
        $amount = (int)($row['amount'] ?? 0);
        $fee = (int)($row['fee'] ?? 0);
        $qr = $e($row['qr_string'] ?? '');
        $rawExp = trim((string)($row['expired_at'] ?? ''));
        $expTs = $rawExp !== '' ? strtotime($rawExp) : false;
        $exp = $expTs !== false ? date('Y-m-d H:i:s', $expTs) : '';
        $call = $e($row['callback_url'] ?? '');
        $payload = $e(json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $sql = "INSERT INTO shopee_invoices
                (trx_local, transaction_id, description, base_amount, amount, fee, status, qr_string, expired_at, callback_url, raw_payload)
                VALUES ('$trx', '$tid', '$desc', $base, $amount, $fee, '$status', '$qr', " . ($exp !== '' ? "'$exp'" : 'NULL') . ", '$call', '$payload')
                ON DUPLICATE KEY UPDATE
                    transaction_id=VALUES(transaction_id), description=VALUES(description), base_amount=VALUES(base_amount),
                    amount=VALUES(amount), fee=VALUES(fee), status=VALUES(status), qr_string=VALUES(qr_string),
                    expired_at=VALUES(expired_at), callback_url=VALUES(callback_url), raw_payload=VALUES(raw_payload)";
        try {
            $ok = (bool)mysqli_query($conn, $sql);
        } catch (Throwable $ex) {
            error_log('shopee_invoice_save: ' . $ex->getMessage());
            return false;
        }
        if ($ok) {
            // Cermin ke transactions supaya kolom shopee_trx_id/qr_string terisi.
            try {
                $upd = "UPDATE transactions SET shopee_trx_id='$tid', qr_string='$qr', shopee_amount=$amount"
                     . ($exp !== '' ? ", shopee_expired_at='$exp'" : '')
                     . " WHERE trx_local='$trx' LIMIT 1";
                mysqli_query($conn, $upd);
            } catch (Throwable $ex) {
                // Kolom belum ada di server lama: abaikan, data utama tetap di shopee_invoices.
            }
        }
        return $ok;
    }
}

if (!function_exists('shopee_invoice_find')) {
    function shopee_invoice_find($trx) {
        global $conn;
        if (!$conn || !shopee_table_ready()) return null;
        $t = mysqli_real_escape_string($conn, (string)$trx);
        try {
            $q = mysqli_query($conn, "SELECT * FROM shopee_invoices WHERE trx_local='$t' LIMIT 1");
            return $q ? mysqli_fetch_assoc($q) : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('shopee_invoice_by_tid')) {
    function shopee_invoice_by_tid($transactionId) {
        global $conn;
        if (!$conn || !shopee_table_ready()) return null;
        $t = mysqli_real_escape_string($conn, (string)$transactionId);
        try {
            $q = mysqli_query($conn, "SELECT * FROM shopee_invoices WHERE transaction_id='$t' LIMIT 1");
            return $q ? mysqli_fetch_assoc($q) : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('shopee_invoice_update')) {
    function shopee_invoice_update($trx, array $fields) {
        global $conn;
        if (!$conn || !shopee_table_ready()) return false;
        $sets = [];
        foreach ($fields as $col => $val) {
            if (!preg_match('/^[a-z_]+$/', (string)$col)) continue;
            if ($val === null) { $sets[] = "`$col`=NULL"; continue; }
            $sets[] = "`$col`='" . mysqli_real_escape_string($conn, (string)$val) . "'";
        }
        if (empty($sets)) return false;
        $t = mysqli_real_escape_string($conn, (string)$trx);
        try {
            return (bool)mysqli_query($conn, "UPDATE shopee_invoices SET " . implode(', ', $sets) . " WHERE trx_local='$t' LIMIT 1");
        } catch (Throwable $e) {
            error_log('shopee_invoice_update: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('shopee_create_invoice')) {
    /**
     * Buat QRIS ShopeePay untuk satu transaksi lokal.
     * @return array{ok:bool,error:string,invoice:?array}
     */
    function shopee_create_invoice($trx, $amount, $description) {
        $amount = (int)round((float)$amount);
        if ($amount < 1) return ['ok' => false, 'error' => 'Nominal tagihan tidak valid.', 'invoice' => null];

        $desc = trim(preg_replace('/\s+/', ' ', (string)$description));
        if ($desc === '') $desc = (string)$trx;
        if (mb_strlen($desc) > 200) $desc = mb_substr($desc, 0, 200);

        $res = shopee_request('/api/v1/payment/shopee/create', [
            'amount' => $amount,
            'description' => $desc,
            'callbackUrl' => shopee_callback_url(),
        ]);
        if (!$res['ok']) {
            if (function_exists('ark_log_system')) {
                ark_log_system('Top Up/Sosmed - QRIS', $res['error'], [
                    'provider' => 'Arbakti',
                    'event' => 'shopee.create',
                    'product' => $desc,
                    'http' => (int)($res['http'] ?? 0),
                    'extra' => ['amount' => $amount, 'callback' => shopee_callback_url()],
                ]);
            }
            return ['ok' => false, 'error' => $res['error'], 'invoice' => null];
        }

        $d = $res['data'];
        $tid = (string)($d['transactionId'] ?? '');
        if ($tid === '') {
            return ['ok' => false, 'error' => 'PG tidak mengirim transactionId.', 'invoice' => null];
        }

        $row = [
            'transaction_id' => $tid,
            'description' => $desc,
            'base_amount' => (int)($d['baseAmount'] ?? $amount),
            'amount' => (int)($d['amount'] ?? $amount),
            'fee' => (int)($d['fee'] ?? 0),
            'status' => shopee_status_norm($d['status'] ?? 'pending'),
            'qr_string' => (string)($d['qr_string'] ?? ''),
            'expired_at' => (string)($d['expiredAt'] ?? ''),
            'callback_url' => shopee_callback_url(),
        ];
        if ($row['amount'] < 1) $row['amount'] = $amount;

        if (!shopee_invoice_save($trx, $row, $res['data'])) {
            if (function_exists('ark_log_system')) {
                ark_log_system('Top Up/Sosmed - QRIS', 'Gagal menyimpan invoice QRIS ke database lokal.', [
                    'provider' => 'Lokal',
                    'event' => 'shopee.save',
                    'product' => $desc,
                    'extra' => ['trx' => $trx, 'transaction_id' => $tid, 'expired_at' => (string)($d['expiredAt'] ?? '')],
                ]);
            }
            return ['ok' => false, 'error' => 'Gagal menyimpan invoice QRIS ke database.', 'invoice' => null];
        }
        return ['ok' => true, 'error' => '', 'invoice' => shopee_invoice_find($trx)];
    }
}

if (!function_exists('shopee_sync_status')) {
    /**
     * Cek status ke PG lalu simpan perubahan lokal. Tidak memenuhi order,
     * pemanggil yang memutuskan lewat shopee_mark_paid().
     * @return array{ok:bool,status:string,error:string,invoice:?array,changed:bool}
     */
    function shopee_sync_status($trx) {
        $inv = shopee_invoice_find($trx);
        if (!$inv) return ['ok' => false, 'status' => '', 'error' => 'Invoice QRIS tidak ditemukan.', 'invoice' => null, 'changed' => false];
        if ($inv['status'] === 'paid') return ['ok' => true, 'status' => 'paid', 'error' => '', 'invoice' => $inv, 'changed' => false];

        $res = shopee_request('/api/v1/payment/shopee/status', [
            'transactionId' => (string)$inv['transaction_id'],
        ]);
        if (!$res['ok']) {
            if (function_exists('ark_log_system')) {
                ark_log_system('Top Up/Sosmed - QRIS', $res['error'], [
                    'provider' => 'Arbakti',
                    'event' => 'shopee.status',
                    'product' => (string)($inv['description'] ?? ''),
                    'http' => (int)($res['http'] ?? 0),
                    'extra' => ['trx' => $trx],
                ]);
            }
            return ['ok' => false, 'status' => (string)$inv['status'], 'error' => $res['error'], 'invoice' => $inv, 'changed' => false];
        }

        $status = shopee_status_norm($res['data']['status'] ?? 'pending');
        $changed = $status !== $inv['status'];
        if ($changed) {
            $fields = ['status' => $status];
            if ($status === 'paid') $fields['paid_at'] = date('Y-m-d H:i:s');
            shopee_invoice_update($trx, $fields);
            $inv = shopee_invoice_find($trx);
        }
        return ['ok' => true, 'status' => $status, 'error' => '', 'invoice' => $inv, 'changed' => $changed];
    }
}

if (!function_exists('shopee_cancel')) {
    function shopee_cancel($trx) {
        $inv = shopee_invoice_find($trx);
        if (!$inv) return ['ok' => false, 'error' => 'Invoice QRIS tidak ditemukan.'];
        if ($inv['status'] === 'paid') return ['ok' => false, 'error' => 'Tagihan sudah dibayar, tidak bisa dibatalkan.'];

        $res = shopee_request('/api/v1/payment/shopee/cancel', [
            'transactionId' => (string)$inv['transaction_id'],
        ]);
        if (!$res['ok']) {
            if (function_exists('ark_log_system')) {
                ark_log_system('Top Up/Sosmed - QRIS', $res['error'], [
                    'provider' => 'Arbakti',
                    'event' => 'shopee.cancel',
                    'product' => (string)($inv['description'] ?? ''),
                    'http' => (int)($res['http'] ?? 0),
                    'extra' => ['trx' => $trx],
                ]);
            }
            return ['ok' => false, 'error' => $res['error']];
        }

        shopee_invoice_update($trx, ['status' => 'cancelled', 'cancelled_at' => date('Y-m-d H:i:s')]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('shopee_verify_sign')) {
    function shopee_verify_sign($transactionId, $status, $sign) {
        $key = shopee_key();
        if ($key === '') return false;
        $expected = md5($transactionId . $status . $key);
        return hash_equals($expected, strtolower(trim((string)$sign)));
    }
}

if (!function_exists('shopee_claim_paid')) {
    /**
     * Kunci idempoten: hanya satu pemanggil yang bisa mengubah status menjadi paid.
     */
    function shopee_claim_paid($trx) {
        global $conn;
        if (!$conn || !shopee_table_ready()) return false;
        $t = mysqli_real_escape_string($conn, (string)$trx);
        try {
            mysqli_query($conn, "UPDATE shopee_invoices SET status='paid', paid_at=IFNULL(paid_at, NOW())
                                 WHERE trx_local='$t' AND status<>'paid' LIMIT 1");
            return mysqli_affected_rows($conn) === 1;
        } catch (Throwable $e) {
            error_log('shopee_claim_paid: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('shopee_set_trx_status')) {
    function shopee_set_trx_status($trx, $status, $accountData = null, $supplierStatus = null) {
        global $conn;
        if (!$conn) return false;
        $allowed = ['WAITING', 'PAID', 'PROCESSING', 'COMPLETED', 'FAILED'];
        $status = strtoupper((string)$status);
        if (!in_array($status, $allowed, true)) return false;
        $t = mysqli_real_escape_string($conn, (string)$trx);
        $sets = ["status='" . mysqli_real_escape_string($conn, $status) . "'"];
        if ($accountData !== null) $sets[] = "account_data='" . mysqli_real_escape_string($conn, (string)$accountData) . "'";
        if ($supplierStatus !== null) $sets[] = "supplier_status='" . mysqli_real_escape_string($conn, mb_substr((string)$supplierStatus, 0, 32)) . "'";
        if ($status === 'PAID') $sets[] = 'paid_at=IFNULL(paid_at, NOW())';
        try {
            return (bool)mysqli_query($conn, "UPDATE transactions SET " . implode(', ', $sets) . " WHERE trx_local='$t' LIMIT 1");
        } catch (Throwable $e) {
            error_log('shopee_set_trx_status: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('shopee_fulfil')) {
    /**
     * Teruskan pesanan setelah pembayaran QRIS lunas, sesuai kategori.
     */
    function shopee_fulfil(array $trx) {
        $src = (string)($trx['arb_source'] ?? '');
        // Hanya transaksi Arbakti yang lewat QRIS ShopeePay. Akun Premium
        // memakai QR Premku dan diproses di pay.php.
        if ($src !== 'topup' && $src !== 'sosmed') {
            return ['ok' => false, 'note' => 'bukan transaksi Arbakti'];
        }
        if (!function_exists('arb_mark_paid')) {
            require_once __DIR__ . '/arbakti/init.php';
        }
        return arb_mark_paid((string)$trx['trx_local'], []);
    }
}

if (!function_exists('shopee_pay_invoice')) {
    /**
     * Dipakai webhook dan tombol cek status: idempoten, aman dipanggil berkali-kali.
     */
    function shopee_pay_invoice($trx, array $data = []) {
        global $conn;
        if (!$conn) return ['ok' => false, 'note' => 'database tidak siap'];
        $t = mysqli_real_escape_string($conn, (string)$trx);

        $claimed = shopee_claim_paid($trx);
        $q = mysqli_query($conn, "SELECT * FROM transactions WHERE trx_local='$t' LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        if (!$row) return ['ok' => false, 'note' => 'transaksi tidak ditemukan'];

        if (in_array((string)$row['status'], ['COMPLETED', 'PROCESSING'], true)) {
            return ['ok' => true, 'note' => 'sudah diproses'];
        }
        if (!$claimed) {
            $inv = shopee_invoice_find($trx);
            if ($inv && $inv['status'] === 'paid' && $row['status'] === 'PAID') {
                // Sudah pernah diklaim, lanjutkan pemenuhan yang mungkin terputus.
            } elseif ($inv && $inv['status'] !== 'paid') {
                return ['ok' => false, 'note' => 'status tagihan bukan paid'];
            }
        }

        if ((string)$row['status'] !== 'PAID') {
            shopee_set_trx_status($trx, 'PAID', null, 'PAID');
            $row['status'] = 'PAID';
        }
        return shopee_fulfil($row);
    }
}
