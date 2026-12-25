<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: pemuat modul
 * ====================================================================
 * Satu pintu untuk semua kebutuhan integrasi Arbakti:
 *   require __DIR__ . '/includes/arbakti/init.php';
 * ====================================================================
 */

require_once __DIR__ . '/core.php';      // konfigurasi, log, migrasi, HTTP, signature
require_once __DIR__ . '/sync.php';      // sinkron aman, rekonsiliasi, kuota, status
require_once __DIR__ . '/../../includes/shopee.php'; // QRIS ShopeePay Merchant
require_once __DIR__ . '/pay.php';       // saldo, tagihan, channel
require_once __DIR__ . '/catalog.php';   // katalog, blokir merek, harga jual (sinkron aktif ada di sync.php)
require_once __DIR__ . '/region.php';    // pengelompokan region dari nama produk
require_once __DIR__ . '/order.php';     // transaksi lokal, pesanan supplier
require_once __DIR__ . '/sosmed.php';    // sosmed booster
require_once __DIR__ . '/idgame.php';    // validasi ID game
require_once __DIR__ . '/webhook.php';   // pemroses event webhook
