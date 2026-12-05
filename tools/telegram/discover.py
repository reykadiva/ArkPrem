#!/usr/bin/env python3
"""Cari target baru dan resolve grup diskusi, lalu simpan ke targets.json.

Dua mode:
  python discover.py search "akun premium" "netflix murah"
      pakai pencarian global Telegram (MTProto), bukan UI, jadi hasilnya stabil.
  python discover.py resolve
      untuk tiap target di targets.json, cek apakah channel punya grup diskusi
      dan simpan hasilnya ke state.json.
"""

import asyncio
import json
import os
import sys
from pathlib import Path

from telethon import TelegramClient, functions
from telethon.sessions import StringSession
from telethon.tl.types import Channel

BASE = Path(__file__).resolve().parent


def load(name):
    path = BASE / name
    if not path.exists():
        return {}
    return json.loads(path.read_text(encoding="utf-8"))


def save(name, data):
    (BASE / name).write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def connect():
    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    if not (api_id and api_hash and session):
        raise SystemExit("TG_API_ID / TG_API_HASH / TG_SESSION belum diset")
    return TelegramClient(StringSession(session), int(api_id), api_hash)


async def do_search(client, queries):
    data = load("targets.json")
    known = {t["username"].lower() for t in data.get("targets", [])}
    added = 0

    for q in queries:
        result = await client(functions.contacts.SearchRequest(q=q, limit=50))
        for chat in result.chats:
            username = getattr(chat, "username", None)
            if not username or username.lower() in known:
                continue
            deactivated = getattr(chat, "deactivated", False)
            if deactivated:
                continue
            known.add(username.lower())
            data.setdefault("targets", []).append(
                {
                    "username": username,
                    "enabled": True,
                    "note": f"search: {q}",
                }
            )
            added += 1
        print(f"[search] {q}: total target jadi {len(data['targets'])}")
        await asyncio.sleep(2)

    data["note"] = data.get(
        "note",
        "Username target. Channel akan dikirim ke grup diskusinya kalau ada.",
    )
    save("targets.json", data)
    print(f"selesai, {added} target baru")


async def do_resolve(client):
    data = load("targets.json")
    state = load("state.json") or {"enabled": True, "recent_templates": [], "daily": {}, "targets": {}}
    resolved = state.setdefault("targets", {})

    for target in data.get("targets", []):
        username = target["username"]
        meta = resolved.setdefault(username, {})
        try:
            entity = await client.get_entity(username)
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"@{username}: tidak bisa dibuka")
            continue

        if isinstance(entity, Channel) and entity.broadcast and not entity.megagroup:
            try:
                full = await client(functions.channels.GetFullChannelRequest(entity))
            except Exception as e:
                meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
                print(f"@{username}: gagal ambil info channel")
                continue
            linked = full.full_chat.linked_chat_id
            if not linked:
                meta["skip_reason"] = "channel tanpa grup diskusi"
                print(f"@{username}: channel, tidak ada grup diskusi")
                continue
            meta["discussion_id"] = linked
            meta["skip_reason"] = ""
            print(f"@{username}: grup diskusi ketemu ({linked})")
        else:
            meta["discussion_id"] = None
            meta["skip_reason"] = "" if getattr(entity, "megagroup", False) else "bukan grup"
            print(f"@{username}: grup langsung")
        await asyncio.sleep(1.5)

    save("state.json", state)
    print("state.json diperbarui")


async def main():
    mode = sys.argv[1] if len(sys.argv) > 1 else "resolve"
    client = connect()
    await client.connect()
    if not await client.is_user_authorized():
        raise SystemExit("session tidak valid, login ulang pakai login.py")
    try:
        if mode == "search":
            await do_search(client, sys.argv[2:] or ["akun premium"])
        else:
            await do_resolve(client)
    finally:
        await client.disconnect()


if __name__ == "__main__":
    asyncio.run(main())
