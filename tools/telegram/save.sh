#!/usr/bin/env bash
# Simpan file hasil run ke repo tanpa kalah balapan.
#
# Beberapa workflow jalan bersamaan dan semuanya menulis state.json, jadi
# "git push" biasa sering ditolak karena remote sudah bergerak. Caranya:
# tarik dulu kondisi remote terbaru, lalu tempelkan perubahan kita di atasnya.
# Untuk state.json yang berlaku adalah hasil run paling baru, jadi menang
# terakhir memang yang diinginkan.
#
# Pakai:  save.sh <pesan commit> <file> [file...]

set -u

MSG="${1:-chore(telegram): update state}"
shift || true

if [ "$#" -eq 0 ]; then
    echo "tidak ada file yang ditunjuk"
    exit 0
fi

git config user.name "arkprem-bot"
git config user.email "bot@arkprem.web.id"

for i in 1 2 3 4 5; do
    git fetch --quiet origin main || { sleep $((i * 2)); continue; }
    git reset --quiet --mixed origin/main
    git add -- "$@"
    if git diff --cached --quiet; then
        echo "tidak ada perubahan untuk disimpan"
        exit 0
    fi
    git commit --quiet -m "$MSG"
    if git push --quiet origin HEAD:main; then
        echo "tersimpan di repo (percobaan $i): $MSG"
        exit 0
    fi
    echo "push ditolak, ulangi (percobaan $i/5)"
    sleep $((i * 2))
done

echo "::error::gagal menyimpan hasil setelah 5 percobaan"
exit 1
