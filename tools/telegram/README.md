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
   | variable | `TG_ENABLED` | `1` untuk nyalain, kosongkan untuk matiin |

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
- kalau ada gambar di `images/`, tiap grup dapat gambar acak. kalau kosong, jalan pakai teks
- link otomatis jadi `https://arkprem.web.id/?ref=tg_<username>`, jadi tiap grup punya jejak klik sendiri
- jeda antar pesan 45 sampai 180 detik, bukan burst
- `FloodWait` dituruti: tidur sesuai permintaan Telegram, run berhenti, state disimpan
- grup yang menolak pesan (`ChatWriteForbidden`) ditandai di state, bukan dicoba terus

## tangga pengiriman

Jumlah pesan per run tidak tetap. Mulai dari 2, naik satu setiap 3 hari tanpa FloodWait, turun satu setiap kena FloodWait. Plafonnya 10 per run, artinya maksimal 40 pesan sehari.

| level | per run | per hari | 82 target selesai dalam |
|---|---|---|---|
| 0 | 2 | 8 | sekitar 20 hari |
| 2 | 4 | 16 | sekitar 10 hari |
| 4 | 6 | 24 | sekitar 7 hari |
| 8 | 10 | 40 | sekitar 4 hari |

Tangga ini sengaja pelan. Akun baru yang nembak 40 grup dalam semenit hampir pasti kena batasi, dan begitu kena, semua target hilang sekaligus. Plafon bisa diubah lewat `TG_MAX_PER_RUN` dan `TG_DAILY_CAP` di workflow.

## kapan jalan

Empat kali sehari, jam 08:00, 12:00, 16:00, dan 20:00 WIB, sama seperti slot scheduler arkprem. Cron di workflow pakai UTC, jadi tertulis `0 1,5,9,13 * * *`.

Jatah per run diatur tangga di atas. Dengan 82 target, level 0 butuh sekitar 20 hari buat nyentuh semua grup sekali, dan makin cepat seiring level naik. Kalau lo mau lebih cepat sekarang juga, naikkan `TG_MAX_PER_RUN`, tapi risikonya ikut naik.

GitHub sering telat beberapa menit dari jam yang tertulis. Wajar, jangan dianggap gagal.

Satu hal yang perlu diingat: workflow terjadwal dimatikan GitHub sendiri kalau repo ga ada aktivitas 60 hari. Commit state tiap run sebenarnya bikin repo tetap aktif, jadi ini jarang kejadian. Kalau suatu saat berhenti, buka tab Actions dan aktifkan ulang.

## tes dulu sebelum nyala

Di tab Actions, pilih `Telegram promo sender`, klik `Run workflow`, biarkan `dry_run` tercentang. Run itu cuma mencetak target dan teks yang bakal dikirim, tanpa ngirim apa pun, dan tetap jalan walaupun `TG_ENABLED` belum diset.

Kalau daftar target dan teksnya sudah masuk akal, baru isi `TG_ENABLED` dengan `1`.

## soal join grup

Grup diskusi publik hampir selalu menuntut lo jadi anggota dulu sebelum bisa kirim. Karena itu ada dua pilihan:

- **manual** (default): lo join sendiri grup yang mau dipakai. pengirim langsung kirim ke yang sudah lo ikuti, dan target lain gagal dengan tanda `write_forbidden`.
- **otomatis**: set `TG_AUTOJOIN` jadi `1` di workflow. pengirim akan join sendiri ke grup sebelum kirim, maksimal `TG_MAX_JOIN` grup per run, dengan jeda 6 sampai 15 detik setelah join.

Join otomatis itu sinyal yang lebih keras ke Telegram daripada cuma kirim. Nyalakan setelah akun lo kelihatan sehat beberapa hari, dan jangan naikkan `TG_MAX_JOIN` lebih dari 5.

## matiin

Tiga cara, dari paling cepat:

1. set variable `TG_ENABLED` jadi kosong di repo
2. ubah `"enabled": true` jadi `false` di `state.json`, commit
3. matikan workflow-nya di tab Actions

## yang perlu dipahami soal risiko

Ini nyebar promo dari akun Telegram biasa ke banyak grup publik. Telegram membatasi pola begini, dan batasnya tidak diumumkan. Yang bikin akun kena: burst, teks identik berulang, link di setiap pesan, dan laporan dari admin grup.

Pengaman yang sudah dipasang: 15 template berbeda, cooldown per grup, batas harian, jeda acak, dan floodwait dituruti. **Tidak ada setting yang bikin risikonya nol.** Kalau akun kena batasi, jangan login pakai nomor lain dari IP yang sama, karena ini bisa nyeret akun lain.

## file

| file | isi |
|---|---|
| `images/` | gambar promo, dipakai acak per grup. upload lewat panel |
| `templates.json` | 15 teks promo, token `{link}` diganti otomatis |
| `targets.json` | daftar username target dan status enabled |
| `state.json` | cooldown per target, hitungan harian, riwayat template. Di-commit balik oleh workflow |
| `send.py` | pengirim, dipanggil workflow |
| `discover.py` | pencari target dan resolver grup diskusi |
| `login.py` | sekali jalan di komputer sendiri, keluar session string |
