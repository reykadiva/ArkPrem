# arkprem scheduler

Panel jadwal posting Threads dan X. PHP murni, data JSON, jalan lewat cron cPanel. Tanpa Docker, tanpa VPS, tanpa biaya bulanan.

Alamatnya `https://arkprem.web.id/scheduler.php`, satu folder dengan site jadi ga perlu upload terpisah.

## susunan file

```
web/
  scheduler.php          entry, ini yang dibuka dari browser
  scheduler/
    app.php              router, login, semua aksi
    views.php            tampilan
    assets/              css dan js
    src/                 store, jadwal, klien Threads dan X
    bin/                 skrip CLI buat cron
    templates/           contoh post, diimport sekali pas pertama jalan
    data/                kredensial, riwayat, gambar upload (ga masuk git)
    storage/             log cron
```

## cara kerjanya

Satu template = satu channel, beberapa jam, dan sekumpulan teks yang diputar bergantian. Tiap kali jam-nya tiba, sistem ambil teks berikutnya dari daftar, kirim, lalu kursor maju satu. Habis teks terakhir, balik ke teks pertama.

Contoh skema 4 post sehari, 2 audiens, 2 platform:

| template | channel | jam | teks | gambar |
|---|---|---|---|---|
| Buyer Threads | threads | 08:00, 16:00 | 15 | ya |
| Buyer X | x | 08:00, 16:00 | 15 | tidak |
| Reseller Threads | threads | 12:00, 20:00 | 15 | ya |
| Reseller X | x | 12:00, 20:00 | 15 | tidak |

hasilnya per hari: 08:00 buyer, 12:00 reseller, 16:00 buyer, 20:00 reseller. tiap jam kirim ke satu channel, jadi total 8 kiriman. tiap template muter 15 teks, artinya satu teks kepakai lagi setelah 15 kali kiriman.

kenapa dipisah per channel: X cuma boleh 280 char dan ga bisa gambar, Threads sampai 500 char dan bisa gambar. jadi teks panjang untuk Threads ditulis terpisah dari versi pendek untuk X.

Cron ngecek tiap 5 menit. Kalau jam sekarang lewat salah satu jam template dan belum pernah dikirim untuk slot itu, posting jalan. Kejadian yang sudah sukses dicatat di `data/store.json`, jadi ga dobel.

## pasang

1. Upload `scheduler.php` dan folder `scheduler/` ke `public_html`. Kalau site lo di-deploy dari folder `web/`, dua-duanya udah ada di tempat yang bener.
2. Buka `https://arkprem.web.id/scheduler.php`. Kali pertama muncul form bikin password, minimal 8 karakter.
3. Masuk ke Pengaturan, isi base URL (`https://arkprem.web.id`), lalu kredensial Threads.
4. Tes koneksi. Kalau token hidup, user ID keisi otomatis.

Folder `data/` wajib bisa ditulis PHP. Isinya kredensial, jadi dibikin ga bisa dibaca browser lewat `.htaccess` di dalamnya. Kalau hosting lo pakai nginx dan `.htaccess` diabaikan, pindahin folder `scheduler/` ke luar `public_html` lalu sesuaikan satu baris di `scheduler.php`:

```php
require '/home/USERNAME/scheduler/app.php';
```

## akses panel

Panel ini **tidak punya password sendiri**. Satu-satunya jalan masuk adalah sesi admin dari `admin.php`:

- tombol **Scheduler** ada di bar tab admin, sebelah Setting Web
- buka `scheduler.php` tanpa sesi admin, langsung dilempar ke `admin.php?go=scheduler`, dan setelah password admin benar lo balik lagi ke scheduler
- gate-nya ngecek tiga hal sekaligus: `admin_logged` beneran `true`, umur login admin belum lewat 12 jam, dan user-agent-nya sama dengan yang dipakai waktu login. jadi flag yang ditempel script lain, atau sesi yang dicuri lalu dipakai dari browser lain, dua-duanya ditolak
- logout dari admin (`logout.php?type=admin`) otomatis nutup panel ini juga, karena sesinya satu

**mode darurat.** Kalau `admin.php` sendiri yang bermasalah, bikin file kosong `scheduler/storage/breakglass.enabled` lewat File Manager. Selama file itu ada, panel balik nampilin form password sendiri, dan password yang dipakai adalah hash lama di `store.json`. Selesai urusan, hapus filenya. jangan dibiarin nyala.

**endpoint `/health`** sekarang butuh sesi admin, atau kunci acak di `scheduler/storage/health.key`:

```
scheduler.php?r=health&k=<isi health.key>
```

itu yang dipakai pemantau uptime, karena mereka ga punya sesi admin.

## cron

Tiga baris, ganti `USERNAME` dan path PHP sesuai hosting:

```
*/5 * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/public_html/scheduler/bin/post.php >> /home/USERNAME/public_html/scheduler/storage/logs/cron.log 2>&1
0 3 * * 1 /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/public_html/scheduler/bin/refresh-token.php >> /home/USERNAME/public_html/scheduler/storage/logs/cron.log 2>&1
30 3 * * 1 /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/public_html/scheduler/bin/backup.php >> /home/USERNAME/public_html/scheduler/storage/logs/cron.log 2>&1
```

Baris pertama ngecek jadwal tiap 5 menit, sekalian baca perintah telegram yang masuk. Baris kedua refresh token Threads tiap Senin jam 3 pagi, karena tokennya mati di hari ke-60. Baris ketiga ngirim backup `store.json` ke telegram setengah jam setelahnya.

Angka `83` di path itu ngikutin versi PHP yang dipilih buat domain. Kalau domainnya 8.1, jadi `ea-php81`. Cek dulu di terminal hosting:
```
php -v
ls /opt/cpanel | grep ea-php
```
Kalau hosting pakai PHP native, ganti jadi `/usr/local/bin/php`.

## kredensial

**Threads.** Bikin app di `developers.facebook.com`, tambahin produk Threads API, ambil long lived access token. Tempel di Pengaturan, klik Tes Threads.

**X.** App yang dibikin setelah 1 Desember 2026 cuma dapet OAuth 2.0, OAuth 1.0a ditutup. Jadi yang dibutuhin: OAuth 2.0 Client ID, Client Secret, access token, dan refresh token, semuanya dari tab Keys and tokens. Access token X cuma hidup 2 jam, scheduler memperbaruinya sendiri sebelum kirim dan menyimpan token hasil rotasi.

Kalau app lo masih app lama yang punya OAuth 1.0a, isi 4 kunci OAuth 1.0a aja, itu ga pernah kedaluwarsa dan bisa upload gambar. Dua mode ini bisa dipakai bergantian.

Konsekuensi OAuth 2.0: upload gambar ke X belum bisa, karena endpoint media X masih OAuth 1.0a. Teks jalan normal.

## yang perlu diingat

- **tombol jeda semua** di Dasbor menghentikan seluruh jadwal tanpa menyentuh cron. cron tetap jalan tiap 5 menit, cuma ga ngirim apa pun. klik lagi buat lanjut.
- **halaman Log** nampilin isi `storage/logs` dari panel, lengkap dengan filter "hanya masalah" biar baris gagal langsung kelihatan.
- **notifikasi Telegram** ngabarin tiap kiriman, berhasil maupun gagal, lengkap dengan validasi dan alasannya. isi bot token dan chat id di Pengaturan, lalu klik Kirim tes buat lihat dua contoh formatnya.
- **jam bentrok berarti numpuk.** Kalau tiga template semuanya jam 09:00, ketiganya posting di menit yang sama. Geser jam atau gedein jeda.
- **batas karakter beda per channel.** Threads 500, X 280. teks yang lewat batas **dipecah otomatis** jadi beberapa post bersambung, dipotong di batas kalimat dan bukan di tengah kata. sampai 10 bagian.
- **gambar diputar.** Kalau satu template punya beberapa gambar, gambarnya ganti tiap kiriman, jalan sendiri dari rotasi teks. Threads saja, karena X dengan OAuth 2.0 ga bisa kirim gambar.
- **geseran jam** di Pengaturan bikin tiap slot bergeser acak 0 sampai N detik, biar ga persis menit bulat tiap hari. nilainya tetap sama tiap cron ngecek slot yang sama, jadi ga dobel kirim.
- **gambar Threads harus publik.** Upload lewat panel aman, asal base URL di Pengaturan bener, karena Threads ngambil gambarnya dari URL itu.
- **toleransi telat** di Pengaturan mencegah jadwal jam 9 nongol jam 8 malam kalau hosting sempat ngadat.
- cron cPanel minimal 5 menit, jadi jam posting paling presisi sekitar segitu.

## perintah terminal

```
php scheduler/bin/post.php --dry-run          # lihat apa yang bakal dikirim, tanpa network
php scheduler/bin/post.php --dry-run --force  # abaikan jam, tampilkan semua template
php scheduler/bin/post.php --force --simulate # uji alur kirim tanpa nyentuh API
php scheduler/bin/post.php --no-notify        # jalan tanpa ngirim notifikasi
php scheduler/bin/post.php --no-bot           # lewati pembacaan perintah telegram
php scheduler/bin/post.php --id=tpl_xxxx      # kirim satu template saja, ikut jamnya
php scheduler/bin/preview.php --count=3       # jadwal berikutnya per template
php scheduler/bin/telegram-preview.php        # lihat contoh pesan notifikasi di terminal
php scheduler/bin/backup.php                  # kirim store.json ke telegram sekarang
php scheduler/bin/backup.php --with-key       # sekalian kirim file kunci enkripsi
php scheduler/bin/refresh-token.php           # refresh token Threads manual
```

## perintah dari telegram

Kirim ke bot lo, dibaca tiap putaran cron jadi paling lambat nunggu 5 menit:

- `/status` ringkasan: cron terakhir, jadwal jalan atau dijeda, daftar template bernomor, sisa umur token, jumlah kiriman 24 jam terakhir
- `/jadwal` enam jadwal berikutnya, lengkap dengan posisi teks
- `/kirim 2` kirim teks berikutnya dari template nomor 2 sekarang, ga nunggu jamnya
- `/pause` dan `/lanjut` sama kayak tombol jeda di Dasbor

Perintah cuma dilayani dari chat id yang lo isi di Pengaturan. `/kirim` tetap jalan walau jadwal lagi dijeda, karena itu memang manual.

## keandalan

**healthcheck.** Isi URL ping dari healthchecks.io (gratis) di Pengaturan, dan `bin/post.php` manggil URL itu tiap putaran. Kalau cron mati, ping berhenti, dan healthchecks yang ngabarin lo lewat email atau telegram. Ini satu-satunya alarm yang tetap bunyi walau servernya sendiri yang bermasalah. URL `scheduler.php?r=health` juga balikin JSON ringkas kalau mau dipantau dari luar.

**alarm token.** Token Threads umurnya 60 hari dan refresh otomatis tiap Senin. Kalau refresh gagal, lo dapet notifikasi. Sisa umur juga diingetin di hari ke-14, 7, 3, dan 1. Kalau `bin/refresh-token.php` gagal total, pesannya masuk telegram juga.

**kanal yang kredensialnya ditolak ditahan 6 jam.** tanpa ini, satu token mati bikin 18 pesan gagal per slot karena cron nyoba tiap 5 menit sampai masa tenggang habis. sekarang kanal itu diskip, lo dapet satu pesan berisi alasannya, dan platform lain tetap jalan. tombol **Coba lagi sekarang** di Dasbor buat nyalain lagi setelah token diganti. nyalain ulang juga otomatis kalau lo klik Tes Threads atau Tes X dan hasilnya sukses.

**backup mingguan.** `bin/backup.php` ngirim `store.json` sebagai dokumen ke telegram. tambahin baris cron-nya:

```
30 3 * * 1 cd /home/USERNAME/public_html/scheduler && /usr/local/bin/php bin/backup.php >> storage/logs/cron.log 2>&1
```

Isi backup ikut terenkripsi, jadi simpan file kunci terpisah (tombol **Unduh kunci enkripsi** di Pengaturan). Tanpa file itu, backup-nya ga kebaca.

**log ga numpuk.** File log lebih tua dari N hari (default 180) dihapus otomatis sekali sehari oleh cron.

## deploy

Push ke `main` langsung nyalain `.github/workflows/deploy.yml`, yang nyalin repo ke hosting lewat `lftp mirror`. yang sengaja ga ikut naik: `config.php`, `worker.php`, `cron_ord.php`, `cron_depo.php`, `php.ini`, `scheduler/data/`, dan `scheduler/storage/`. jadi state di server (store.json, log, kunci enkripsi, gambar upload) ga pernah ketimpa deploy.

kalau upload gagal, workflow ulang tiga kali sebelum nyerah, dan habis upload dia nembak beranda buat mastiin situs masih 200. kalau dua-duanya gagal, run-nya merah dan itu tanda harus cek manual.

## keamanan

- **akses panel** lewat sesi admin (lihat bagian akses panel). ga ada password kedua, ga ada login terpisah, dan halaman panel ga bisa dibuka tanpa lewat `admin.php`.
- **login admin dikunci rapat**: form-nya pakai token CSRF, 8 percobaan salah per IP dalam 15 menit langsung ditolak, catatannya di `scheduler/storage/login-attempts.json`, dan session id diganti begitu login berhasil biar ga bisa dibajak sesi lama. gagal login dikunci per IP, bukan per cookie, jadi hapus cookie ga ngebuang hitungannya.
- **cookie sesi ketat**: `HttpOnly`, `SameSite=Lax`, `Secure` kalau lewat https, plus `session.use_strict_mode`. dipasang di `config.php` karena `php.ini` di cPanel dikelola otomatis.
- token disimpan terenkripsi AES-256-GCM di `store.json`. kuncinya file terpisah di luar `public_html`, permission 0600. kalau ekstensi `openssl` ga ada, nilainya disimpan apa adanya dan `/health` bakal bilang `secrets: plain`.
- `?diag=1` sekarang butuh kunci acak yang ada di `scheduler/storage/diag.key`, jadi path server ga kebuka buat umum.
- `data/`, `storage/`, dan folder app ditutup `.htaccess`. upload gambar cuma bisa diakses lewat URL bertoken acak.
- halaman panel kirim `X-Frame-Options: DENY`, `nosniff`, `no-store`, `noindex`. root situs maksa https dan kirim HSTS setahun.
- semua aksi POST tetap pakai token CSRF sendiri, dan rate limit 7 percobaan salah dikunci 5 menit buat mode darurat.
- `.gitignore` nahan `data/`, log, kunci, dan file darurat, jadi token ga ikut ke-commit.

## notifikasi telegram

Tiga kolom di Pengaturan: bot token, chat id, dan bentuk laporan. Token dari `@BotFather`, chat id dari `api.telegram.org/bot<token>/getUpdates` setelah lo kirim `/start` ke botnya.

**pesan berhasil** nyebut template, jam jadwal, posisi teks di rotasi, panjang teks terhadap batas channel, ukuran gambar, id post, dan durasi kirim.

**pesan gagal** nyebut hal yang sama plus tahap yang bikin gagal (`validasi`, `kredensial`, `api`, `jaringan`), alasan singkat, kode HTTP kalau ada, dan potongan respons API-nya. Jadi kalau Threads nolak, keliatan persis penolakannya, ga cuma "gagal".

**bentuk laporan** ada dua. `detail` ngirim satu pesan per kiriman, jadi sekitar 8 pesan sehari buat 4 jadwal di 2 platform. `ringkas` ngumpulin satu putaran cron jadi satu pesan berisi daftar terkirim dan gagal, sekitar 4 pesan sehari.

Dua checkbox di atasnya bisa matiin notifikasi sukses atau gagal sendiri-sendiri. Kalau yang dicari cuma alarm, matiin yang sukses.

Notifikasi juga dipakai buat laporan fatal: kalau `bin/post.php` mati di tengah jalan, pesannya masuk ke telegram, bukan cuma ke log.

`bin/telegram-preview.php` nampilin contoh dua format itu di terminal tanpa ngirim apa pun. berguna kalau mau ngedit kata-katanya.

## kebutuhan server

PHP 8.1 ke atas, ekstensi `curl`, `json`, `session`, `openssl`. Semua ada di paket standar cPanel.

## catatan desain

- tema gelap karena ini alat operasional yang dibuka malam hari dan ngikutin cPanel yang udah gelap.
- aksen tunggal oranye, dipakai buat jam jadwal dan tombol utama, biar mata langsung nemu jadwal.
- font sistem tanpa unduhan, biar ga ada request tambahan di hosting shared.
- angka pakai tabular biar kolom jam rata.
- tabel jadi kartu di layar sempit, bukan dipaksa scroll horizontal.
