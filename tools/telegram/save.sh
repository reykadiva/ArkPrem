#!/usr/bin/env bash
# Simpan file hasil run ke repo tanpa kalah balapan dan tanpa saling menimpa.
#
# Beberapa workflow jalan bersamaan dan semuanya menulis state.json, jadi
# "git push" biasa sering ditolak dan hasil run hilang. Di sini: tarik kondisi
# remote terbaru, gabungkan file yang dipakai bersama, tempel perubahan kita di
# atasnya, lalu push. Ditolak lagi? ulangi.
#
# Pakai:
#   save.sh <pesan commit> <file> [file...]
#
# File yang digabung otomatis kalau ada di daftar file:
#   tools/telegram/state.json    kunci dari STATE_KEYS
#   tools/telegram/targets.json  daftar digabung per username

set -u

MSG="${1:-chore(telegram): update state}"
shift || true

if [ "$#" -eq 0 ]; then
    echo "tidak ada file yang ditunjuk"
    exit 0
fi

STATE_KEYS="${STATE_KEYS:-}"

git config user.name "arkprem-bot"
git config user.email "bot@arkprem.web.id"

gabung() {
    for f in "$@"; do
        case "$f" in
            tools/telegram/state.json)
                if [ -n "$STATE_KEYS" ] && [ -f "$f" ]; then
                    python3 tools/telegram/merge_state.py kunci "$f" $STATE_KEYS || true
                fi
                ;;
            tools/telegram/targets.json)
                if [ -f "$f" ]; then
                    python3 tools/telegram/merge_state.py daftar "$f" username || true
                fi
                ;;
        esac
    done
}

for i in 1 2 3 4 5; do
    if ! git fetch --quiet origin main; then
        sleep $((i * 2))
        continue
    fi
    git reset --quiet --mixed origin/main
    gabung "$@"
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
