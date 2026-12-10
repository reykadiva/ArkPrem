# Integrasi Arbakti

Arbakti dipakai sebagai supplier produk sekaligus payment gateway. Toko tetap mengatur tampilan, katalog, dan harga jual.

Cakupan layanan Arbakti di ArkPrem: **top up game**, **nomor kosong (OTP)**, dan **sosmed booster**. Akun premium tetap dari premku lewat `appspremium.php`.

## Berkas

| Berkas | Fungsi |
| --- | --- |
| `includes/arbakti/init.php` | Pemuat semua modul, dipakai halaman dengan satu `require` |
| `includes/arbakti/core.php` | Konfigurasi, log, migrasi tabel, HTTP, signature webhook |
| `includes/arbakti/pay.php` | Saldo, tagihan, channel, penarikan saldo |
| `includes/arbakti/catalog.php` | Sinkron katalog, blokir merek, harga jual |
| `includes/arbakti/order.php` | Transaksi lokal dan pesanan ke supplier |
| `includes/arbakti/otp.php` | Nomor kosong: layanan, negara, operator |
| `includes/arbakti/sosmed.php` | Sosmed booster |
| `includes/arbakti/idgame.php` | Validasi ID game |
| `includes/arbakti/webhook.php` | Pemroses event per jenis pesanan |
| `webhook.php` | Endpoint publik, verifikasi HMAC, idempoten, balas 200 lalu proses |
| `admin_arbakti.php` | Panel admin: kunci, uji koneksi, sinkron, blokir merek, tarik saldo, riwayat |
| `topup.php`, `topup-order.php` | Katalog top up game dan pembuatan tagihan |
| `nomor-kosong.php`, `nomor-kosong-order.php` | Sewa nomor untuk OTP |
| `sosmed.php`, `sosmed-order.php` | Jasa suntik sosmed |
| `pay-arbakti.php` | Bagian invoice Arbakti (QRIS/VA, hitung mundur, polling) yang dimuat oleh `pay.php` |
| `cron_arbakti.php` | Jaring pengaman webhook dan sinkron katalog |

Peta lengkap ada di `ARSITEKTUR.md`.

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
| `arbakti_block_brands` | daftar merek yang tidak dijual, format JSON larik |
| `arbakti_idgame` | `1` untuk mengaktifkan cek ID game |
| `arbakti_idgame_map` | peta manual SKU/merek ke slug, JSON `{"MLBB":"mobile-legends"}` |
| `arbakti_idgame_list_path` | jalur daftar game, bawaan `/api/v1/list-game` |
| `arbakti_idgame_path` | opsional, endpoint cek ID sendiri. Kosong berarti memakai alur resmi |

## Blokir merek

Merek yang tidak dijual diatur di panel, satu merek per baris. Aturannya:

- pencocokan tidak peduli huruf besar, titik, strip, kurung, atau awalan `Top Up`;
- produk dibuang saat sinkron, dan sisa sinkron sebelumnya ikut dibersihkan;
- daftar bawaan sudah memuat pulsa, tagihan, e-wallet, voucher toko, dan TV prabayar supaya katalog hanya berisi game.

## Daftar merek yang dijual

Setting `arbakti_allow_brands` membatasi katalog ke game yang memang dijual toko ini. Daftar kosong berarti semua merek boleh. Kalau daftar diisi, sinkron hanya mengisi merek di daftar itu dan membuang sisanya, termasuk produk lama.

Gambar katalog ada di `assets/games/<slug>.webp`, dipetakan lewat `arb_game_cover()`. Kalau gambar tidak ada, kartu memakai inisial merek.

## Langkah aktivasi di server

1. Buka `admin.php`, login, lalu masuk ke **Integrasi Arbakti**.
2. Isi base URL, kunci produk & order, kunci payment gateway, dan signing secret. Simpan.
3. Tekan **Uji koneksi**. Harus muncul nama akun, saldo PG, dan jumlah channel.
4. Salin URL webhook dari panel, tempel di halaman Webhook Setting Arbakti.
5. Tekan **Sinkron produk** untuk menarik top up game, nomor kosong, dan sosmed.
6. Pasang cron tiap 5 menit: `php /path/public_html/cron_arbakti.php`.

IP server hosting harus sudah masuk whitelist Arbakti, kalau tidak semua request dibalas 403.

## Alur transaksi

1. Pembeli memilih produk. Harga jual = harga modal supplier ditambah markup.
2. Halaman order menyimpan transaksi lokal berstatus `WAITING` dan meminta tagihan ke payment gateway.
3. Halaman `pay.php?trx=...` menampilkan QRIS atau nomor VA beserta hitung mundur.
4. Pembeli membayar. Arbakti mengirim `payment.succeeded` ke `webhook.php`.
5. Webhook diverifikasi, transaksi jadi `PAID`, lalu pesanan dikirim ke supplier.
6. Status akhir masuk lewat `order.success`/`order.failed`, `otp.received`, atau `sosmed.success`, hasilnya tampil di invoice.

## Penarikan saldo

Form **Tarik saldo** di panel mengirim `POST /api/v1/withdrawals` memakai kunci payment gateway. Body resmi hanya `amount` dan `reference_id`; rekening tujuan dikunci dari dashboard PG Otomatis, bukan dari body. Minimal Rp 10.000.

`reference_id` dibuat otomatis (`WD-ymmdd-xxxxxx`) dan disimpan. Kalau permintaan diulang dengan `reference_id` yang sama, Arbakti mengembalikan penarikan yang sudah ada, jadi tidak ada penarikan ganda saat timeout. Kolom bank, nomor rekening, dan nama pemilik di form hanya dicatat di riwayat panel.

Riwayat lokal disimpan di tabel `arbakti_withdrawals` (kolom `reference_id` dan `ext_id`) dan statusnya disegarkan dari Arbakti, baik lewat tombol segarkan maupun webhook `withdrawal.succeeded`/`withdrawal.failed`.

## Validasi ID game

Alur resmi Arbakti: `GET /api/v1/list-game` untuk daftar slug, lalu `GET /api/v1/game/:slug?id=...&zone=...` untuk membaca nickname. Game dengan `hasZoneId: true` wajib diisi zona; halaman order menerima bentuk `12345678 1234`, `12345678|1234`, `12345678,1234`, atau `12345678 (1234)` dan menampilkan petunjuk zona otomatis pada produk yang memerlukannya.

Slug dicari dari merek dan nama produk. Kalau pencocokan ragu, isi `arbakti_idgame_map` dari panel, mis. `{"MLBB":"mobile-legends"}`.

Pesanan ditolak hanya saat Arbakti menjawab jelas bahwa ID salah (HTTP 400, 404, atau 422) atau saat zona wajib belum diisi. Kalau cakupan `idgame` belum ada, slug tidak ketemu, atau layanan sedang gangguan, pesanan tetap lanjut tanpa cek supaya pembeli tidak terhalang. Nickname hasil cek disimpan di data pesanan. Tombol **Muat daftar game** di panel menguji apakah cakupan itu sudah aktif.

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
| `withdrawal.succeeded`, `withdrawal.failed` | Status penarikan di `arbakti_withdrawals` |
| `deposit.*`, `report.*` | Dicatat tanpa aksi lokal |

## Batas laju

Arbakti menghitung batas laju per akun. Request yang dibalas 429 atau 5xx diulang sampai tiga kali dengan jeda naik (sekitar 0,9 detik lalu 1,8 detik untuk 429). Sinkron katalog hanya memanggil satu endpoint per sumber. Daftar negara dan operator diambil saat halaman dibuka lalu disimpan di `arbakti_cache` selama 15 menit, jadi tidak ada ledakan request saat sinkron.

## Keamanan

- Nama event dibaca dari header `X-Arbakti-Event` lebih dulu. Body top up memakai format lama tanpa field `event`, jadi header itu yang menentukan `order.success` atau `order.failed`.
- Signature: `sha256=` + HMAC SHA-256 dari `timestamp + "." + raw body`, dihitung dari body mentah.
- Timestamp lebih tua dari 5 menit ditolak, perbandingan memakai `hash_equals`.
- Setiap event disimpan di `arbakti_events` dengan sidik jari `sha1(event|ref|otp_code)`, kiriman ganda dibalas 200 tanpa diproses ulang.
- Tanpa signing secret, hanya payload top up lama yang masih diterima lewat `md5(ref_id + status + api_key)`.
- Kunci hanya dibaca dari database, tidak pernah ditulis ke repo atau log.

## Batasan saat ini

- Kunci Arbakti harus punya cakupan `topup`, `otp`, dan `sosmed`. Kalau sinkron menghasilkan nol baris, panel menampilkan bentuk balasan API supaya cepat dilacak.
- Platform sosmed diambil dari `platform_name` (cadangan `category_name`) yang dikirim Arbakti, bukan ditebak dari nama layanan.
- Penarikan saldo langsung diproses Arbakti; status akhir tetap mengikuti persetujuan di sisi mereka.
