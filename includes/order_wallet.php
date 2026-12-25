<?php
/**
 * Pembayaran order web memakai Saldo Deposit reseller.
 *
 * Debit dan refund memakai fungsi atomik wallet yang sudah ada. Modul ini
 * hanya mengatur alur checkout, idempotensi token, dan pesan netral ArkPrem.
 */

if (!defined('ARK_ORDER_WALLET_LOADED')) define('ARK_ORDER_WALLET_LOADED', true);
require_once __DIR__ . '/wallet.php';

if (!function_exists('ark_order_csrf_token')) {
    function ark_order_csrf_token(): string {
        if (empty($_SESSION['ark_order_csrf']) || !is_string($_SESSION['ark_order_csrf']) || strlen($_SESSION['ark_order_csrf']) < 32) {
            $_SESSION['ark_order_csrf'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['ark_order_csrf'];
    }
}

if (!function_exists('ark_order_csrf_valid')) {
    function ark_order_csrf_valid($token): bool {
        $expected = (string)($_SESSION['ark_order_csrf'] ?? '');
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}

if (!function_exists('ark_checkout_token')) {
    function ark_checkout_token(): string {
        return bin2hex(random_bytes(32));
    }
}

if (!function_exists('ark_checkout_token_valid')) {
    function ark_checkout_token_valid($token): bool {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }
}

if (!function_exists('ark_order_column_ready')) {
    function ark_order_column_ready($conn, string $column): bool {
        if (!in_array($column, ['order_source', 'payment_method', 'checkout_token'], true)) return false;
        $q = @mysqli_query($conn, "SHOW COLUMNS FROM transactions LIKE '$column'");
        if (!$q) return false;
        return (bool)mysqli_fetch_assoc($q);
    }
}

if (!function_exists('ark_order_meta_columns_ready')) {
    function ark_order_meta_columns_ready($conn): bool {
        return ark_order_column_ready($conn, 'order_source') && ark_order_column_ready($conn, 'payment_method');
    }
}

if (!function_exists('ark_order_wallet_columns_ready')) {
    function ark_order_wallet_columns_ready($conn): bool {
        if (!ark_order_meta_columns_ready($conn) || !ark_order_column_ready($conn, 'checkout_token')) return false;
        $q = @mysqli_query($conn, "SHOW INDEX FROM transactions WHERE Key_name='uniq_checkout_token'");
        if (!$q) return false;
        $row = mysqli_fetch_assoc($q);
        return $row && (int)($row['Non_unique'] ?? 1) === 0;
    }
}

if (!function_exists('ark_order_wallet_ready')) {
    function ark_order_wallet_ready($conn): bool {
        if (!$conn || !function_exists('ark_wallet_schema_ready') || !ark_wallet_schema_ready($conn)) return false;
        return ark_order_wallet_columns_ready($conn);
    }
}

if (!function_exists('ark_order_wallet_balance')) {
    function ark_order_wallet_balance($conn, int $resellerId): ?float {
        if ($resellerId < 1 || !function_exists('ark_wallet_query_one')) return null;
        try {
            $row = ark_wallet_query_one($conn, 'SELECT balance FROM resellers WHERE id=? LIMIT 1', 'i', [$resellerId]);
            return $row ? (float)$row['balance'] : null;
        } catch (Throwable $e) {
            error_log('ark_order_wallet_balance: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('ark_order_fetch')) {
    function ark_order_fetch($conn, string $ref): ?array {
        if ($ref === '') return null;
        $r = mysqli_real_escape_string($conn, $ref);
        $q = @mysqli_query($conn, "SELECT * FROM transactions WHERE trx_local='$r' LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('ark_order_find_by_token')) {
    function ark_order_find_by_token($conn, string $token): ?array {
        if (!ark_checkout_token_valid($token) || !ark_order_column_ready($conn, 'checkout_token')) return null;
        $t = mysqli_real_escape_string($conn, $token);
        $q = @mysqli_query($conn, "SELECT * FROM transactions WHERE checkout_token='$t' LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('ark_order_token_owned')) {
    function ark_order_token_owned(array $row, int $resellerId): bool {
        return (int)($row['reseller_id'] ?? 0) === $resellerId;
    }
}

if (!function_exists('ark_order_append_meta_columns')) {
    /** Tambahkan kolom metadata web ke daftar kolom/nilai insert yang sudah ada. */
    function ark_order_append_meta_columns($conn, array &$cols, array &$vals, string $paymentMethod, string $checkoutToken = ''): void {
        if (!ark_order_meta_columns_ready($conn)) return;
        $cols[] = 'order_source';
        $vals[] = 'web';
        $cols[] = 'payment_method';
        $vals[] = $paymentMethod === 'wallet' ? 'wallet' : 'qris';
        if ($checkoutToken !== '' && ark_order_column_ready($conn, 'checkout_token')) {
            $cols[] = 'checkout_token';
            $vals[] = $checkoutToken;
        }
    }
}

if (!function_exists('ark_order_public_failed_message')) {
    function ark_order_public_failed_message(): string {
        return 'Pesanan tidak dapat diproses. Silakan hubungi admin ArkPrem.';
    }
}

if (!function_exists('ark_order_public_refund_message')) {
    function ark_order_public_refund_message(): string {
        return 'Pesanan tidak dapat diproses. Saldo sudah dikembalikan ke Saldo Deposit Anda. Silakan hubungi admin ArkPrem.';
    }
}

if (!function_exists('ark_order_product_sellable')) {
    /**
     * Arbakti memakai status=1 sebagai ketersediaan; kolom stock sengaja 0
     * (tidak dilacak) untuk katalog supplier. Sumber di luar topup/sosmed
     * selalu ditolak sehingga otp/nokos tidak bisa dipesan.
     */
    function ark_order_product_sellable(array $product, string $source): bool {
        if (!in_array($source, ['topup', 'sosmed'], true)) return false;
        if ((string)($product['source'] ?? '') !== $source) return false;
        if ((int)($product['status'] ?? 0) !== 1) return false;
        if (isset($product['stock']) && (int)$product['stock'] < 0) return false;
        return true;
    }
}

if (!function_exists('ark_order_product_price')) {
    function ark_order_product_price(array $product, string $source, int $qty = 1): int {
        $qty = max(1, $qty);
        if ($source === 'topup') {
            $price = (float)($product['price_reseller'] ?? 0);
            if ($price <= 0) $price = (float)($product['price_buyer'] ?? 0);
            return (int)$price;
        }
        if ($source === 'sosmed') {
            $per1000 = (float)($product['price_reseller'] ?? 0);
            if ($per1000 <= 0) $per1000 = (float)($product['price_buyer'] ?? 0);
            return (int)ceil($per1000 * $qty / 1000);
        }
        return 0;
    }
}

if (!function_exists('ark_order_fetch_product')) {
    function ark_order_fetch_product($conn, string $source, string $extId): ?array {
        if (!in_array($source, ['topup', 'sosmed'], true) || $extId === '') return null;
        $src = mysqli_real_escape_string($conn, $source);
        $ext = mysqli_real_escape_string($conn, $extId);
        $q = @mysqli_query($conn, "SELECT * FROM arbakti_products WHERE source='$src' AND ext_id='$ext' AND status=1 LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('ark_order_wallet_checkout')) {
    /**
     * Buat order wallet, debit atomik, lalu teruskan ke supplier.
     * Order WAITING hanya dianggap sah setelah debit; token unik mencegah
     * order/debit ganda saat submit paralel.
     */
    function ark_order_wallet_checkout($conn, array $fields, string $checkoutToken): array {
        $resellerId = (int)($fields['reseller_id'] ?? 0);
        $trx = (string)($fields['trx_local'] ?? '');
        $source = (string)($fields['arb_source'] ?? '');
        $qty = max(1, (int)($fields['qty'] ?? 1));
        if ($resellerId < 1 || $trx === '' || !ark_checkout_token_valid($checkoutToken)) {
            return ['ok' => false, 'no_order' => true, 'error' => ark_order_public_failed_message()];
        }
        if (!ark_order_wallet_ready($conn)) {
            return ['ok' => false, 'no_order' => true, 'error' => 'Saldo Deposit belum tersedia untuk pembayaran order.'];
        }

        $existing = ark_order_find_by_token($conn, $checkoutToken);
        if ($existing) {
            if (!ark_order_token_owned($existing, $resellerId)) {
                return ['ok' => false, 'no_order' => true, 'error' => 'Sesi checkout tidak valid. Muat ulang halaman lalu coba lagi.'];
            }
            return ['ok' => true, 'existing' => true, 'trx' => (string)$existing['trx_local'], 'redirect' => 'pay.php?trx=' . urlencode((string)$existing['trx_local'])];
        }

        // Validasi ulang produk, status, dan harga reseller langsung dari DB.
        // Nominal dari halaman/POST tidak pernah dipakai sebagai sumber harga.
        $product = ark_order_fetch_product($conn, $source, (string)($fields['arb_ext_id'] ?? ''));
        if (!$product || !ark_order_product_sellable($product, $source)) {
            return ['ok' => false, 'no_order' => true, 'error' => 'Produk tidak ditemukan atau sedang tidak dijual.'];
        }
        $amount = ark_order_product_price($product, $source, $qty);
        if ($amount <= 0) {
            return ['ok' => false, 'no_order' => true, 'error' => 'Harga produk belum diatur admin.'];
        }

        $balance = ark_order_wallet_balance($conn, $resellerId);
        if ($balance === null) {
            return ['ok' => false, 'no_order' => true, 'error' => 'Saldo Deposit belum dapat dibaca. Silakan coba beberapa saat lagi.'];
        }
        if ($balance + 0.0001 < $amount) {
            return ['ok' => false, 'no_order' => true, 'status' => 'insufficient_balance', 'error' => 'Saldo Deposit tidak mencukupi untuk pesanan ini.'];
        }

        $raw = [
            'trx_local' => $trx,
            'service_id' => '0',
            'qty' => (string)$qty,
            'target_wa' => mb_substr((string)($fields['target_wa'] ?? ''), 0, 25),
            'amount_pay' => rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.'),
            'status' => 'WAITING',
            'product_name' => mb_substr((string)($fields['product_name'] ?? 'Produk digital'), 0, 190),
            'role_type' => 'reseller',
            'order_kind' => 'automatic',
            'reseller_id' => (string)$resellerId,
            'arb_source' => (string)($fields['arb_source'] ?? ''),
            'arb_ext_id' => (string)($fields['arb_ext_id'] ?? ''),
            'arb_variant' => (string)($fields['arb_variant'] ?? ''),
            'arb_target' => (string)($fields['arb_target'] ?? ''),
            'arb_note' => isset($fields['arb_note']) && $fields['arb_note'] !== null ? (string)$fields['arb_note'] : null,
            'supplier_status' => 'WALLET_PENDING',
            'order_source' => 'web',
            'payment_method' => 'wallet',
            'checkout_token' => $checkoutToken,
        ];
        $cols = [];
        $vals = [];
        foreach ($raw as $col => $value) {
            $cols[] = $col;
            $vals[] = $value === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, $value) . "'";
        }
        $inserted = false;
        try {
            $inserted = (bool)mysqli_query($conn, "INSERT INTO transactions (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")");
        } catch (Throwable $e) {
            $inserted = false;
        }
        if (!$inserted) {
            // Submit paralel dengan token yang sama: arahkan ke order yang sudah ada.
            $existing = ark_order_find_by_token($conn, $checkoutToken);
            if ($existing && ark_order_token_owned($existing, $resellerId)) {
                return ['ok' => true, 'existing' => true, 'trx' => (string)$existing['trx_local'], 'redirect' => 'pay.php?trx=' . urlencode((string)$existing['trx_local'])];
            }
            return ['ok' => false, 'no_order' => true, 'error' => 'Pesanan gagal dibuat. Silakan coba lagi.'];
        }

        $debit = ark_wallet_debit_atomic(
            $conn,
            $resellerId,
            $amount,
            'order_debit',
            'order',
            $trx,
            'Pembayaran pesanan ' . $trx,
            'reseller',
            (string)$resellerId
        );
        if (empty($debit['ok'])) {
            $short = (string)($debit['status'] ?? '') === 'insufficient_balance';
            $error = $short
                ? 'Saldo Deposit tidak mencukupi untuk pesanan ini.'
                : 'Pembayaran Saldo Deposit gagal diproses. Silakan coba lagi.';
            $escErr = mysqli_real_escape_string($conn, $error);
            $escTrx = mysqli_real_escape_string($conn, $trx);
            @mysqli_query($conn, "UPDATE transactions SET status='FAILED', supplier_status='WALLET_FAILED', account_data='$escErr' WHERE trx_local='$escTrx' LIMIT 1");
            return ['ok' => false, 'created' => true, 'trx' => $trx, 'error' => $error, 'status' => $short ? 'insufficient_balance' : 'failed', 'redirect' => 'pay.php?trx=' . urlencode($trx)];
        }

        $escTrx = mysqli_real_escape_string($conn, $trx);
        $advanced = @mysqli_query($conn, "UPDATE transactions SET status='PROCESSING', supplier_status='PAID', paid_at=IFNULL(paid_at,NOW()) WHERE trx_local='$escTrx' AND status='WAITING' LIMIT 1");
        $after = ark_order_fetch($conn, $trx);
        if (!$advanced || !$after || !in_array((string)($after['status'] ?? ''), ['PROCESSING', 'PAID', 'COMPLETED'], true)) {
            ark_order_wallet_refund($conn, $trx, 'gagal memulai proses');
            $msg = ark_order_public_refund_message();
            return ['ok' => false, 'created' => true, 'trx' => $trx, 'error' => $msg, 'status' => 'refunded', 'redirect' => 'pay.php?trx=' . urlencode($trx)];
        }

        if ((string)($after['status'] ?? '') !== 'COMPLETED') {
            try {
                $fulfil = function_exists('arb_fulfil') ? arb_fulfil($after) : ['ok' => false, 'note' => 'Layanan belum siap.'];
            } catch (Throwable $e) {
                error_log('ark_order_wallet_checkout fulfil: ' . $e->getMessage());
                $fulfil = ['ok' => false, 'note' => 'proses supplier belum selesai'];
            }
        } else {
            $fulfil = ['ok' => true, 'note' => 'sudah selesai'];
        }
        return ['ok' => true, 'trx' => $trx, 'redirect' => 'pay.php?trx=' . urlencode($trx), 'fulfil' => $fulfil];
    }
}

if (!function_exists('ark_order_wallet_refund')) {
    /**
     * Refund idempoten untuk order yang dibayar wallet. Mengembalikan nominal
     * yang benar-benar didebit, bukan nominal dari POST. Aman dipanggil dari
     * webhook, polling cron, maupun retry.
     */
    function ark_order_wallet_refund($conn, $trxOrRef, string $reason = ''): array {
        $trx = is_array($trxOrRef) ? $trxOrRef : ark_order_fetch($conn, (string)$trxOrRef);
        if (!$trx || empty($trx['trx_local'])) return ['ok' => false, 'status' => 'order_not_found', 'refunded' => false];
        $ref = (string)$trx['trx_local'];
        $fresh = ark_order_fetch($conn, $ref);
        if ($fresh) $trx = $fresh;
        if ((string)($trx['payment_method'] ?? '') !== 'wallet') return ['ok' => true, 'status' => 'not_wallet', 'refunded' => false];
        if (strtoupper((string)($trx['status'] ?? '')) === 'COMPLETED') return ['ok' => true, 'status' => 'completed_no_refund', 'refunded' => false];

        $resellerId = (int)($trx['reseller_id'] ?? 0);
        if ($resellerId < 1) return ['ok' => false, 'status' => 'invalid_order', 'refunded' => false];
        $debit = ark_wallet_query_one(
            $conn,
            "SELECT amount FROM wallet_mutations WHERE reseller_id=? AND type='order_debit' AND ref_type='order' AND ref_id=? LIMIT 1",
            'is',
            [$resellerId, $ref]
        );
        if (!$debit) return ['ok' => true, 'status' => 'no_debit', 'refunded' => false];
        $amount = (float)$debit['amount'];
        if ($amount <= 0) return ['ok' => false, 'status' => 'invalid_amount', 'refunded' => false];

        $credit = ark_wallet_credit_atomic(
            $conn,
            $resellerId,
            $amount,
            'refund',
            'order_refund',
            $ref,
            'Pengembalian saldo pesanan ' . $ref,
            'system',
            'order_refund'
        );
        if (empty($credit['ok'])) {
            $escRef = mysqli_real_escape_string($conn, $ref);
            try {
                @mysqli_query($conn, "UPDATE transactions SET supplier_status='REFUND_FAILED' WHERE trx_local='$escRef' AND status='FAILED' LIMIT 1");
            } catch (Throwable $e) {}
            error_log('ark_order_wallet_refund failed: ' . $ref);
            return ['ok' => false, 'status' => 'refund_failed', 'refunded' => false];
        }

        $public = ark_order_public_refund_message();
        $meta = ['type' => (string)($trx['arb_source'] ?? ''), 'error' => $public, 'refunded' => true];
        $metaLine = 'ARB_META:' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $accountData = $metaLine . "\n" . $public;
        $escAcc = mysqli_real_escape_string($conn, $accountData);
        $escRef = mysqli_real_escape_string($conn, $ref);
        @mysqli_query($conn, "UPDATE transactions SET status='FAILED', supplier_status='REFUNDED', account_data='$escAcc' WHERE trx_local='$escRef' AND status <> 'COMPLETED' LIMIT 1");
        $already = (($credit['status'] ?? '') === 'already_processed');
        return ['ok' => true, 'status' => $already ? 'already_refunded' : 'refunded', 'refunded' => true, 'amount' => $amount];
    }
}
