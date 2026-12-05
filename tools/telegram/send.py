#!/usr/bin/env python3
"""Kirim promo Telegram mengikuti jadwal yang sama dengan Threads.

Katalog diambil dari campaign.json yang dibuat panel admin: 30 teks, 15 buyer
dan 15 reseller, plus daftar gambar dari Threads. Kalau campaign.json belum ada,
script berhenti dan nyuruh sinkron dari panel.

Slot dan jenis teks:
  08:00 reseller   12:00 buyer   16:00 reseller   20:00 buyer

Tiap grup punya kursor sendiri per slot, jadi teks dan gambar bergiliran rapi,
bukan acak dan bukan dobel. Satu grup maksimal sekali per slot per hari.
"""

import asyncio
import hashlib
import json
import os
import random
import sys
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

from telethon import TelegramClient, errors, functions
from telethon.sessions import StringSession
from telethon.tl.types import Channel

BASE = Path(__file__).resolve().parent
IMAGE_CACHE = BASE / ".imagecache"
SITE = "https://arkprem.web.id"
WIB = timezone(timedelta(hours=7))

DRY_RUN = os.getenv("TG_DRY_RUN") == "1"
MAX_WAIT = 300
USER_AGENT = "Mozilla/5.0 (compatible; arkprem-scheduler/1.0)"

DEFAULT_SLOTS = {"08:00": "reseller", "12:00": "buyer", "16:00": "reseller", "20:00": "buyer"}
DEFAULT_GAP = [40, 150]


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


def pick_slot(slots):
    """Slot jadwal yang sedang berlaku, atau slot berikutnya kalau di luar jam."""
    now = datetime.now(WIB)
    current = now.strftime("%H:00")
    if current in slots:
        return current, now.strftime("%Y-%m-%d")
    for slot in sorted(slots):
        if slot > current:
            return slot, now.strftime("%Y-%m-%d")
    return sorted(slots)[0], (now + timedelta(days=1)).strftime("%Y-%m-%d")


def plan_ramp(state, base, step, ceiling, ramp_days):
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": "", "floods": 0})
    ramp.setdefault("level", 0)
    ramp.setdefault("floods", 0)
    last_bump = parse_ts(ramp.get("last_bump")) or utcnow()
    if ramp["level"] < 30 and (utcnow() - last_bump) >= timedelta(days=ramp_days):
        if int(ramp.get("floods", 0)) == 0:
            ramp["level"] += 1
        ramp["last_bump"] = utcnow().isoformat()
        ramp["floods"] = 0
    return min(ceiling, base + step * int(ramp["level"]))


def note_flood(state):
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": "", "floods": 0})
    ramp["level"] = max(0, int(ramp.get("level", 0)) - 1)
    ramp["floods"] = int(ramp.get("floods", 0)) + 1
    ramp["last_bump"] = utcnow().isoformat()


def slot_pool(campaign, slot, slots):
    """Teks dan gambar untuk satu slot, wajib dari campaign.json."""
    kind = slots.get(slot, "buyer")
    block = (campaign.get("slots") or {}).get(slot) or {}
    texts = [t for t in (block.get("texts") or []) if isinstance(t, str) and t.strip()]
    images = [i for i in (block.get("images") or []) if isinstance(i, str) and i.strip()]
    if not texts:
        raise SystemExit(f"slot {slot} kosong di campaign.json, klik Sinkron katalog dari Threads di panel")
    return kind, texts, images


def image_path(url):
    """Unduh gambar sekali ke cache lokal, balikin path-nya."""
    if not url:
        return None
    if not url.lower().startswith(("http://", "https://")):
        return None
    IMAGE_CACHE.mkdir(exist_ok=True)
    name = hashlib.sha1(url.encode()).hexdigest()[:16] + ".img"
    target = IMAGE_CACHE / name
    if target.exists() and target.stat().st_size > 0:
        return target
    try:
        request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
        with urllib.request.urlopen(request, timeout=25) as response:
            data = response.read()
        if not data:
            return None
        target.write_bytes(data)
        return target
    except Exception as e:
        print(f"  gambar dilewati: {type(e).__name__}")
        return None


async def resolve_target(client, username):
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
        await asyncio.sleep(random.uniform(3, 9))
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

    state = load("state.json", {"enabled": True, "daily": {}, "targets": {}})
    targets = load("targets.json", {"targets": []})["targets"]
    campaign = load("campaign.json", {})
    settings = load("settings.json", {})
    slots = settings.get("slots") or DEFAULT_SLOTS
    autojoin = bool(settings.get("autojoin", True))
    max_join = int(settings.get("max_join", 10))
    per_run_max = int(settings.get("per_run_max", 48))
    daily_cap = int(settings.get("daily_cap", 192))
    base = int(settings.get("base_per_run", 8))
    step = int(settings.get("step_per_run", 8))
    ramp_days = int(settings.get("ramp_days", 1))
    gap_pair = settings.get("gap_seconds") or DEFAULT_GAP
    gap_min, gap_max = int(gap_pair[0]), int(gap_pair[1])

    if not bool(settings.get("enabled", state.get("enabled", True))):
        print("kill switch mati (settings.enabled=false), tidak ngirim apa pun")
        return 0

    slot, day = pick_slot(slots)
    kind, texts, images = slot_pool(campaign, slot, slots)
    if not texts:
        print("katalog kosong, klik Sinkron katalog dari Threads di panel")
        return 1

    per_run = plan_ramp(state, base, step, per_run_max, ramp_days)
    sent_today = int(state.get("daily", {}).get(day, 0))
    daily_ceiling = min(daily_cap, per_run * len(slots))
    if sent_today >= daily_ceiling:
        save("state.json", state)
        print(f"batas harian {daily_ceiling} sudah kepakai ({sent_today}), berhenti")
        return 0

    done = state.setdefault("slots", {}).setdefault(slot, {})
    cursors = state.setdefault("cursors", {}).setdefault(slot, {})

    queue = []
    for target in targets:
        username = target["username"]
        if not target.get("enabled", True):
            continue
        if (done.get(username) or {}).get("date") == day:
            continue
        queue.append(target)

    if not queue:
        save("state.json", state)
        print(f"slot {slot} ({kind}) sudah selesai untuk semua target hari ini")
        return 0

    # yang paling lama tidak dapat giliran dikirim duluan, biar tidak ada grup
    # yang kena empat kali sementara grup lain nol
    def urutan(target):
        meta = state.get("targets", {}).get(target["username"], {})
        terakhir = parse_ts(meta.get("last_sent"))
        return (
            terakhir.timestamp() if terakhir else 0,
            int(meta.get("sends", 0)),
        )

    queue.sort(key=urutan)
    queue = queue[: min(per_run, daily_ceiling - sent_today)]
    print(f"slot {slot} ({kind}): {len(texts)} teks, {len(images)} gambar, kirim ke {len(queue)} dari {len(targets)} target")

    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    sent = 0
    joins = 0
    for target in queue:
        username = target["username"]
        meta = state.setdefault("targets", {}).setdefault(username, {})
        try:
            entity, reason = await resolve_target(client, username)
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            print(f"floodwait {e.seconds}s saat resolve {username}, berhenti")
            await client.disconnect()
            return 0
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            continue

        if entity is None:
            meta["last_error"] = reason
            meta["skip_reason"] = reason
            continue

        if autojoin and joins < max_join and isinstance(entity, Channel):
            try:
                await client(functions.channels.JoinChannelRequest(entity))
                joins += 1
                await asyncio.sleep(random.uniform(5, 12))
            except errors.UserAlreadyParticipantError:
                pass
            except errors.FloodWaitError as e:
                note_flood(state)
                save("state.json", state)
                print(f"floodwait {e.seconds}s saat join {username}, berhenti")
                await client.disconnect()
                return 0
            except Exception as e:
                meta["last_error"] = f"join gagal: {type(e).__name__}"[:180]

        index = int(cursors.get(username, 0))
        text = texts[index % len(texts)]
        text = text.replace("{link}", f"{SITE}/?ref=tg_{username.lower()}")
        image = image_path(images[index % len(images)]) if images else None

        if DRY_RUN:
            print(f"[dry] {slot} {kind} @{username} teks#{index % len(texts) + 1} gambar={'ada' if image else 'tidak ada'}")
            sent += 1
            continue

        try:
            await deliver(client, entity, text, image)
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            wait = min(e.seconds, MAX_WAIT)
            print(f"floodwait {e.seconds}s di {username}, tidur {wait}s lalu berhenti")
            await asyncio.sleep(wait)
            await client.disconnect()
            return 0
        except (errors.ChatWriteForbiddenError, errors.ChannelPrivateError):
            meta["last_error"] = "tidak boleh kirim di grup ini"
            meta["skip_reason"] = "write_forbidden"
            continue
        except errors.SlowModeWaitError as e:
            meta["last_error"] = f"slow mode {e.seconds}s"
            continue
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            continue

        sent += 1
        meta.pop("skip_reason", None)
        meta["last_sent"] = utcnow().isoformat()
        meta["sends"] = int(meta.get("sends", 0)) + 1
        cursors[username] = index + 1
        done[username] = {"date": day, "at": utcnow().isoformat()}
        state.setdefault("daily", {})[day] = sent_today + sent
        print(f"terkirim {slot} {kind} -> @{username} (teks {index % len(texts) + 1})")

        if sent < len(queue):
            await asyncio.sleep(random.uniform(gap_min, gap_max))

    state.setdefault("daily", {})[day] = sent_today + sent
    save("state.json", state)
    await client.disconnect()
    print(f"selesai: {sent} pesan, {joins} join, jatah slot berikutnya {per_run}")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
