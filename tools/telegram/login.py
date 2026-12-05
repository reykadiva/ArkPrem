#!/usr/bin/env python3
"""Login sekali di komputer sendiri, keluar session string buat GitHub secret.

Jalankan:  python login.py
Butuh:     pip install -r requirements.txt
           api_id dan api_hash dari my.telegram.org/apps

Session string yang keluar itu setara akses penuh akun. Jangan di-commit,
jangan ditempel di chat. Langsung masuk ke GitHub secret TG_SESSION.
"""

import asyncio
import os

from telethon import TelegramClient
from telethon.sessions import StringSession


async def main():
    api_id = os.getenv("TG_API_ID") or input("api_id: ").strip()
    api_hash = os.getenv("TG_API_HASH") or input("api_hash: ").strip()

    async with TelegramClient(StringSession(), int(api_id), api_hash) as client:
        me = await client.get_me()
        print()
        print(f"login sebagai: {me.first_name or ''} @{me.username or '-'} (id {me.id})")
        print()
        print("simpan baris di bawah ke GitHub secret TG_SESSION:")
        print()
        print(client.session.save())
        print()


if __name__ == "__main__":
    asyncio.run(main())
