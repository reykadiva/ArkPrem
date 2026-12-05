#!/usr/bin/env python3
"""Pantau DM terus-terusan dari komputer sendiri, tanpa GitHub Actions.

Dipakai kalau mau balasan cepat dan tidak mau makan kuota menit Actions.
Script ini jalan terus di jendela terminal, tiap N detik memanggil reply.py
sekali. Tutup jendelanya berarti berhenti.

    watch.cmd            jeda 30 detik
    watch.cmd 60         jeda 60 detik

Butuh session sendiri, karena session di GitHub secret tidak bisa dibaca.
Jalankan login.cmd sekali, lalu set TG_API_ID, TG_API_HASH, TG_SESSION di
jendela yang sama sebelum menjalankan watch.cmd.
"""

import subprocess
import sys
import time
from datetime import datetime
from pathlib import Path

BASE = Path(__file__).resolve().parent
VENV_PY = BASE / ".venv" / "Scripts" / "python.exe"
PYTHON = VENV_PY if VENV_PY.exists() else Path(sys.executable)


def log(text):
    print(f"[{datetime.now().strftime('%H:%M:%S')}] {text}", flush=True)


def main():
    jeda = int(sys.argv[1]) if len(sys.argv) > 1 else 30
    log(f"pantau DM mulai, jeda {jeda} detik. tutup jendela ini buat berhenti")
    while True:
        try:
            hasil = subprocess.run(
                [str(PYTHON), str(BASE / "reply.py")],
                capture_output=True,
                text=True,
                timeout=180,
            )
            for baris in (hasil.stdout or "").splitlines():
                if any(k in baris for k in ("dibalas", "dimatikan", "belum diset", "floodwait")):
                    log(baris.strip())
            if hasil.returncode != 0:
                log(f"reply.py keluar dengan kode {hasil.returncode}")
        except subprocess.TimeoutExpired:
            log("reply.py kelamaan, putaran ini dilewati")
        except KeyboardInterrupt:
            log("dihentikan")
            return 0
        except Exception as e:
            log(f"error: {type(e).__name__}: {e}")
        try:
            time.sleep(jeda)
        except KeyboardInterrupt:
            log("dihentikan")
            return 0


if __name__ == "__main__":
    sys.exit(main())
