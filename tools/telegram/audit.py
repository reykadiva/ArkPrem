#!/usr/bin/env python3
"""Audit semua target tanpa ngirim apa pun.

Buat tiap username, script ini cek: bentuknya channel atau grup, punya grup
diskusi atau nggak, berapa anggotanya, dan apakah akun lo sudah jadi anggota.
Hasilnya ditulis ke audit.json dan dicetak sebagai tabel di log Actions.

Tidak mengirim pesan, tidak join grup, tidak menyentuh state.json.
"""

import asyncio
import json
import os
import sys
from pathlib import Path

from telethon import TelegramClient, errors, functions
from telethon.sessions import StringSession
from telethon.tl.types import Channel

BASE = Path(__file__).resolve().parent
sleep = asyncio.sleep


def load(name, default):
    path = BASE / name
    if not path.exists():
        return default
    return json.loads(path.read_text(encoding="utf-8"))


async def member_state(client, entity):
    try:
        await client(functions.channels.GetParticipantRequest(entity, "me"))
        return True
    except errors.UserNotParticipantError:
        return False
    except errors.ChannelPrivateError:
        return False
    except Exception:
        return None


async def inspect(client, username):
    row = {"username": username, "kind": "unknown", "post_to": "", "members": 0, "member": None, "note": ""}
    try:
        entity = await client.get_entity(username)
    except errors.FloodWaitError:
        raise
    except Exception as e:
        row["kind"] = "unreachable"
        row["note"] = type(e).__name__
        return row

    if isinstance(entity, Channel) and entity.broadcast and not entity.megagroup:
        try:
            full = await client(functions.channels.GetFullChannelRequest(entity))
        except Exception as e:
            row["kind"] = "channel_error"
            row["note"] = type(e).__name__
            return row
        row["members"] = int(full.full_chat.participants_count or 0)
        linked = full.full_chat.linked_chat_id
        if not linked:
            row["kind"] = "channel_no_discussion"
            row["note"] = "tidak bisa dikirimi promo"
            return row
        try:
            chat = await client.get_entity(linked)
        except Exception as e:
            row["kind"] = "discussion_unreachable"
            row["note"] = type(e).__name__
            return row
        row["kind"] = "channel_with_discussion"
        row["post_to"] = getattr(chat, "username", "") or str(linked)
        row["member"] = await member_state(client, chat)
        return row

    if isinstance(entity, Channel) and entity.megagroup:
        row["kind"] = "group"
        row["post_to"] = getattr(entity, "username", "") or str(entity.id)
        try:
            full = await client(functions.channels.GetFullChannelRequest(entity))
            row["members"] = int(full.full_chat.participants_count or 0)
        except Exception:
            pass
        row["member"] = await member_state(client, entity)
        return row

    row["kind"] = "not_group"
    row["note"] = "user atau bot, bukan tempat promo"
    return row


async def main():
    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    if not (api_id and api_hash and session):
        print("kredensial TG_API_ID / TG_API_HASH / TG_SESSION belum diset")
        return 1

    targets = load("targets.json", {"targets": []})["targets"]
    usernames = [t["username"] for t in targets if t.get("username")]
    print(f"audit {len(usernames)} target, tidak ada pesan yang dikirim")

    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    rows = []
    try:
        for index, username in enumerate(usernames, start=1):
            try:
                row = await inspect(client, username)
            except errors.FloodWaitError as e:
                print(f"floodwait {e.seconds}s di {username}, audit berhenti di sini")
                break
            rows.append(row)
            status = row["kind"]
            if row["member"] is True:
                status += ", sudah anggota"
            elif row["member"] is False:
                status += ", belum join"
            print(f"[{index}/{len(usernames)}] {username}: {status}{' ' + row['note'] if row['note'] else ''}")
            await sleep(0.4)
    finally:
        await client.disconnect()

    order = {"channel_with_discussion": 0, "group": 1, "channel_no_discussion": 2, "not_group": 3}
    rows.sort(key=lambda r: (order.get(r["kind"], 9), -int(r["members"] or 0)))

    (BASE / "audit.json").write_text(
        json.dumps({"auditedAt": __import__("datetime").datetime.now().astimezone().isoformat(), "rows": rows}, indent=1, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )

    counts = {}
    for row in rows:
        counts[row["kind"]] = counts.get(row["kind"], 0) + 1
    print("\nringkasan:")
    for kind, total in sorted(counts.items(), key=lambda kv: -kv[1]):
        print(f"  {kind}: {total}")
    usable = counts.get("channel_with_discussion", 0) + counts.get("group", 0)
    print(f"\nbisa dipakai: {usable} dari {len(rows)}")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
