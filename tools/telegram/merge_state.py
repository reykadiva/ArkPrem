#!/usr/bin/env python3
"""Gabungkan file hasil run dengan versi yang sudah ada di remote.

Beberapa workflow menyentuh file yang sama. Kalau file ditimpa utuh, hasil run
lain ikut hilang, misalnya daftar grup yang baru di-join promo terhapus oleh
run balas DM. Di sini versi remote dipakai sebagai dasar, lalu hanya kunci milik
workflow ini yang diambil dari versi lokal.

HEAD harus sudah digeser ke origin/main oleh save.sh sebelum skrip ini jalan.

Pakai:
    merge_state.py kunci tools/telegram/state.json promo targets slots
    merge_state.py daftar tools/telegram/targets.json username
"""

import json
import subprocess
import sys
from pathlib import Path


def baca_remote(path):
    try:
        hasil = subprocess.run(
            ["git", "show", f"HEAD:{path}"],
            capture_output=True,
            check=True,
        )
    except (subprocess.CalledProcessError, FileNotFoundError):
        return None
    try:
        return json.loads(hasil.stdout.decode("utf-8"))
    except json.JSONDecodeError:
        return None


def tulis(path, data):
    Path(path).write_text(
        json.dumps(data, indent=1, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )


def gabung_dalam(dasar, baru):
    """Gabung rekursif. Nilai dari run ini menang, kunci yang cuma ada di remote tetap hidup.

    Contoh: run promo tidak menyentuh checked_at milik pemindai grup, jadi nilai
    itu harus selamat, sementara last_sent dari run promo harus dipakai.
    """
    if isinstance(dasar, dict) and isinstance(baru, dict):
        hasil = dict(dasar)
        for kunci_baru, isi in baru.items():
            hasil[kunci_baru] = gabung_dalam(dasar.get(kunci_baru), isi)
        return hasil
    return baru


def kunci(path, nama_kunci):
    lokal = json.loads(Path(path).read_text(encoding="utf-8"))
    remote = baca_remote(path)
    if not isinstance(remote, dict):
        return 0
    dipakai = []
    for nama in nama_kunci:
        if nama in lokal:
            remote[nama] = gabung_dalam(remote.get(nama), lokal[nama])
            dipakai.append(nama)
    tulis(path, remote)
    print(f"gabung {path}: kunci dari run ini = {', '.join(dipakai) or '-'}")
    return 0


def dibuang():
    """Username yang sudah dipastikan mati, dari state.json di folder kerja."""
    try:
        state = json.loads(Path("tools/telegram/state.json").read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return set()
    sisa = state.get("removed")
    if not isinstance(sisa, dict):
        return set()
    return {str(k).strip().lower() for k in sisa}


def daftar(path, field):
    lokal = json.loads(Path(path).read_text(encoding="utf-8"))
    remote = baca_remote(path)
    if not isinstance(remote, dict):
        return 0
    lokal_baris = lokal.get(field) if isinstance(lokal.get(field), list) else []
    remote_baris = remote.get(field) if isinstance(remote.get(field), list) else []
    mati = dibuang()

    hasil = []
    terlihat = set()
    for baris in lokal_baris + remote_baris:
        if not isinstance(baris, dict):
            continue
        nama = str(baris.get("username") or "").strip().lower()
        if nama == "" or nama in terlihat or nama in mati:
            continue
        terlihat.add(nama)
        hasil.append(baris)

    gabung = dict(remote)
    gabung.update({k: v for k, v in lokal.items() if k != field})
    gabung[field] = hasil
    tulis(path, gabung)
    print(
        f"gabung {path}: {len(lokal_baris)} lokal + {len(remote_baris)} remote "
        f"= {len(hasil)} baris ({len(mati)} yang mati dibuang)"
    )
    return 0


def main():
    if len(sys.argv) < 4:
        print("pakai: merge_state.py kunci|daftar <file> <argumen...>")
        return 2
    mode, path = sys.argv[1], sys.argv[2]
    sisa = sys.argv[3:]
    if mode == "kunci":
        return kunci(path, sisa)
    if mode == "daftar":
        return daftar(path, sisa[0])
    print(f"mode tidak dikenal: {mode}")
    return 2


if __name__ == "__main__":
    sys.exit(main())
