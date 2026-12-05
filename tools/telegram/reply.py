#!/usr/bin/env python3
"""Balas otomatis DM yang masuk ke akun promo.

Akun burner ini cuma buat sebarkabar promo, jadi tiap ada yang chat pribadi,
dia jawab satu kali dengan teks yang diatur di panel, lalu percakapan ditandai
sudah dibaca. Admin tetap di WA dan Telegram utama.

Jalan tiap 10 menit dari GitHub Actions, tidak perlu proses yang hidup terus.
Batasan yang dipaksa di sini:
  - cuma chat pribadi, bukan grup atau channel
  - bot dilewati, biar tidak ada balas-balasan
  - satu orang maksimal sekali per cooldown_hours
  - pesan yang masuk sebelum fitur ini dinyalakan tidak dibalas
"""

import asyncio
import json
import os
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

from telethon import TelegramClient, errors
from telethon.sessions import StringSession
from telethon.tl.types import User

BASE = Path(__file__).resolve().parent
WIB = timezone(timedelta(hours=7))

DEFAULT_TEXT = (
    "Untuk info pendaftaran reseller atau pertanyaan terkait arkprem.web.id "
    "bisa langsung menghubungi admin di\n\n"
    "WA 085267900655 (fast respon)\n"
    "Telegram @reykadiva"
)


def load(name, default):
    path = BASE / name
    if not path.exists():
        return default
    return json.loads(path.read_text(encoding="utf-8"))


def save(name, data):
    (BASE / name).write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def parse_ts(value):
    if not value:
        return None
    try:
        return datetime.fromisoformat(value)
    except (TypeError, ValueError):
        return None


async def main():
    settings = load("settings.json", {})
    config = settings.get("autoreply") or {}
    if not bool(config.get("enabled", False)):
        print("balas otomatis dimatikan di panel")
        return 0

    text = (config.get("text") or DEFAULT_TEXT).strip()
    cooldown = timedelta(hours=max(1, int(config.get("cooldown_hours", 12))))
    max_per_run = max(1, int(config.get("max_per_run", 20)))
    dialogs_limit = max(20, int(config.get("dialogs_limit", 150)))

    state = load("state.json", {})
    if not isinstance(state.get("replies"), dict):
        state["replies"] = {}
    replies = state["replies"]
    jejak = parse_ts(replies.get("_last_run"))
    if jejak is None or (datetime.now(timezone.utc) - jejak) > timedelta(minutes=55):
        replies["_last_run"] = datetime.now(timezone.utc).isoformat()
        save("state.json", state)

    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    if not (api_id and api_hash and session):
        print("kredensial belum lengkap:", end=" ")
        print(f"api_id={bool(api_id)} api_hash={bool(api_hash)} session={bool(session)}")
        return 1
    started = parse_ts(replies.get("_started_at"))
    if started is None:
        replies["_started_at"] = (datetime.now(timezone.utc) - timedelta(hours=6)).isoformat()
        started = parse_ts(replies["_started_at"])
        save("state.json", state)
        print("patokan awal dipasang 6 jam ke belakang")

    print(f"balas otomatis nyala, periksa {dialogs_limit} chat terakhir")
    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    terkirim = 0
    dilewati = 0
    diperiksa = 0
    try:
        dialogs = await client.get_dialogs(limit=dialogs_limit)
        for dialog in dialogs:
            if terkirim >= max_per_run:
                break
            entity = dialog.entity
            if not isinstance(entity, User) or entity.bot or entity.is_self:
                continue
            key = str(entity.id)
            catatan = replies.get(key) or {}
            terakhir = parse_ts(catatan.get("at"))
            if terakhir and (datetime.now(timezone.utc) - terakhir) < cooldown:
                dilewati += 1
                continue

            pesan_terakhir = dialog.message
            if pesan_terakhir is None or pesan_terakhir.out:
                continue
            if pesan_terakhir.id <= int(catatan.get("last_id", 0)):
                continue
            if pesan_terakhir.date < started:
                continue

            diperiksa += 1

            try:
                await client.send_message(entity, text, link_preview=False)
            except errors.FloodWaitError as e:
                print(f"floodwait {e.seconds}s, berhenti rapi")
                break
            except Exception as e:
                print(f"gagal balas @{getattr(entity, 'username', entity.id)}: {type(e).__name__}")
                continue

            await client.send_read_acknowledge(entity)
            replies[key] = {
                "at": datetime.now(timezone.utc).isoformat(),
                "last_id": pesan_terakhir.id,
                "name": " ".join(filter(None, [entity.first_name, entity.last_name]))[:60],
                "username": getattr(entity, "username", "") or "",
                "count": int(catatan.get("count", 0)) + 1,
            }
            terkirim += 1
            nama = replies[key]["username"] or replies[key]["name"] or key
            print(f"dibalas: {nama}")
            save("state.json", state)
            await asyncio.sleep(3)
    finally:
        await client.disconnect()

    save("state.json", state)
    print(f"selesai: {diperiksa} kandidat, {terkirim} dibalas, {dilewati} masih cooldown")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
