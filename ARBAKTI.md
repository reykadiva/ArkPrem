# Integrasi Arbakti

Arbakti dipakai sebagai supplier produk sekaligus payment gateway. Toko tetap mengatur tampilan, katalog, dan harga jual.

## Berkas

| Berkas | Fungsi |
| --- | --- |
| `arbakti.php` | Klien REST dua kunci, migrasi tabel, tagihan, saldo, sinkron katalog, pesanan supplier |
| `arbakti-webhook.php` | Pemroses event webhook per jenis pesanan |
| `webhook.php` | Endpoint publik, verifikasi HMAC, idempoten, balas 200 lalu proses |
| `admin_arbakti.php` | Panel admin: kunci, uji koneksi, sinkron, saldo, riwayat |
| `topup.php` | Katalog top up game, daftar paket, form ID tujuan |
| `topup-order.php` | Buat transaksi top up dan tagihan QRIS |
| `pay-arbakti.php` | Invoice QRIS/VA, countdown, polling status |
| `cron_arbakti.php` | Jaring pengaman webhook dan sinkron katalog |

Arbakti hanya mengisi tiga kategori: top up game, nomor kosong (OTP), dan sosmed booster. Akun premium tetap dari premku lewat `appspremium.php`.

## Kunci dan pengaturan

Semua kunci disimpan di tabel `settings`, bukan di berkas repo. Isi lewat `admin_arbakti.php`.

| Setting | Isi |
| --- | --- |
| `arbakti_enabled` | `1` untuk mengaktifkan |
| `arbakti_base` | `https://arbakti.id` |
| `arbakti_api_key` | kunci produk & order (header `x-apikey`) |
| `arbakti_pg_key` | kunci payment gateway (header `x-api-key`) |
| `arbakti_secret` | signing secret webhook |
| `arbakti_channel` | `QRIS`, `VIRTUAL_ACCOUNT`, `EWALLET`, `RETAIL_OUTLET` |
| `arbakti_bank` | kode bank/e-wallet bila kanal bukan QRIS |
| `arbakti_expiry_hours` | masa berlaku tagihan |
| `arbakti_markup` | markup harga buyer (persen) |
| `arbakti_markup_reseller` | markup harga reseller (persen) |
| `arbakti_timeout` | timeout request ke Arbakti |

## Langkah aktivasi di server

1. Buka `admin.php`, login, lalu masuk ke tombol **Arbakti**.
2. Isi base URL, kunci produk & order, kunci payment gateway, dan signing secret. Simpan.
3. Tekan **Uji koneksi**. Harus muncul nama akun, saldo PG, dan jumlah channel.
4. Salin URL webhook dari panel, tempel di halaman Webhook Setting Arbakti.
5. Tekan **Sinkron produk** untuk menarik katalog top up.
6. Pasang cron tiap 5 menit: `php /path/public_html/cron_arbakti.php`.

IP server hosting harus sudah masuk whitelist Arbakti, kalau tidak semua request dibalas 403.

## Alur transaksi

1. Pembeli memilih produk. Harga jual = harga modal supplier ditambah markup.
2. `topup-order.php` menyimpan transaksi lokal berstatus `WAITING` dan meminta tagihan ke payment gateway.
3. Halaman `pay.php?trx=...` menampilkan QRIS atau nomor VA beserta hitung mundur.
4. Pembeli membayar. Arbakti mengirim `payment.succeeded` ke `webhook.php`.
5. Webhook diverifikasi, transaksi jadi `PAID`, lalu pesanan dikirim ke supplier.
6. Status akhir masuk lewat `order.success`/`order.failed`, hasilnya tampil di invoice.

## Pemetaan event

| Event | Efek |
| --- | --- |
| `payment.succeeded` | Transaksi `PAID`, pesanan diteruskan ke supplier |
| `payment.expired`, `payment.failed` | Transaksi `WAITING` jadi `FAILED` |
| `payment.settled` | Dana cair dicatat di `arbakti_payments` |
| `order.success`, `order.failed` | Top up selesai atau gagal, SN disimpan |
| `otp.received`, `otp.completed`, `otp.canceled` | Kode OTP dan status sewa nomor |
| `sosmed.success`, `sosmed.partial`, `sosmed.failed` | Status suntik sosmed |
| `manual.success`, `manual.shipped`, `manual.failed` | Produk manual termasuk resi |
| `deposit.*`, `withdrawal.*`, `report.*` | Dicatat tanpa aksi lokal |

## Keamanan

- Signature: `sha256=` + HMAC SHA-256 dari `timestamp + "." + raw body`, dihitung dari body mentah.
- Timestamp lebih tua dari 5 menit ditolak, perbandingan memakai `hash_equals`.
- Setiap event disimpan di `arbakti_events` dengan sidik jari `sha1(event|ref|otp_code)`, kiriman ganda dibalas 200 tanpa diproses ulang.
- Tanpa signing secret, hanya payload top up lama yang masih diterima lewat `md5(ref_id + status + api_key)`.
- Kunci hanya dibaca dari database, tidak pernah ditulis ke repo atau log.

## Batasan saat ini

- Validasi ID game otomatis belum dipakai karena butuh cakupan `idgame` pada kunci.
- Penarikan saldo belum punya antarmuka, masih lewat dashboard Arbakti.
- Nomor kosong dan sosmed booster belum punya halaman toko, meski pesanan dan webhook-nya sudah siap di `arbakti.php`.
- Kunci Arbakti harus punya cakupan `topup`; kalau sinkron menghasilkan nol baris, panel menampilkan bentuk balasan API supaya cepat dilacak.
