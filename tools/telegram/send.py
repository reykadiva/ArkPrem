#!/usr/bin/env python3
"""Kirim satu template promo acak ke sebagian target Telegram.

Dijalankan dari GitHub Actions empat kali sehari. Setiap run cuma ngirim
beberapa pesan lalu keluar, jadi tidak butuh proses yang hidup terus.

Jumlah pesan per run naik pelan-pelan lewat tangga di state.json: mulai 2,
naik satu setiap 3 hari tanpa FloodWait, turun satu kalau kena FloodWait.

Aturan lain yang dipaksa di sini:
  - satu target minimal MIN_GAP_DAYS hari sekali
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
IMAGES = BASE / "images"
SITE = "https://arkprem.web.id"

DRY_RUN = os.getenv("TG_DRY_RUN") == "1"
AUTOJOIN = os.getenv("TG_AUTOJOIN") == "1"
MAX_JOIN = int(os.getenv("TG_MAX_JOIN", "3"))
PER_RUN_CEILING = int(os.getenv("TG_MAX_PER_RUN", "10"))
DAILY_CEILING = int(os.getenv("TG_DAILY_CAP", "40"))
MIN_GAP_DAYS = float(os.getenv("TG_MIN_GAP_DAYS", "2"))
BASE_PER_RUN = 2
LEVEL_CEILING = 8
RAMP_DAYS = 3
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
    except (TypeError, ValueError):
        return None


def plan_ramp(state):
    """Hitung jatah pesan run ini, lalu simpan perubahan tangga ke state."""
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": utcnow().isoformat(), "floods": 0})
    ramp.setdefault("level", 0)
    ramp.setdefault("floods", 0)
    last_bump = parse_ts(ramp.get("last_bump")) or utcnow()

    if ramp["level"] < LEVEL_CEILING and (utcnow() - last_bump) >= timedelta(days=RAMP_DAYS):
        if ramp.get("floods", 0) == 0:
            ramp["level"] += 1
        ramp["last_bump"] = utcnow().isoformat()
        ramp["floods"] = 0

    per_run = min(PER_RUN_CEILING, BASE_PER_RUN + int(ramp["level"]))
    return per_run


def note_flood(state):
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": utcnow().isoformat(), "floods": 0})
    ramp["level"] = max(0, int(ramp.get("level", 0)) - 1)
    ramp["floods"] = int(ramp.get("floods", 0)) + 1
    ramp["last_bump"] = utcnow().isoformat()


def pick_template(templates, recent):
    fresh = [t for t in templates if t not in recent] or templates
    return random.choice(fresh)


def pick_image():
    if not IMAGES.is_dir():
        return None
    files = sorted(p for p in IMAGES.iterdir() if p.suffix.lower() in {".png", ".jpg", ".jpeg", ".webp"})
    if not files:
        return None
    return random.choice(files)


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


async def deliver(client, entity, text, image):
    async with client.action(entity, "typing"):
        await asyncio.sleep(random.uniform(4, 12))
    if image is not None:
        await client.send_file(entity, str(image), caption=text, link_preview=False)
    else:
        await client.send_message(entity, text, link_preview=False)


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
    if not templates:
        print("templates.json kosong")
        return 1

    today = utcnow().strftime("%Y-%m-%d")
    sent_today = int(state.get("daily", {}).get(today, 0))
    per_run = plan_ramp(state)
    daily_ceiling = min(DAILY_CEILING, per_run * 4)

    if sent_today >= daily_ceiling:
        save("state.json", state)
        print(f"batas harian {daily_ceiling} sudah kepakai, berhenti")
        return 0

    budget = min(per_run, daily_ceiling - sent_today)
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
        save("state.json", state)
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
    joins_used = 0
    for target in queue:
        username = target["username"]
        meta = state["targets"].setdefault(username, {})
        try:
            entity, reason = await resolve_target(client, username)
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            print(f"floodwait {e.seconds}s saat resolve {username}, run berhenti")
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
        image = pick_image()

        if AUTOJOIN and joins_used < MAX_JOIN and isinstance(entity, Channel):
            try:
                await client(functions.channels.JoinChannelRequest(entity))
                joins_used += 1
                meta["joined_at"] = utcnow().isoformat()
                await asyncio.sleep(random.uniform(6, 15))
            except errors.UserAlreadyParticipantError:
                pass
            except errors.FloodWaitError as e:
                note_flood(state)
                save("state.json", state)
                print(f"floodwait {e.seconds}s saat join @{username}, run berhenti")
                await client.disconnect()
                return 0
            except Exception as e:
                meta["last_error"] = f"join gagal: {type(e).__name__}"[:180]
                print(f"join @{username} gagal: {meta['last_error']}, tetap coba kirim")

        if DRY_RUN:
            print(f"[dry] @{username} gambar={image.name if image else 'tidak ada'} teks={text[:60]}...")
            sent += 1
            continue

        try:
            await deliver(client, entity, text, image)
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            wait = min(e.seconds, MAX_WAIT)
            print(f"floodwait {e.seconds}s di @{username}, tidur {wait}s lalu berhenti")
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
    print(f"selesai, {sent} pesan terkirim, jatah run berikutnya {min(PER_RUN_CEILING, BASE_PER_RUN + int(state['ramp']['level']))}")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
