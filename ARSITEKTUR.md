# Arsitektur Berkas ArkPrem

Dua supplier dipisah rapi supaya tidak tercampur. Halaman publik tetap di akar folder, logika supplier masuk ke `includes/`.

## Peta folder

| Lokasi | Isi |
| --- | --- |
| `config.php` | Koneksi database, sesi, setting, konstanta. Tidak diunggah otomatis, disunting manual di server |
| `core.php` | Fungsi bersama toko: setting, peran buyer/reseller, helper format, keamanan |
| `includes/premku/client.php` | Klien API premku (akun premium) |
| `includes/arbakti/core.php` | Konfigurasi, log, migrasi tabel, HTTP, signature webhook |
| `includes/arbakti/pay.php` | Saldo, tagihan QRIS/VA, channel, penarikan saldo |
| `includes/arbakti/catalog.php` | Sinkron katalog, blokir merek, harga jual |
| `includes/arbakti/order.php` | Transaksi lokal, pesanan ke supplier |
| `includes/arbakti/otp.php` | Nomor kosong: layanan, negara, operator, sinkron |
| `includes/arbakti/sosmed.php` | Sosmed booster: layanan, sinkron |
| `includes/arbakti/idgame.php` | Validasi ID game (cakupan `idgame`) |
| `includes/arbakti/webhook.php` | Pemroses event webhook per jenis pesanan |
| `includes/arbakti/init.php` | Pemuat semua modul Arbakti, dipakai halaman lewat satu `require` |
| `includes/layout.php` | Kepala, header, dan kaki halaman publik |

## Halaman publik

| Berkas | Supplier | Fungsi |
| --- | --- | --- |
| `index.php` | keduanya | Beranda dan daftar layanan |
| `appspremium.php`, `buy.php`, `pricelist.php` | premku | Katalog dan pembelian akun premium |
| `topup.php`, `topup-order.php` | Arbakti | Top up game |
| `nomor-kosong.php`, `nomor-kosong-order.php` | Arbakti | Sewa nomor untuk OTP |
| `sosmed.php`, `sosmed-order.php` | Arbakti | Suntik sosmed |
| `pay.php`, `pay-arbakti.php` | Arbakti | Invoice QRIS/VA dan polling status |
| `webhook.php` | Arbakti | Endpoint webhook publik |

## Halaman admin

| Berkas | Fungsi |
| --- | --- |
| `admin.php` | Command Center: pesanan, reseller, produk, kupon, setting |
| `admin_arbakti.php` | Panel Arbakti: kunci, uji koneksi, sinkron, blokir merek, tarik saldo, riwayat |

## Pekerja terjadwal

| Berkas | Jadwal | Fungsi |
| --- | --- | --- |
| `cron_arbakti.php` | tiap 5 menit | Cek tagihan tertunda, status supplier, sinkron katalog bila lewat 6 jam |
| `cron_depo.php`, `cron_ord.php` | sesuai kebutuhan | Pekerja lama premku |

## Aturan pemisahan

- Kode premku tidak pernah memanggil fungsi `arb_*`, dan sebaliknya.
- Halaman publik memilih satu supplier per halaman, tidak mencampur dua klien di satu alur.
- Rahasia (kunci API, signing secret) hanya di tabel `settings`, tidak di berkas repo.
- `config.php` dikecualikan dari deploy FTP karena isinya kredensial server.
