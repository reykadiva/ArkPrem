#!/usr/bin/env python3
"""Cari grup baru dan bersihkan grup mati. Jalan tiap 2 jam dari GitHub Actions.

Dua pekerjaan dalam satu run:

1. maintain: cek ulang sebagian target (rotasi), matikan yang tidak bisa
   dikirimi lagi. Ini yang bikin akun yang di-kick atau channel yang tutup
   komentar hilang sendiri dari daftar.
2. discover: pakai pencarian global Telegram untuk cari grup baru, saring
   yang benar-benar bisa dikirimi, tambah maksimal daily_new per hari.

Semua hasil ditulis ke targets.json supaya workflow bisa commit balik.
"""

import asyncio
import json
import os
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

from telethon import TelegramClient, errors, functions
from telethon.sessions import StringSession
from telethon.tl.types import Channel

BASE = Path(__file__).resolve().parent
WIB = timezone(timedelta(hours=7))
USERNAME_OK = set("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_")


def load(name, default):
    path = BASE / name
    if not path.exists():
        return default
    return json.loads(path.read_text(encoding="utf-8"))


def save(name, data):
    (BASE / name).write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


async def bouta(client, username):
    """Balikin (entity, kind, catatan). kind: group, discussion, mati."""
    try:
        entity = await client.get_entity(username)
    except errors.FloodWaitError:
        raise
    except Exception as e:
        return None, "mati", type(e).__name__

    if isinstance(entity, Channel) and entity.megagroup:
        return entity, "group", ""
    if isinstance(entity, Channel) and entity.broadcast:
        try:
            full = await client(functions.channels.GetFullChannelRequest(entity))
        except Exception as e:
            return None, "mati", type(e).__name__
        linked = full.full_chat.linked_chat_id
        if not linked:
            return None, "mati", "tanpa grup diskusi"
        try:
            chat = await client.get_entity(linked)
        except Exception as e:
            return None, "mati", type(e).__name__
        return chat, "discussion", ""
    return None, "mati", "bukan grup"


async def maintain(client, targets, state, limit):
    """Cek ulang sebagian target, matikan yang sudah tidak bisa dipakai."""
    kandidat = [t for t in targets if t.get("enabled", True)]
    catatan = state["targets"]
    kandidat.sort(key=lambda t: str(catatan.get(t["username"], {}).get("checked_at", "")))
    kandidat = kandidat[:limit]
    mati = 0
    for target in kandidat:
        username = target["username"]
        meta = state.setdefault("targets", {}).setdefault(username, {})
        meta["checked_at"] = datetime.now(WIB).isoformat()
        try:
            entity, kind, note = await bouta(client, username)
        except errors.FloodWaitError:
            raise
        if entity is None:
            target["_remove"] = True
            meta["dead"] = True
            meta["skip_reason"] = note or "tidak bisa dipakai"
            state.setdefault("removed", {})[username] = {
                "at": datetime.now(WIB).isoformat(),
                "reason": note or "tidak bisa dipakai",
            }
            mati += 1
            print(f"maintain: @{username} dihapus ({note})")
        await asyncio.sleep(0.5)
    print(f"maintain: {len(kandidat)} dicek, {mati} dimatikan")
    return mati > 0


async def discover(client, targets, state, queries, daily_new):
    hari = datetime.now(WIB).strftime("%Y-%m-%d")
    counter = state.setdefault("discover", {})
    dipakai = int(counter.get(hari, 0))
    sisa = daily_new - dipakai
    if sisa <= 0:
        print(f"discover: kuota {daily_new} grup hari ini sudah kepakai")
        return False

    removed = {str(k).lower() for k in (state.get("removed") or {})}
    dikenal = {str(t["username"]).lower() for t in targets} | removed
    ditambah = 0
    for query in queries:
        if ditambah >= sisa:
            break
        try:
            found = await client(functions.contacts.SearchRequest(q=query, limit=30))
        except errors.FloodWaitError:
            raise
        except Exception as e:
            print(f"discover: query '{query}' gagal {type(e).__name__}")
            continue
        print(f"discover: '{query}' balikin {len(found.chats)} chat")
        for chat in found.chats:
            if ditambah >= sisa:
                break
            username = getattr(chat, "username", None) or ""
            if not username or not set(username) <= USERNAME_OK:
                continue
            if username.lower() in dikenal:
                continue
            entity, kind, note = await bouta(client, username)
            if entity is None:
                continue
            dikenal.add(username.lower())
            targets.append(
                {
                    "username": username,
                    "enabled": True,
                    "note": f"auto {hari} via {query}, {kind}",
                }
            )
            ditambah += 1
            print(f"discover: + @{username} ({kind})")
            await asyncio.sleep(1)
        await asyncio.sleep(2)

    counter[hari] = dipakai + ditambah
    print(f"discover: {ditambah} grup baru, total hari ini {counter[hari]}/{daily_new}")
    return ditambah > 0


async def main():
    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    print(f"python {sys.version.split()[0]}, folder {BASE.name}, commit {os.getenv('GITHUB_SHA', 'lokal')[:7]}")
    print(f"kredensial: api_id={bool(api_id)} api_hash={bool(api_hash)} session={bool(session)}")
    print(f"file: settings={ (BASE / 'settings.json').exists() } targets={ (BASE / 'targets.json').exists() } state={ (BASE / 'state.json').exists() }")
    if not (api_id and api_hash and session):
        print("kredensial TG_API_ID / TG_API_HASH / TG_SESSION belum diset")
        return 1

    settings = load("settings.json", {})
    config = settings.get("discover") or {}
    if not bool(config.get("enabled", True)):
        print("discover dimatikan di panel")
        return 0

    targets_file = load("targets.json", {"targets": []})
    targets = targets_file.get("targets", [])
    state = load("state.json", {})
    for key in ("targets", "removed", "discover"):
        if not isinstance(state.get(key), dict):
            state[key] = {}

    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    berubah = False
    try:
        berubah = await maintain(client, targets, state, int(config.get("maintain_per_run", 15))) or berubah
        queries = [q for q in (config.get("queries") or []) if isinstance(q, str) and q.strip()]
        berubah = await discover(client, targets, state, queries, int(config.get("daily_new", 5))) or berubah
    except errors.FloodWaitError as e:
        print(f"floodwait {e.seconds}s, berhenti rapi")
    finally:
        await client.disconnect()

    aktif = sum(1 for t in targets if t.get("enabled", True))
    print(f"total target {len(targets)}, aktif {aktif}")
    if berubah:
        targets = [t for t in targets if not t.get("_remove")]
        targets_file["targets"] = targets
        save("targets.json", targets_file)
        save("state.json", state)
        print("targets.json dan state.json diperbarui")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(asyncio.run(main()))
    except SystemExit:
        raise
    except Exception as exc:
        import traceback
        traceback.print_exc()
        print(f"GAGAL: {type(exc).__name__}: {exc}")
        sys.exit(1)
