<?php
/**
 * Helper untuk tampilan UI pelanggan: pesan ramah tanpa bocor rahasia dapur.
 */

if (!function_exists('ark_customer_account_message')) {
    /**
     * Konversi account_data internal menjadi pesan customer-friendly.
     * Hapus semua pesan teknis: PRICE GUARD, modal cost, curl error, HTTP code, supplier internal status.
     */
    function ark_customer_account_message($status, $supplierStatus, $accountData, $arbSource = '') {
        $status = strtoupper(trim((string)$status));
        $supplierStatus = strtoupper(trim((string)$supplierStatus));
        $accountData = trim((string)$accountData);

        // Status selesai: tampilkan data akun real jika ada
        if ($status === 'COMPLETED') {
            if ($accountData === '') return 'Pesanan berhasil diproses. Terima kasih telah bertransaksi.';
            
            // Arbakti: ekstrak dari ARB_META atau tampilkan text langsung
            if ($arbSource !== '') {
                if (strpos($accountData, 'ARB_META:') === 0) {
                    $end = strpos($accountData, "\n");
                    $text = $end !== false ? trim(substr($accountData, $end + 1)) : '';
                    return $text !== '' ? $text : 'Pesanan berhasil diproses. Terima kasih telah bertransaksi.';
                }
                return $accountData;
            }
            
            // Premku: tampilkan data akun
            return $accountData;
        }

        // Status tertahan atau butuh manual handling (legacy GUARD_HOLD atau status aneh)
        if ($status === 'GUARD_HOLD' || $supplierStatus === 'PRICE_GUARD' || $supplierStatus === 'MANUAL') {
            return 'Pesanan sedang dalam peninjauan dan proses manual oleh tim admin. Mohon ditunggu.';
        }

        // Status failed
        if ($status === 'FAILED') {
            // Pesan refund saldo netral dari order wallet boleh ditampilkan apa adanya.
            if (strpos($accountData, 'Saldo sudah dikembalikan') !== false) {
                $refundText = $accountData;
                if (strpos($refundText, 'ARB_META:') === 0) {
                    $end = strpos($refundText, "\n");
                    $refundText = $end !== false ? trim(substr($refundText, $end + 1)) : '';
                }
                if ($refundText !== ''
                    && stripos($refundText, 'Arbakti') === false
                    && stripos($refundText, 'Premku') === false
                    && stripos($refundText, 'Service not found') === false
                    && stripos($refundText, 'PG') === false
                    && stripos($refundText, 'reference_id') === false
                    && stripos($refundText, 'modal') === false) {
                    return $refundText;
                }
            }
            // Jangan bocorkan pesan teknis: modal, harga, curl, HTTP code
            if (preg_match('/(PRICE GUARD|modal|pembayaran|selisih|curl|http|saldo|insufficient|balance)/i', $accountData)) {
                return 'Pesanan tidak dapat diproses. Silakan hubungi admin jika butuh bantuan.';
            }
            if ($accountData !== '' && !preg_match('/(error|gagal|fail|invalid|timeout)/i', $accountData)) {
                return $accountData; // Pesan supplier ramah
            }
            return 'Pesanan tidak dapat diproses. Silakan hubungi admin jika butuh bantuan.';
        }

        // Status paid atau processing
        if ($status === 'PAID' || $status === 'PROCESSING') {
            return 'Pembayaran diterima. Pesanan sedang dalam antrean proses otomatis.';
        }

        // Status waiting
        if ($status === 'WAITING') {
            return 'Menunggu pembayaran dikonfirmasi oleh sistem.';
        }

        // Default fallback
        return 'Pesanan sedang diproses.';
    }
}
