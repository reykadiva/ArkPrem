# Audit Lengkap Sistem Penetapan Harga Arbakti - ArkPrem
**Tanggal:** 15 Desember 2026
**Commit:** 9e63eaf

## 🔴 ANOMALI FATAL DITEMUKAN

### Laporan Awal
- **TikTok Followers Max 10K** (modal Rp 60.201) → dijual Rp 51.534 (ratio 0.856 = **14,4% di bawah modal**)
- **TikTok Followers Max 13K** (modal Rp 75.252) → dijual Rp 64.418 (ratio 0.856 = **14,4% di bawah modal**)
- **TikTok Followers Max 20K** service 44578 (modal Rp 108.370) → stuck di Rp 32.468 (harga lama)

## 🔍 ROOT CAUSE ANALYSIS

### 1. Rumus Markup Normal
File: `core.php` line 325-330 `ark_arbakti_prices()`
```php
$rate = ((float)$markup) / 100;
return $base * (1 + $rate);
```
- Default markup sosmed reseller: **12%**
- Rumus: `modal * 1.12` = harga NAIK 12%
- **Kesimpulan: Rumus markup BENAR, bukan sumber anomali 0.856x**

### 2. Sumber Anomali: Manual Override Salah
File: `catalog.php` line 184-192
```php
$over = ['reseller' => null, 'buyer' => null];
$ovq = mysqli_query($conn, "SELECT price_manual_reseller, price_manual_buyer ...");
if ($ovq && ($ovr = mysqli_fetch_assoc($ovq))) {
    $over['reseller'] = $ovr['price_manual_reseller'] !== null ? (float)$ovr['price_manual_reseller'] : null;
    $over['buyer'] = $ovr['price_manual_buyer'] !== null ? (float)$ovr['price_manual_buyer'] : null;
}
```
**Masalah:** Database memiliki nilai `price_manual_reseller` atau `price_manual_buyer` yang salah (kemungkinan diinput manual admin dengan kesalahan perhitungan), dan **tidak ada validasi bahwa harga jual harus >= modal**.

### 3. Bug Kritis: Price Guard Skip di Order Pertama
File: `order.php` line 201 (SEBELUM FIX)
```php
$skipPriceGuard = !empty($trx['paid_at']) || in_array($trx['status'] ?? '', ['PAID', 'PROCESSING'], true);
```

**Flow normal yang salah:**
1. Buyer order → status WAITING
2. Buyer bayar → webhook set status PAID, set `paid_at`, panggil `arb_fulfil()`
3. `arb_fulfil()` panggil `arb_place_order()` **PERTAMA KALI kirim ke supplier**
4. Saat step 3, status sudah PAID dan `paid_at` sudah ada
5. **BUG:** Line 201 skip validasi price guard → order rugi lolos ke supplier!

**Root cause:** Skip logic salah, harusnya skip hanya untuk RETRY (sudah pernah kirim), bukan untuk order pertama yang baru dibayar.

## ✅ PERBAIKAN IMPLEMENTASI

### Fix 1: Safeguard di `ark_arbakti_prices()` (core.php)
```php
// Safeguard: harga jual HARUS >= modal (tidak boleh rugi)
if ($resVal < $modal) $resVal = ceil($modal * 1.05); // minimal +5%
if ($buyVal < $modal) $buyVal = ceil($modal * 1.10); // minimal +10%
if ($buyVal < $resVal) $buyVal = ceil($resVal * 1.05); // buyer > reseller
```

### Fix 2: Double Safeguard di `arb_product_save()` (catalog.php)
```php
// Final safeguard: harga jual tidak boleh di bawah modal
if ($reseller < $modal) $reseller = ceil($modal * 1.05);
if ($buyer < $modal) $buyer = ceil($modal * 1.10);
if ($buyer < $reseller) $buyer = ceil($reseller * 1.05);
```

### Fix 3: Price Guard Logic Diperbaiki (order.php)
**SEBELUM:**
```php
$skipPriceGuard = !empty($trx['paid_at']) || in_array($trx['status'] ?? '', ['PAID', 'PROCESSING'], true);
```

**SESUDAH:**
```php
// Skip HANYA jika sudah pernah kirim ke supplier (inv_order ada)
// Kalau inv_order kosong = order baru pertama kali = HARUS dicek!
$skipPriceGuard = !empty($trx['inv_order']);
```

**Penjelasan:**
- `inv_order` diisi saat supplier merespons order pertama kali
- Jika `inv_order` kosong → order baru, HARUS cek price guard
- Jika `inv_order` ada → retry/recheck, skip price guard (harga sudah locked)

### Fix 4: Emergency Sync Script
File: `_sync_fix_pricing.php`
- Hapus semua `price_manual_reseller/buyer` yang < `price_modal`
- Recalculate semua harga dengan safeguard
- Sync fresh catalog dari Arbakti API
- Verifikasi tidak ada produk dengan harga < modal

## 📋 LANGKAH EKSEKUSI

### 1. Deploy Code Fixes ✅
```
Commit: 9e63eaf
Status: Deployed successfully
URL: https://arkprem.web.id
```

### 2. Jalankan Emergency Sync (NEXT STEP)
SSH ke server production, jalankan:
```bash
cd /home/arkpremw/public_html
php _sync_fix_pricing.php
```

Script akan:
1. Clear invalid manual overrides
2. Recalculate semua harga dengan safeguard
3. Sync katalog fresh dari Arbakti API
4. Report jumlah produk yang diperbaiki

### 3. Verifikasi Live (NEXT STEP)
1. Login sebagai reseller ke https://arkprem.web.id/sosmed.php
2. Cek harga TikTok Followers:
   - Max 10K (modal Rp 60.201) → harus > Rp 63.211 (1.05x)
   - Max 13K (modal Rp 75.252) → harus > Rp 79.015 (1.05x)
   - Max 20K service 44578 (modal Rp 108.370) → harus > Rp 113.789 (1.05x)

## 🎯 HASIL AKHIR

### Proteksi Terpasang
✅ **Triple safeguard** di 3 layer:
1. `ark_arbakti_prices()` - perhitungan harga
2. `arb_product_save()` - sebelum simpan ke DB
3. `arb_place_order()` - price guard sebelum kirim ke supplier

✅ **Price Guard aktif di order pertama:**
- Skip HANYA jika `inv_order` ada (retry)
- Order baru selalu dicek, bahkan jika sudah PAID

✅ **Emergency tools:**
- `_sync_fix_pricing.php` - fix semua harga di DB
- `_audit_pricing.php` - diagnostic tool

### File yang Diubah
1. `core.php` - safeguard di ark_arbakti_prices()
2. `includes/arbakti/catalog.php` - safeguard di arb_product_save()
3. `includes/arbakti/order.php` - fix Price Guard skip logic
4. `_sync_fix_pricing.php` - NEW emergency sync script
5. `_audit_pricing.php` - NEW diagnostic script

### Status Deploy
- Commit: 9e63eaf
- Push: ✅ Sukses
- GitHub Actions: ✅ Completed success
- Live site: ✅ HTTP 200

## ⚠️ ACTION REQUIRED
**Admin harus menjalankan `php _sync_fix_pricing.php` di server production untuk membersihkan data lama dan recalculate semua harga!**

Tanpa menjalankan script ini, harga lama yang salah masih ada di database meskipun kode safeguard sudah aktif untuk produk baru.
