# Telegram promo sender

Userbot yang ngirim satu dari 15 template promo ke grup diskusi publik, jalan dari GitHub Actions empat kali sehari.

Bot token Telegram **tidak** dipakai di sini. Bot tidak bisa join grup orang dan tidak bisa kirim ke chat yang bukan miliknya, jadi yang dipakai adalah session akun biasa (MTProto). Artinya: pakai akun burner dulu, bukan akun utama.

## sekali setup

1. Bikin akun Telegram baru khusus buat ini. Jangan pakai nomor akun utama.
2. Buka `my.telegram.org/apps` pakai nomor akun baru itu, bikin app, catat `api_id` dan `api_hash`.
3. Di komputer sendiri, pakai Python 3.11 di venv terpisah. Jangan pakai 3.14 atau 3.15, telethon belum stabil di situ dan pip bawaan 3.14 di mesin ini rusak.

   ```
   cd tools/telegram
   py -3.11 -m venv .venv
   .venv\Scripts\python.exe -m pip install -r requirements.txt
   ```

   Lalu jalankan `login.cmd`. Isi api_id, api_hash, nomor, kode OTP, dan password 2FA kalau ada. Skrip mencetak satu baris session string.

4. Di repo GitHub, set:

   | jenis | nama | isi |
   |---|---|---|
   | secret | `TG_API_ID` | angka dari my.telegram.org |
   | secret | `TG_API_HASH` | string dari my.telegram.org |
   | secret | `TG_SESSION` | baris panjang hasil `login.py` |

5. Commit dan push. Workflow `Telegram promo sender` jalan empat kali sehari jam 08:00, 12:00, 16:00, 20:00 WIB.

Session string dan OTP **jangan pernah** masuk repo atau chat. `tools/` sudah dikecualikan dari deploy FTP, jadi isinya tidak pernah nyampe ke public_html.

## atur dari panel admin

Login ke admin, buka Scheduler, tab **Telegram**. Semua yang lo atur di situ di-commit ke repo lewat GitHub API, jadi run berikutnya langsung pakai isi baru tanpa deploy.

Yang bisa diatur:

- koneksi: nama repo, branch, dan token GitHub. Token butuh fine-grained, scope Contents read and write, cuma untuk repo ini. Disimpan terenkripsi di store.json dan tidak pernah ditampilkan lagi.
- status dan tombol nyala atau mati pengirim
- 15 kotak template, plus kotak tambahan kalau isinya lebih dari 15
- upload gambar promo, tiap grup dapat gambar acak
- daftar grup: centang aktif, centang hapus, dan tambah username baru

Panel butuh token karena server ini tidak menyimpan salinan file userbot. `tools/` sengaja dikecualikan dari deploy FTP, jadi satu-satunya sumber kebenaran tetap repo.

## nambah target

```
python discover.py search "akun premium" "netflix murah" "promosi grup"
python discover.py resolve
```

`search` pakai pencarian global Telegram lewat MTProto, hasilnya stabil, beda sama otomasi UI browser. `resolve` ngecek tiap target apakah bentuknya channel (dicari grup diskusinya) atau grup langsung, hasilnya disimpan di `state.json`.

Target juga bisa ditambah manual di `targets.json`. `enabled: false` bikin satu target dilewati tanpa dihapus.

## cara kerja pengirimnya

- satu target minimal 2 hari sekali, jumlah per run ikut tangga di bawah
- template dipilih acak dan tidak diulang sebelum 5 pesan terakhir lewat
- link otomatis jadi `https://arkprem.web.id/?ref=tg_<username>`, jadi tiap grup punya jejak klik sendiri
- jeda antar pesan 45 sampai 180 detik, bukan burst
- `FloodWait` dituruti: tidur sesuai permintaan Telegram, run berhenti, state disimpan
- grup yang menolak pesan (`ChatWriteForbidden`) ditandai di state, bukan dicoba terus

## katalog sama dengan Threads

Pengirim tidak punya teks sendiri lagi. Sumbernya `campaign.json` yang dibuat dari grup Threads lewat tombol **Sinkron katalog dari Threads** di panel.

| slot | jenis teks | ambil dari grup Threads |
|---|---|---|
| 08:00 WIB | reseller | grup yang namanya mengandung "reseller" |
| 12:00 WIB | buyer | grup yang namanya mengandung "buyer" |
| 16:00 WIB | reseller | sama |
| 20:00 WIB | buyer | sama |

Tiap grup punya kursor sendiri per slot, jadi teks dan gambar bergiliran urut, bukan acak. Satu grup maksimal sekali per slot per hari. Gambar ikut dari Threads, diunduh sekali lalu di-cache.

Kalau `campaign.json` belum ada, pengirim berhenti dan bilang katalognya kosong. Jadi klik sinkron dulu sebelum nyalain.

## jatah pesan dan tangga

Semua angka diatur dari panel, tab Telegram, kartu **Pengaturan pengirim**. Tidak ada yang perlu diedit di GitHub.

| kolom di panel | arti |
|---|---|
| Maks pesan per slot | batas atas tangga. 48 berarti semua target aktif kena tiap slot |
| Maks pesan per hari | rem keras, lewat dari ini run berhenti sampai besok |
| Mulai dari | jatah hari pertama per slot |
| Naik berapa | tambahan per slot setiap tangga naik |
| Naik tiap berapa hari | 1 berarti tiap hari, 3 berarti tiap tiga hari |
| Maks join per run | berapa grup yang diikuti per run |
| Jeda antar pesan | rentang detik antar pesan |
| Jenis teks per slot | buyer atau reseller untuk 08, 12, 16, 20 |
| Pengirim nyala | satu-satunya saklar hidup atau mati |

Nilai tersimpan di `settings.json` dan dibaca ulang setiap run. Dengan setelan awal: hari 1 delapan per slot, naik delapan tiap hari, penuh di 48 pada hari keenam.

Tombol **Naikkan level sekarang** menaikkan tangga satu langkah tanpa nunggu besok.

## pemicu dari cron cPanel

Penjadwal GitHub kadang tidak menyala untuk workflow baru, jadi pemicunya dipegang cron cPanel.

| tugas | minute | hour | command |
|---|---|---|---|
| balas DM | `*/2` | `*` | `tg-tick.php` |
| kirim promo | `0` | `*` | `tg-tick.php promo` |
| scan grup | `5` | `*/2` | `tg-tick.php scan` |

kolom hour sengaja `*` untuk promo. send.py sendiri yang cek jam WIB, jadi jam server cPanel tidak perlu dicocokkan. kalau sekarang bukan jam slot, dia keluar tanpa mengirim.

cek `storage/logs/tg-tick.log` di tab Log. baris `dipicu 204` artinya GitHub menerima.

## kapan jalan

Empat kali sehari, jam 08:00, 12:00, 16:00, dan 20:00 WIB, sama seperti slot scheduler arkprem. Cron di workflow pakai UTC, jadi tertulis `0 1,5,9,13 * * *`.

Jatah per run diatur tangga di kartu Pengaturan pengirim. Dengan 48 target aktif dan setelan awal, semua grup kena tiap slot pada hari keenam. Kalau mau lebih cepat, naikkan angka **Naik berapa** atau klik **Naikkan level sekarang**.

GitHub sering telat beberapa menit dari jam yang tertulis. Wajar, jangan dianggap gagal.

Satu hal yang perlu diingat: workflow terjadwal dimatikan GitHub sendiri kalau repo ga ada aktivitas 60 hari. Commit state tiap run sebenarnya bikin repo tetap aktif, jadi ini jarang kejadian. Kalau suatu saat berhenti, buka tab Actions dan aktifkan ulang.

## tes dulu sebelum nyala

Di tab Actions, pilih `Telegram promo sender`, klik `Run workflow`, biarkan `dry_run` tercentang. Run itu cuma mencetak target dan teks yang bakal dikirim, tanpa ngirim apa pun, dan tetap jalan walaupun pengirim sedang dimatikan dari panel.

Kalau daftar target dan teksnya sudah masuk akal, nyalakan pengirim dari panel, tab Telegram.

## biaya menit Actions

Repo ini privat, jadi menit Actions dibatasi 2.000 per bulan di paket gratis. Satu job dibulatkan ke atas jadi 1 menit, berapa pun cepatnya.

| jeda balas otomatis | job per hari | menit per bulan |
|---|---|---|
| 5 menit | 288 | sekitar 8.640 |
| 10 menit | 144 | sekitar 4.320 |
| 30 menit | 48 | sekitar 1.440 |

artinya jeda 5 menit pun sudah jauh di atas kuota, dan kalau kuota habis, **semua** workflow berhenti, termasuk pengiriman promo. tiga pilihan yang masuk akal:

1. **jalankan `watch.cmd` di komputer sendiri.** balasan tiap 30 detik, nol menit Actions, tapi hanya jalan selama jendelanya terbuka. butuh session lokal dari `login.cmd`.
2. **jadikan repo publik.** menit Actions jadi tak terbatas, tapi daftar grup dan strategi ikut kebaca orang lain.
3. **jeda 30 menit di Actions** dan biarkan lambat, yang penting tidak mati.

## balas otomatis DM

Akun promo ini cuma buat nyebar, jadi tiap ada yang chat pribadi dia jawab sendiri lalu percakapannya ditandai sudah dibaca. Admin tetap di WA dan Telegram utama.

Jalan tiap 10 menit lewat workflow `Telegram auto reply`. Yang diatur dari panel:

| kolom | arti |
|---|---|
| Balas setiap DM masuk | saklar hidup atau mati |
| Jeda per orang | berapa jam sebelum orang yang sama dibalas lagi |
| Maks balasan per putaran | batas biar tidak kena FloodWait |
| Chat diperiksa | berapa dialog terakhir yang dicek tiap putaran |
| Teks balasan | isi pesannya, baris baru dipertahankan |

Cuma chat pribadi yang dibalas. Grup, channel, dan bot dilewati. Pesan yang masuk sebelum fitur ini dinyalakan tidak dibalas, biar tidak ada kiriman telat ke orang yang chat berbulan lalu.

## soal join grup

Grup diskusi publik hampir selalu menuntut lo jadi anggota dulu sebelum bisa kirim. Karena itu ada dua pilihan:

- **manual** (default): lo join sendiri grup yang mau dipakai. pengirim langsung kirim ke yang sudah lo ikuti, dan target lain gagal dengan tanda `write_forbidden`.
- **otomatis**: centang **Join grup otomatis** di Pengaturan pengirim. pengirim masuk sendiri ke grup sebelum kirim, maksimal sesuai kolom Maks join per run, dengan jeda 5 sampai 12 detik setelah join.

Join otomatis itu sinyal yang lebih keras ke Telegram daripada cuma kirim. Nyalakan setelah akun lo kelihatan sehat beberapa hari, dan jangan naikkan kolom Maks join per run lebih dari 5.

## matiin

Tiga cara, dari paling cepat:

1. klik **Matikan pengirim** di panel, tab Telegram
2. matikan workflow-nya di tab Actions kalau mau benar-benar berhenti

## yang perlu dipahami soal risiko

Ini nyebar promo dari akun Telegram biasa ke banyak grup publik. Telegram membatasi pola begini, dan batasnya tidak diumumkan. Yang bikin akun kena: burst, teks identik berulang, link di setiap pesan, dan laporan dari admin grup.

Pengaman yang sudah dipasang: 15 template berbeda, cooldown per grup, batas harian, jeda acak, dan floodwait dituruti. **Tidak ada setting yang bikin risikonya nol.** Kalau akun kena batasi, jangan login pakai nomor lain dari IP yang sama, karena ini bisa nyeret akun lain.

## file

| file | isi |
|---|---|
| `targets.json` | daftar username target dan status enabled |
| `state.json` | cooldown per target per slot, kursor teks, hitungan harian. Di-commit balik oleh workflow |
| `campaign.json` | 30 teks dan daftar gambar hasil sinkron dari Threads |
| `settings.json` | semua angka pengiriman, diedit dari panel |
| `send.py` | pengirim, dipanggil workflow |
| `discover.py` | pencari target dan resolver grup diskusi |
| `login.py` | sekali jalan di komputer sendiri, keluar session string |
