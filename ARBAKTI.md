# Integrasi Arbakti

Arbakti dipakai sebagai supplier produk sekaligus payment gateway. Toko tetap mengatur tampilan, katalog, dan harga jual.

Cakupan layanan Arbakti di ArkPrem: **top up game** dan **sosmed booster**. Akun premium tetap dari premku lewat `appspremium.php`.

## Berkas

| Berkas | Fungsi |
| --- | --- |
| `includes/arbakti/init.php` | Pemuat semua modul, dipakai halaman dengan satu `require` |
| `includes/arbakti/core.php` | Konfigurasi, log, migrasi tabel, HTTP, signature webhook |
| `includes/arbakti/pay.php` | Saldo, tagihan, channel, penarikan saldo |
| `includes/arbakti/catalog.php` | Sinkron katalog, blokir merek, harga jual |
| `includes/arbakti/order.php` | Transaksi lokal dan pesanan ke supplier |

| `includes/arbakti/sosmed.php` | Sosmed booster |
| `includes/arbakti/idgame.php` | Validasi ID game |
| `includes/arbakti/webhook.php` | Pemroses event per jenis pesanan |
| `webhook.php` | Endpoint publik, verifikasi HMAC, idempoten, balas 200 lalu proses |
| `admin_arbakti.php` | Panel admin: kunci, uji koneksi, sinkron, blokir merek, tarik saldo, riwayat |
| `topup.php`, `topup-order.php` | Katalog top up game dan pembuatan tagihan |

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
| `arbakti_api_key_topup` | API Key Toko - Produk & Order (Topup Game): sync/order Top Up dan Cek ID |
| `arbakti_api_key_sosmed` | API Key Toko - Produk & Order (Sosmed Booster): sync/order Sosmed |
| `arbakti_api_key` | key lama; fallback backend diam-diam saat key baru kosong, tidak ditampilkan di form |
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
5. Tekan **Sync Top Up Game** dan **Sync Sosmed Booster** secara terpisah. Upsert berjalan bertahap per batch, bukan satu query raksasa.
6. Pasang cron `0 3,15 * * *` (2x sehari) atau `0 3,11,19 * * *` (3x sehari): `php /path/public_html/cron_arbakti.php`. Sinkron katalog juga dibatasi internal 12 jam dan maksimal 8 request sinkron/hari.

IP server hosting harus sudah masuk whitelist Arbakti, kalau tidak semua request dibalas 403.

## Alur transaksi

1. Pembeli memilih produk. Harga jual = harga modal supplier ditambah markup.
2. Halaman order menyimpan transaksi lokal berstatus `WAITING` dan meminta tagihan ke payment gateway.
3. Halaman `pay.php?trx=...` menampilkan QRIS atau nomor VA beserta hitung mundur.
4. Pembeli membayar. Arbakti mengirim `payment.succeeded` ke `webhook.php`.
5. Webhook diverifikasi, transaksi jadi `PAID`, lalu pesanan dikirim ke supplier.
6. Status akhir masuk lewat `order.success`/`order.failed` atau `sosmed.success`; event Nokos/OTP tidak lagi diproses. Hasilnya tampil di invoice.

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

| `sosmed.success`, `sosmed.partial`, `sosmed.failed` | Status suntik sosmed |
| `manual.success`, `manual.shipped`, `manual.failed` | Produk manual termasuk resi |
| `withdrawal.succeeded`, `withdrawal.failed` | Status penarikan di `arbakti_withdrawals` |
| `deposit.*`, `report.*` | Dicatat tanpa aksi lokal |

## Sinkron katalog, Nokos, dan rekonsiliasi

- Katalog hanya Top Up Game (`/api/v1/products`) dan Sosmed Booster (`/api/v1/sosmed/services`). Tidak ada request Nokos/OTP maupun `/api/v3/*` di repo ini.
- Produk Nokos/OTP dibuang sebelum upsert. Data Nokos lama di `arbakti_products` dilaporkan dan dinonaktifkan tanpa hard-delete.
- UI admin (`Lapis 2`, `Lapis 3`, filter Semua jenis), katalog publik, dan `price_recalc_batch` hanya memproses `source IN ('topup','sosmed')`; baris `otp`/`nokos` tetap tersimpan untuk audit dan tidak dihitung sebagai produk jual.
- Sinkron per kategori memakai antrian batch file di `storage/` dan lock `storage/arbakti_sync.lock`; cron memakai `storage/arbakti_cron.lock`. Dua proses tidak boleh berjalan bersamaan.
- Rekonsiliasi hanya menonaktifkan produk yang ID supplier-nya hilang bila respons HTTP 200, JSON valid, tidak kosong, semua batch selesai, dan jumlah item tidak turun lebih dari 50% dari baseline sukses. Tidak ada hard-delete.
- Order yang menerima kegagalan pasti `Service not found` langsung menonaktifkan produk lokal, menghentikan retry, dan memakai pesan netral ArkPrem untuk pembeli.
- Checkout web Top Up Game dan Sosmed Booster untuk reseller login punya opsi `Saldo Deposit`: harga reseller dan ketersediaan produk dibaca ulang dari DB saat submit, debit atomik `order_debit` dilakukan sebelum request supplier, dan token checkout unik mencegah order/debit ganda. Refund `refund` idempoten hanya untuk kegagalan pasti (not_found/HTTP 400/404/422/balasan 2xx eksplisit); timeout, jaringan, 5xx, 429, dan respons ambigu tetap `PROCESSING` untuk rekonsiliasi. Kolom `transactions.order_source`, `payment_method`, dan `checkout_token` memakai migrasi manual; tanpa kolom itu opsi saldo dinonaktifkan dan QRIS lama tetap berjalan.
- Status terakhir cron dan setiap kategori disimpan di setting `arbakti_cron_status` / `arbakti_sync_status` dan ditampilkan di panel admin.

## Batas laju

Arbakti menghitung batas laju per akun. Sinkron katalog hanya satu request per kategori, tanpa fallback endpoint kedua dan tanpa retry 429/5xx berlapis. Kuota sinkron harian dibatasi setting `arbakti_sync_daily_limit` (default 8 request/hari) dan interval sukses `arbakti_sync_interval` (default 43200 detik = 12 jam). Rekomendasi jadwal aman di cPanel adalah 2x sehari (`0 3,15 * * *`), yang berarti 4 request sinkron/hari untuk dua kategori.

## Keamanan

- Nama event dibaca dari header `X-Arbakti-Event` lebih dulu. Body top up memakai format lama tanpa field `event`, jadi header itu yang menentukan `order.success` atau `order.failed`.
- Signature: `sha256=` + HMAC SHA-256 dari `timestamp + "." + raw body`, dihitung dari body mentah.
- Timestamp lebih tua dari 5 menit ditolak, perbandingan memakai `hash_equals`.
- Setiap event disimpan di `arbakti_events` dengan sidik jari `sha1(event|ref|otp_code)`, kiriman ganda dibalas 200 tanpa diproses ulang.
- Tanpa signing secret, hanya payload top up lama yang masih diterima lewat `md5(ref_id + status + api_key)`.
- Kunci hanya dibaca dari database, tidak pernah ditulis ke repo atau log.

## Batasan saat ini

- Key Topup Game dan key Sosmed Booster diatur terpisah; jika salah satu kosong, backend memakai `arbakti_api_key` lama sebagai fallback.
- Platform sosmed diambil dari `platform_name` (cadangan `category_name`) yang dikirim Arbakti, bukan ditebak dari nama layanan.
- Penarikan saldo langsung diproses Arbakti; status akhir tetap mengikuti persetujuan di sisi mereka.
