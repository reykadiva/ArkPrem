# Telegram promo sender

Userbot yang ngirim satu dari 15 template promo ke grup diskusi publik, jalan dari GitHub Actions tiap 30 menit.

Bot token Telegram **tidak** dipakai di sini. Bot tidak bisa join grup orang dan tidak bisa kirim ke chat yang bukan miliknya, jadi yang dipakai adalah session akun biasa (MTProto). Artinya: pakai akun burner dulu, bukan akun utama.

## sekali setup

1. Bikin akun Telegram baru khusus buat ini. Jangan pakai nomor akun utama.
2. Buka `my.telegram.org/apps` pakai nomor akun baru itu, bikin app, catat `api_id` dan `api_hash`.
3. Di komputer sendiri:

   ```
   cd tools/telegram
   pip install -r requirements.txt
   export TG_API_ID=... TG_API_HASH=...      # Windows: set TG_API_ID=...
   python login.py
   ```

   Masukkan nomor, kode OTP, dan password 2FA kalau ada. Skrip mencetak satu baris session string.

4. Di repo GitHub, set:

   | jenis | nama | isi |
   |---|---|---|
   | secret | `TG_API_ID` | angka dari my.telegram.org |
   | secret | `TG_API_HASH` | string dari my.telegram.org |
   | secret | `TG_SESSION` | baris panjang hasil `login.py` |
   | variable | `TG_ENABLED` | `1` untuk nyalain, kosongkan untuk matiin |

5. Commit dan push. Workflow `Telegram promo sender` langsung jalan tiap 30 menit.

Session string dan OTP **jangan pernah** masuk repo atau chat. `tools/` sudah dikecualikan dari deploy FTP, jadi isinya tidak pernah nyampe ke public_html.

## nambah target

```
python discover.py search "akun premium" "netflix murah" "promosi grup"
python discover.py resolve
```

`search` pakai pencarian global Telegram lewat MTProto, hasilnya stabil, beda sama otomasi UI browser. `resolve` ngecek tiap target apakah bentuknya channel (dicari grup diskusinya) atau grup langsung, hasilnya disimpan di `state.json`.

Target juga bisa ditambah manual di `targets.json`. `enabled: false` bikin satu target dilewati tanpa dihapus.

## cara kerja pengirimnya

- satu target minimal 2 hari sekali, maksimal 3 pesan per run, 25 pesan per hari
- template dipilih acak dan tidak diulang sebelum 5 pesan terakhir lewat
- link otomatis jadi `https://arkprem.web.id/?ref=tg_<username>`, jadi tiap grup punya jejak klik sendiri
- jeda antar pesan 45 sampai 180 detik, bukan burst
- `FloodWait` dituruti: tidur sesuai permintaan Telegram, run berhenti, state disimpan
- grup yang menolak pesan (`ChatWriteForbidden`) ditandai di state, bukan dicoba terus

## tes dulu sebelum nyala

Di tab Actions, pilih `Telegram promo sender`, klik `Run workflow`, biarkan `dry_run` tercentang. Run itu cuma mencetak target dan teks yang bakal dikirim, tanpa ngirim apa pun, dan tetap jalan walaupun `TG_ENABLED` belum diset.

Kalau daftar target dan teksnya sudah masuk akal, baru isi `TG_ENABLED` dengan `1`.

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
| `templates.json` | 15 teks promo, token `{link}` diganti otomatis |
| `targets.json` | daftar username target dan status enabled |
| `state.json` | cooldown per target, hitungan harian, riwayat template. Di-commit balik oleh workflow |
| `send.py` | pengirim, dipanggil workflow |
| `discover.py` | pencari target dan resolver grup diskusi |
| `login.py` | sekali jalan di komputer sendiri, keluar session string |
