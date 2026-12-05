#!/usr/bin/env python3
"""Kirim satu template promo acak ke sebagian target Telegram.

Dijalankan dari GitHub Actions tiap 30 menit. Setiap run cuma ngirim beberapa
pesan lalu keluar, jadi tidak butuh proses yang hidup terus.

Aturan yang dipaksa di sini:
  - satu target minimal MIN_GAP_DAYS hari sekali
  - maksimal MAX_PER_RUN pesan per run, DAILY_CAP per hari
  - template tidak diulang sebelum RECENT_WINDOW pesan terakhir
  - jeda acak antar pesan, FloodWait dituruti bukan dilawan
  - kalau kill switch mati, keluar tanpa ngirim apa pun
"""

import asyncio
import json
import os
import random
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

from telethon import TelegramClient, errors, functions
from telethon.sessions import StringSession
from telethon.tl.types import Channel

BASE = Path(__file__).resolve().parent
SITE = "https://arkprem.web.id"

DRY_RUN = os.getenv("TG_DRY_RUN") == "1"
MAX_PER_RUN = int(os.getenv("TG_MAX_PER_RUN", "3"))
DAILY_CAP = int(os.getenv("TG_DAILY_CAP", "25"))
MIN_GAP_DAYS = float(os.getenv("TG_MIN_GAP_DAYS", "2"))
RECENT_WINDOW = 5
GAP_MIN, GAP_MAX = 45, 180
MAX_WAIT = 300


def load(name, default):
    path = BASE / name
    if not path.exists():
        return default
    return json.loads(path.read_text(encoding="utf-8"))


def save(name, data):
    (BASE / name).write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def utcnow():
    return datetime.now(timezone.utc)


def parse_ts(value):
    if not value:
        return None
    try:
        return datetime.fromisoformat(value)
    except ValueError:
        return None


def pick_template(templates, recent):
    fresh = [t for t in templates if t not in recent] or templates
    return random.choice(fresh)


async def resolve_target(client, username):
    """Balikin entity tempat pesan boleh dikirim, atau None plus alasan."""
    entity = await client.get_entity(username)
    if isinstance(entity, Channel) and entity.broadcast and not entity.megagroup:
        full = await client(functions.channels.GetFullChannelRequest(entity))
        linked = full.full_chat.linked_chat_id
        if not linked:
            return None, "channel tanpa grup diskusi"
        entity = await client.get_entity(linked)
    if isinstance(entity, Channel) and not entity.megagroup:
        return None, "bukan grup"
    return entity, "ok"


async def main():
    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    if not (api_id and api_hash and session):
        print("kredensial TG_API_ID / TG_API_HASH / TG_SESSION belum diset")
        return 1

    state = load("state.json", {"enabled": True, "recent_templates": [], "daily": {}, "targets": {}})
    targets = load("targets.json", {"targets": []})["targets"]
    templates = load("templates.json", {"templates": []})["templates"]

    if not state.get("enabled", True):
        print("kill switch mati (state.enabled=false), tidak ngirim apa pun")
        return 0

    today = utcnow().strftime("%Y-%m-%d")
    sent_today = state.get("daily", {}).get(today, 0)
    if sent_today >= DAILY_CAP:
        print(f"batas harian {DAILY_CAP} sudah kepakai ({sent_today}), berhenti")
        return 0

    budget = min(MAX_PER_RUN, DAILY_CAP - sent_today)
    cutoff = utcnow() - timedelta(days=MIN_GAP_DAYS)

    queue = []
    for t in targets:
        if not t.get("enabled", True):
            continue
        meta = state.setdefault("targets", {}).get(t["username"], {})
        last = parse_ts(meta.get("last_sent"))
        if last and last > cutoff:
            continue
        queue.append(t)

    if not queue:
        print("tidak ada target yang cooldown-nya lewat")
        return 0

    random.shuffle(queue)
    queue = queue[:budget]

    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    sent = 0
    for target in queue:
        username = target["username"]
        meta = state["targets"].setdefault(username, {})
        try:
            entity, reason = await resolve_target(client, username)
        except errors.FloodWaitError as e:
            print(f"floodwait {e.seconds}s saat resolve {username}, berhenti run ini")
            save("state.json", state)
            await client.disconnect()
            return 0
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"lewati @{username}: {meta['last_error']}")
            continue

        if entity is None:
            meta["last_error"] = reason
            meta["skip_reason"] = reason
            print(f"lewati @{username}: {reason}")
            continue

        text = pick_template(templates, state.get("recent_templates", []))
        text = text.replace("{link}", f"{SITE}/?ref=tg_{username.lower()}")

        if DRY_RUN:
            print(f"[dry] @{username} -> {text[:70]}...")
            sent += 1
            continue

        try:
            async with client.action(entity, "typing"):
                await asyncio.sleep(random.uniform(4, 12))
            await client.send_message(entity, text, link_preview=False)
        except errors.FloodWaitError as e:
            wait = min(e.seconds, MAX_WAIT)
            print(f"floodwait {e.seconds}s di @{username}, tidur {wait}s lalu berhenti")
            save("state.json", state)
            await asyncio.sleep(wait)
            await client.disconnect()
            return 0
        except errors.ChatWriteForbiddenError:
            meta["last_error"] = "tidak boleh kirim di grup ini"
            meta["skip_reason"] = "write_forbidden"
            print(f"@{username} menolak pesan, target ditandai")
            continue
        except errors.SlowModeWaitError as e:
            meta["last_error"] = f"slow mode {e.seconds}s"
            print(f"@{username} slow mode {e.seconds}s, lewati")
            continue
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"gagal ke @{username}: {meta['last_error']}")
            continue

        sent += 1
        meta.pop("skip_reason", None)
        meta["last_sent"] = utcnow().isoformat()
        meta["sends"] = int(meta.get("sends", 0)) + 1
        state.setdefault("recent_templates", []).append(text)
        state["recent_templates"] = state["recent_templates"][-RECENT_WINDOW:]
        state.setdefault("daily", {})[today] = sent_today + sent
        print(f"terkirim @{username}")

        if sent < len(queue):
            await asyncio.sleep(random.uniform(GAP_MIN, GAP_MAX))

    state.setdefault("daily", {})[today] = sent_today + sent
    save("state.json", state)
    await client.disconnect()
    print(f"selesai, {sent} pesan terkirim")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
