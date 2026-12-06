#!/usr/bin/env python3
"""Kirim promo Telegram mengikuti jadwal yang sama dengan Threads.

Katalog dari campaign.json: 15 teks reseller dan 15 teks buyer plus gambar.
Slot 08 dan 16 pakai pool reseller, 12 dan 20 pakai pool buyer.

Rotasi variasi dihitung per jenis, bukan per slot. Jadi hari pertama:
08:00 variasi reseller ke-1, 12:00 variasi buyer ke-1, 16:00 variasi reseller
ke-2, 20:00 variasi buyer ke-2. Besok lanjut ke-3 dan ke-4, dan seterusnya
muter 15.

Urutan kerja tiap run: kalau masih ada grup yang belum diikuti dan join_first
nyala, run ini hanya join. Setelah semua grup diikuti, baru kuotanya dipakai
untuk kirim. Grup yang menolak atau mengeluarkan akun otomatis dimatikan.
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

DEAD_ERRORS = (
    errors.ChannelPrivateError,
    errors.UserNotParticipantError,
    errors.UserKickedError,
    errors.UserBannedInChannelError,
)

# Grup yang melarang gambar tapi masih menerima teks. Promonya tetap dikirim
# sebagai teks biasa, jangan dibuang.
MEDIA_FORBIDDEN = tuple(
    getattr(errors, nama)
    for nama in (
        "ChatSendPhotosForbiddenError",
        "ChatSendMediaForbiddenError",
        "ChatSendGifsForbiddenError",
        "ChatSendVideosForbiddenError",
        "ChatSendStickersForbiddenError",
    )
    if hasattr(errors, nama)
)


def load(name, default):
    path = BASE / name
    if not path.exists():
        return default
    return json.loads(path.read_text(encoding="utf-8"))


def save(name, data):
    (BASE / name).write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def mark(state, stage, extra="", kunci="promo"):
    """Tulis tahap terakhir ke state.json, supaya run yang berhenti kelihatan sebabnya.

    Run yang cuma mampir di luar jam slot dicatat di kunci terpisah, supaya
    tahap pengiriman yang sebenarnya tidak ketimpa jadi "bukan-jam-slot".
    """
    state[kunci] = {"at": utcnow().isoformat(), "stage": stage, "detail": str(extra)[:200]}
    save("state.json", state)
    print(f"tahap: {stage}{' | ' + str(extra) if extra else ''}")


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
    """Slot yang sedang berlaku, atau None kalau sekarang bukan jam slot.

    Dipakai supaya pemicu dari cron boleh nembak kapan saja tanpa bikin slot
    berikutnya terkirim lebih awal.
    """
    now = datetime.now(WIB)
    current = now.strftime("%H:00")
    if current in slots:
        return current, now.strftime("%Y-%m-%d")
    return None, None


def plan_ramp(state, base, step, ceiling, ramp_days):
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": "", "floods": 0})
    ramp.setdefault("level", 0)
    ramp.setdefault("floods", 0)
    last_bump = parse_ts(ramp.get("last_bump")) or utcnow()
    if int(ramp["level"]) < 30 and (utcnow() - last_bump) >= timedelta(days=ramp_days):
        if int(ramp.get("floods", 0)) == 0:
            ramp["level"] = int(ramp["level"]) + 1
        ramp["last_bump"] = utcnow().isoformat()
        ramp["floods"] = 0
    return min(ceiling, base + step * int(ramp["level"]))


def note_flood(state):
    ramp = state.setdefault("ramp", {"level": 0, "last_bump": "", "floods": 0})
    ramp["level"] = max(0, int(ramp.get("level", 0)) - 1)
    ramp["floods"] = int(ramp.get("floods", 0)) + 1
    ramp["last_bump"] = utcnow().isoformat()


def slot_pool(campaign, slot, slots):
    kind = slots.get(slot, "buyer")
    block = (campaign.get("slots") or {}).get(slot) or {}
    texts = [t for t in (block.get("texts") or []) if isinstance(t, str) and t.strip()]
    images = [i for i in (block.get("images") or []) if isinstance(i, str) and i.strip()]
    if not texts:
        raise SystemExit(f"slot {slot} kosong di campaign.json, klik Sinkron katalog dari Threads di panel")
    return kind, texts, images


def image_suffix(data):
    """Tebak jenis gambar dari beberapa byte awal.

    Tanpa akhiran yang benar, Telegram menerimanya sebagai file lampiran
    bernama ".img" dan gambar tidak tampil sebagai foto di grup.
    """
    if data.startswith(b"\xff\xd8\xff"):
        return ".jpg"
    if data.startswith(b"\x89PNG\r\n\x1a\n"):
        return ".png"
    if data[:6] in (b"GIF87a", b"GIF89a"):
        return ".gif"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return ".webp"
    return ".jpg"


def image_path(url):
    if not url or not url.lower().startswith(("http://", "https://")):
        return None
    IMAGE_CACHE.mkdir(exist_ok=True)
    dasar = hashlib.sha1(url.encode()).hexdigest()[:16]
    for ext in (".jpg", ".png", ".gif", ".webp"):
        ada = IMAGE_CACHE / (dasar + ext)
        if ada.exists() and ada.stat().st_size > 0:
            return ada
    try:
        request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
        with urllib.request.urlopen(request, timeout=25) as response:
            data = response.read()
        if not data:
            return None
        target = IMAGE_CACHE / (dasar + image_suffix(data))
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


# Tombol yang aman ditekan. Isinya cuma perintah verifikasi, bukan aksi
# yang bisa merugikan akun seperti report, leave, block, atau cancel.
TOMBOL_AMAN = (
    "verif", "captcha", "human", "manusia", "bukan bot", "not a bot",
    "i am not", "click", "klik", "press", "tekan", "start", "mulai",
    "begin", "lanjut", "continue", "confirm", "konfirmasi", "check", "cek",
    "robot", "\u2705", "\U0001F44D",
)

TOMBOL_BAHAYA = (
    "report", "laporkan", "leave", "keluar", "block", "blokir", "ban",
    "cancel", "batal", "stop", "berhenti", "hapus", "delete", "remove",
    "unsubscribe", "exit", "\u274c",
)


def tombol_aman(teks):
    t = str(teks or "").strip().lower()
    if t == "":
        return False
    if any(b in t for b in TOMBOL_BAHAYA):
        return False
    return any(a in t for a in TOMBOL_AMAN)


async def ambil_pesan_verifikasi(client, entity):
    """Kumpulkan pesan yang mungkin berisi tombol verifikasi.

    Enam pesan terakhir tidak cukup: grup promosi ramai, pesan bot anti-spam
    bisa sudah tergeser puluhan pesan ke belakang, atau justru dipin di atas.
    """
    kumpul = []
    terlihat = set()
    try:
        for msg in await client.get_messages(entity, limit=100) or []:
            if msg is not None and msg.id not in terlihat:
                terlihat.add(msg.id)
                kumpul.append(msg)
    except Exception as e:
        print(f"  cek verifikasi gagal: {type(e).__name__}")
        return kumpul
    try:
        penuh = await client(functions.channels.GetFullChannelRequest(entity))
        pin = getattr(penuh.full_chat, "pinned_msg_id", None)
        if pin and pin not in terlihat:
            tertempel = await client.get_messages(entity, ids=pin)
            if tertempel is not None:
                kumpul.insert(0, tertempel)
    except Exception:
        pass
    return kumpul


async def coba_verifikasi(client, entity):
    """Tekan tombol verifikasi kalau grup minta captcha yang cukup satu tombol.

    Bot seperti Rose cuma minta satu tombol "klik di sini" ditekan, dan itu sama
    persis dengan yang dilakukan orang. Kalau pilihannya beberapa (kuis hitung,
    pilih jawaban), jawabannya harus dibaca dari gambar dan salah tekan bisa
    berujung dikeluarkan, jadi lebih aman diserahkan ke manual.
    """
    pesan = await ambil_pesan_verifikasi(client, entity)

    for msg in pesan:
        papan = getattr(msg, "reply_markup", None)
        baris = getattr(papan, "rows", None)
        if not baris:
            continue
        calon = []
        for i, satu_baris in enumerate(baris):
            for j, tombol in enumerate(getattr(satu_baris, "buttons", []) or []):
                if getattr(tombol, "url", None):
                    continue
                calon.append((i, j, getattr(tombol, "text", "")))
        if not calon:
            continue
        aman = [c for c in calon if tombol_aman(c[2])]
        berbahaya = lambda c: any(b in str(c[2]).lower() for b in TOMBOL_BAHAYA)

        # Cuma tombol yang kalimatnya memang perintah verifikasi yang ditekan.
        # Tombol tunggal berisi "Go to the chat" itu navigasi biasa, bukan
        # verifikasi, dan menekannya tidak membuka apa pun.
        if len(calon) == 1 and aman:
            pilih = aman[0]
        elif len(aman) == 1 and all(c in aman or berbahaya(c) for c in calon):
            pilih = aman[0]
        else:
            print(f"  verifikasi butuh pilihan manual ({len(calon)} tombol), dilewati")
            return False
        try:
            await msg.click(pilih[0], pilih[1])
            print(f"  tombol verifikasi ditekan: {str(pilih[2])[:40]}")
            await asyncio.sleep(random.uniform(4, 7))
            return True
        except Exception as e:
            print(f"  tombol verifikasi gagal ditekan: {type(e).__name__}")
            return False
    print(f"  tidak ada pesan bertombol dari bot verifikasi ({len(pesan)} pesan diperiksa), diserahkan ke manual")
    return False


async def kirim(client, entity, text, image):
    """Kirim promo. Kalau ditolak, lewati verifikasi lalu ulangi kirimnya.

    Sebagian bot minta dua langkah, jadi verifikasi dicoba dua putaran.
    Grup yang melarang gambar tetap dikirimi teksnya saja.
    """
    try:
        await deliver(client, entity, text, image)
        return "ok"
    except MEDIA_FORBIDDEN:
        print("  grup ini melarang gambar, promo dikirim sebagai teks saja")
        await client.send_message(entity, text, link_preview=False)
        return "teks-saja"
    except errors.ForbiddenError as e:
        galat = e
    for _ in range(2):
        if not await coba_verifikasi(client, entity):
            raise galat
        try:
            await deliver(client, entity, text, image)
            return "setelah-verifikasi"
        except MEDIA_FORBIDDEN:
            print("  grup ini melarang gambar, promo dikirim sebagai teks saja")
            await client.send_message(entity, text, link_preview=False)
            return "teks-saja"
        except errors.ForbiddenError as e:
            galat = e
    raise galat


async def join_phase(client, queue, state, max_join, wait_max=600, wait_budget=1800):
    """Join grup yang belum diikuti. Balikin (berhasil, gagal, dilewati).

    Tiap kegagalan dicetak apa adanya. Kalau diam saja, run yang berhenti
    kelihatan seperti tidak mengerjakan apa pun padahal sedang gagal semua.

    Rem join Telegram jarang lebih dari 5 menit. Kalau tunggunya masih pendek,
    ditunggu saja lalu lanjut, karena kalau langsung berhenti sisa kuota run ini
    hangus. Batas total tunggu dijaga supaya run tidak menggantung.
    """
    joined = failed = skipped = 0
    total = len(queue)
    tunggu_total = 0

    async def tunggu_rem(galat):
        nonlocal tunggu_total
        sisa = galat.seconds
        if sisa > wait_max or tunggu_total + sisa > wait_budget:
            raise galat
        jeda = sisa + random.uniform(5, 15)
        print(f"  rem join {sisa}s, ditunggu dulu lalu lanjut")
        save("state.json", state)
        await asyncio.sleep(jeda)
        tunggu_total += int(sisa)

    for nomor, target in enumerate(queue, start=1):
        if joined >= max_join:
            print(f"batas join per run {max_join} tercapai, sisa grup menyusul di run berikutnya")
            break
        username = target["username"]
        meta = state["targets"].setdefault(username, {})
        print(f"[join {nomor}/{total}] @{username}")
        try:
            entity, reason = await resolve_target(client, username)
        except errors.FloodWaitError as e:
            await tunggu_rem(e)
            failed += 1
            continue
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"  gagal kenali: {type(e).__name__}")
            failed += 1
            continue
        if entity is None:
            meta["skip_reason"] = reason
            print(f"  dilewati: {reason}")
            skipped += 1
            continue
        if not isinstance(entity, Channel):
            meta["joined"] = True
            print("  bukan channel, ditandai anggota")
            continue
        try:
            await client(functions.channels.JoinChannelRequest(entity))
        except errors.UserAlreadyParticipantError:
            pass
        except errors.InviteRequestSentError:
            meta["join_requested_at"] = utcnow().isoformat()
            meta["skip_reason"] = "menunggu persetujuan admin grup"
            print("  grup pakai persetujuan, permintaan sudah dikirim. dicoba lagi besok")
            skipped += 1
            continue
        except errors.FloodWaitError as e:
            await tunggu_rem(e)
            failed += 1
            continue
        except Exception as e:
            meta["last_error"] = f"join gagal: {type(e).__name__}"[:180]
            print(f"  join ditolak: {type(e).__name__}")
            failed += 1
            continue
        meta["joined"] = True
        meta["joined_at"] = utcnow().isoformat()
        meta.pop("join_requested_at", None)
        joined += 1
        print("  masuk")
        await asyncio.sleep(random.uniform(5, 12))
    if tunggu_total:
        print(f"total menunggu rem join di run ini: {tunggu_total} detik")
    return joined, failed, skipped


async def main():
    state = load("state.json", {"enabled": True})
    for key in ("targets", "removed", "verify", "slots", "cursors", "daily"):
        if not isinstance(state.get(key), dict):
            state[key] = {}
    targets = load("targets.json", {"targets": []})["targets"]
    campaign = load("campaign.json", {})
    settings = load("settings.json", {})
    slots = settings.get("slots") or DEFAULT_SLOTS
    autojoin = bool(settings.get("autojoin", True))
    join_first = bool(settings.get("join_first", True))
    max_join = int(settings.get("max_join", 20))
    per_run_max = int(settings.get("per_run_max", 48))
    daily_cap = int(settings.get("daily_cap", 192))
    base = int(settings.get("base_per_run", 8))
    step = int(settings.get("step_per_run", 8))
    ramp_days = int(settings.get("ramp_days", 1))
    use_ramp = bool(settings.get("use_ramp", False))
    gap_pair = settings.get("gap_seconds") or DEFAULT_GAP
    gap_min, gap_max = int(gap_pair[0]), int(gap_pair[1])
    min_join_age = int(settings.get("min_join_age_min", 30))
    join_wait_max = int(settings.get("join_wait_max_s", 600))
    join_wait_budget = int(settings.get("join_wait_budget_s", 1800))
    verify_retry_hours = int(settings.get("verify_retry_hours", 6))
    join_retry_hours = int(settings.get("join_request_retry_hours", 24))
    kirim_wait_max = int(settings.get("send_wait_max_s", 300))
    kirim_wait_budget = int(settings.get("send_wait_budget_s", 900))
    forbid_before_disable = max(1, int(settings.get("forbid_before_disable", 2)))

    api_id = os.getenv("TG_API_ID")
    api_hash = os.getenv("TG_API_HASH")
    session = os.getenv("TG_SESSION")
    print(f"python {sys.version.split()[0]}, commit {os.getenv('GITHUB_SHA', 'lokal')[:7]}")
    mark(state, "mulai", f"api_id={bool(api_id)} session={bool(session)} enabled={settings.get('enabled')}")
    if not (api_id and api_hash and session):
        mark(state, "kredensial-kosong", kunci="promo_cek")
        print("kredensial TG_API_ID / TG_API_HASH / TG_SESSION belum diset")
        return 1

    if not bool(settings.get("enabled", state.get("enabled", True))):
        mark(state, "killswitch-mati", kunci="promo_cek")
        print("kill switch mati (settings.enabled=false), tidak ngirim apa pun")
        return 0

    forced = (os.getenv("TG_FORCE_SLOT") or "").strip()
    if forced and forced in slots:
        slot, day = forced, datetime.now(WIB).strftime("%Y-%m-%d")
        print(f"slot dipaksa ke {forced} untuk uji coba")
    else:
        slot, day = pick_slot(slots)
    if slot is None:
        jam = datetime.now(WIB).strftime("%H:%M")
        mark(state, "bukan-jam-slot", jam, kunci="promo_cek")
        print(f"sekarang {jam} WIB, bukan jam slot ({', '.join(sorted(slots))}), tidak ada yang dikirim")
        return 0
    mark(state, "slot", f"{slot} {slots.get(slot, 'buyer')}")
    kind, texts, images = slot_pool(campaign, slot, slots)
    mark(state, "katalog", f"{len(texts)} teks {len(images)} gambar")
    per_run = plan_ramp(state, base, step, per_run_max, ramp_days) if use_ramp else per_run_max
    # Hitung ulang kiriman hari ini dari catatan per slot. Angka harian yang
    # tersimpan bisa melar gara-gara dry run atau run yang diulang, dan angka
    # melar berarti kuota asli ikut terpotong.
    hitung = 0
    for isi_slot in (state.get("slots") or {}).values():
        if isinstance(isi_slot, dict):
            hitung += sum(
                1 for catatan in isi_slot.values()
                if isinstance(catatan, dict) and catatan.get("date") == day
            )
    tercatat = int(state.get("daily", {}).get(day, 0))
    if hitung != tercatat:
        print(f"hitungan harian disesuaikan: {tercatat} -> {hitung}")
    state.setdefault("daily", {})[day] = hitung
    sent_today = hitung
    daily_ceiling = min(daily_cap, per_run * len(slots))
    if sent_today >= daily_ceiling:
        save("state.json", state)
        print(f"batas harian {daily_ceiling} sudah kepakai ({sent_today}), berhenti")
        return 0

    done = state.setdefault("slots", {}).setdefault(slot, {})
    cursors = state.setdefault("cursors", {}).setdefault(kind, {})

    mati = {str(k).lower() for k in (state.get("removed") or {})}

    # Grup yang dimatikan karena verifikasi dicoba lagi berkala, karena captcha
    # bot kadang bisa dilewati sekarang walau tadi tidak bisa.
    tandai_verifikasi = state.get("verify") or {}
    coba_lagi = set()
    for nama, info in tandai_verifikasi.items():
        waktu = parse_ts(info.get("at")) if isinstance(info, dict) else None
        if waktu is None or (utcnow() - waktu) >= timedelta(hours=verify_retry_hours):
            coba_lagi.add(str(nama).lower())
    if coba_lagi:
        print(f"{len(coba_lagi)} grup yang dimatikan karena verifikasi dicoba lagi")

    aktif = [
        t for t in targets
        if (t.get("enabled", True) or str(t.get("username", "")).lower() in coba_lagi)
        and t.get("username") and str(t["username"]).lower() not in mati
    ]

    def masih_ditunggu(target):
        """Grup yang pakai persetujuan admin tidak dicoba ulang tiap run."""
        diminta = parse_ts(state["targets"].get(target["username"], {}).get("join_requested_at"))
        return diminta is not None and (utcnow() - diminta) < timedelta(hours=join_retry_hours)

    belum_join = [
        t for t in aktif
        if not state["targets"].get(t["username"], {}).get("joined") and not masih_ditunggu(t)
    ]
    anggota = [t for t in aktif if state["targets"].get(t["username"], {}).get("joined")]
    antre_kirim = [t for t in anggota if (done.get(t["username"]) or {}).get("date") != day]

    print(f"slot {slot} ({kind}), {len(texts)} teks {len(images)} gambar")
    print(f"target aktif {len(aktif)}, sudah anggota {len(anggota)}, belum join {len(belum_join)}")

    mark(state, "sebelum-konek", f"aktif={len(aktif)} anggota={len(anggota)} belum_join={len(belum_join)}")
    client = TelegramClient(StringSession(session), int(api_id), api_hash)
    await client.connect()
    mark(state, "konek", "session ok")
    if not await client.is_user_authorized():
        print("session tidak valid, login ulang pakai login.py")
        await client.disconnect()
        return 1

    changed_targets = False

    if autojoin and belum_join:
        print(f"fase join: {min(len(belum_join), max_join)} dari {len(belum_join)} grup")
        try:
            if not DRY_RUN:
                joined, failed, skipped = await join_phase(
                    client, belum_join, state, max_join, join_wait_max, join_wait_budget
                )
                save("state.json", state)
                mark(state, "join-selesai", f"masuk={joined} gagal={failed} dilewati={skipped}")
                print(f"selesai join: {joined} masuk, {failed} gagal, {skipped} dilewati")
            else:
                for target in belum_join[:max_join]:
                    print(f"[dry] join @{target['username']}")
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            mark(state, "floodwait-join", f"tunggu {e.seconds} detik")
            print(f"floodwait {e.seconds}s saat join, join distop di sini. kirim tetap jalan ke grup yang sudah diikuti.")
        # hitung ulang setelah fase join, supaya grup yang baru masuk ikut dikirimi
        sisa_join = [t for t in aktif if not state["targets"].get(t["username"], {}).get("joined")]
        anggota = [t for t in aktif if state["targets"].get(t["username"], {}).get("joined")]
        antre_kirim = [t for t in anggota if (done.get(t["username"]) or {}).get("date") != day]
        print(f"setelah join: anggota {len(anggota)}, siap dikirimi {len(antre_kirim)}, belum join {len(sisa_join)}")
        if join_first and sisa_join:
            save("state.json", state)
            mark(state, "kirim-ditunda", f"{len(sisa_join)} grup belum diikuti")
            print(f"masih ada {len(sisa_join)} grup belum diikuti, kirim ditunda ke run berikutnya")
            await client.disconnect()
            return 0

    if min_join_age > 0 and antre_kirim:
        terlalu_baru = []
        siap = []
        for t in antre_kirim:
            masuk = parse_ts(state["targets"].get(t["username"], {}).get("joined_at"))
            if masuk is not None and (utcnow() - masuk) < timedelta(minutes=min_join_age):
                terlalu_baru.append(t)
            else:
                siap.append(t)
        if terlalu_baru:
            antre_kirim = siap
            print(
                f"{len(terlalu_baru)} grup baru masuk kurang dari {min_join_age} menit, "
                "dikirimi slot berikutnya supaya tidak langsung dicap spam"
            )

    mark(state, "antre", f"{len(antre_kirim)} grup siap dikirimi")
    if not antre_kirim:
        save("state.json", state)
        print("tidak ada grup yang siap dikirimi di slot ini")
        await client.disconnect()
        return 0

    def urutan(target):
        meta = state.get("targets", {}).get(target["username"], {})
        terakhir = parse_ts(meta.get("last_sent"))
        return (terakhir.timestamp() if terakhir else 0, int(meta.get("sends", 0)))

    antre_kirim.sort(key=urutan)
    siap_total = len(antre_kirim)
    batas = min(per_run, daily_ceiling - sent_today)
    antre_kirim = antre_kirim[:batas]
    if siap_total > len(antre_kirim):
        print(
            f"antre {siap_total} grup, dikirim {len(antre_kirim)} saja "
            f"(batas per run {per_run}, sisa kuota harian {daily_ceiling - sent_today})"
        )

    sent = 0
    total_kirim = len(antre_kirim)
    nomor = 0
    tunggu_kirim = 0
    for target in antre_kirim:
        nomor += 1
        username = target["username"]
        meta = state["targets"].setdefault(username, {})
        print(f"[kirim {nomor}/{total_kirim}] @{username}")
        try:
            entity, reason = await resolve_target(client, username)
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            mark(state, "floodwait-resolve", f"tunggu {e.seconds} detik")
            print(f"floodwait {e.seconds}s saat resolve {username}, berhenti")
            await client.disconnect()
            return 0
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"  gagal kenali: {type(e).__name__}")
            continue

        if entity is None:
            meta["skip_reason"] = reason
            print(f"  dilewati: {reason}")
            continue

        index = int(cursors.get(username, 0))
        text = texts[index % len(texts)].replace("{link}", f"{SITE}/?ref=tg_{username.lower()}")
        image = image_path(images[index % len(images)]) if images else None

        if DRY_RUN:
            print(f"[dry] {slot} {kind} @{username} variasi ke-{index % len(texts) + 1}/{len(texts)}")
            # dry run tidak menambah hitungan harian, kalau tidak kuota asli ikut terpakai
            continue

        try:
            while True:
                try:
                    hasil = await kirim(client, entity, text, image)
                    break
                except errors.FloodWaitError as e:
                    # Rem kirim sering cuma semenit. Menunggunya jauh lebih murah
                    # daripada membuang sisa antrean run ini.
                    if e.seconds > kirim_wait_max or tunggu_kirim + e.seconds > kirim_wait_budget:
                        raise
                    save("state.json", state)
                    print(f"  rem kirim {e.seconds}s, ditunggu lalu lanjut")
                    await asyncio.sleep(e.seconds + random.uniform(3, 8))
                    tunggu_kirim += int(e.seconds)
            if hasil == "setelah-verifikasi":
                print("  lolos verifikasi, promo terkirim")
            elif hasil == "teks-saja":
                print("  promo terkirim sebagai teks, tanpa gambar")
        except errors.FloodWaitError as e:
            note_flood(state)
            save("state.json", state)
            mark(state, "floodwait-kirim", f"tunggu {e.seconds} detik")
            wait = min(e.seconds, MAX_WAIT)
            print(f"floodwait {e.seconds}s di {username}, tidur {wait}s lalu berhenti")
            await asyncio.sleep(wait)
            await client.disconnect()
            return 0
        except DEAD_ERRORS as e:
            jenis = type(e).__name__
            meta["dead"] = True
            meta["skip_reason"] = f"tidak bisa kirim ({jenis}), dihapus dari daftar"
            state.setdefault("removed", {})[username] = {
                "at": utcnow().isoformat(),
                "reason": jenis,
            }
            target["_remove"] = True
            changed_targets = True
            print(f"@{username} keluar, diblokir, atau privat ({jenis}), dihapus dari daftar")
            continue
        except errors.ForbiddenError as e:
            # Grup yang mewajibkan verifikasi bot tidak bisa dikirimi sampai
            # dilewati. Jangan langsung dimatikan: pesan bot anti-spam sering
            # baru muncul beberapa menit setelah join, jadi diberi dua percobaan.
            jenis = type(e).__name__
            percobaan = int(meta.get("forbidden_count", 0)) + 1
            meta["forbidden_count"] = percobaan
            if percobaan < forbid_before_disable:
                meta["skip_reason"] = f"belum diizinkan menulis ({jenis}), dicoba lagi slot berikutnya"
                print(
                    f"@{username} belum diizinkan menulis ({jenis}), "
                    f"dicoba lagi nanti (percobaan {percobaan}/{forbid_before_disable})"
                )
                continue
            meta["skip_reason"] = f"belum diizinkan menulis ({jenis}), kemungkinan captcha"
            meta["verify"] = True
            state.setdefault("verify", {})[username] = {
                "at": utcnow().isoformat(),
                "reason": jenis,
            }
            target["enabled"] = False
            changed_targets = True
            print(f"@{username} tetap belum diizinkan menulis ({jenis}), dimatikan dari daftar")
            continue
        except errors.SlowModeWaitError as e:
            meta["last_error"] = f"slow mode {e.seconds}s"
            print(f"  slow mode {e.seconds}s")
            continue
        except Exception as e:
            meta["last_error"] = f"{type(e).__name__}: {e}"[:180]
            print(f"  gagal kirim: {type(e).__name__}")
            continue

        sent += 1
        meta.pop("skip_reason", None)
        meta.pop("verify", None)
        meta.pop("forbidden_count", None)
        meta["last_sent"] = utcnow().isoformat()
        meta["sends"] = int(meta.get("sends", 0)) + 1
        cursors[username] = index + 1
        done[username] = {"date": day, "at": utcnow().isoformat()}
        state.setdefault("daily", {})[day] = sent_today + sent
        print(f"terkirim {slot} {kind} -> @{username} variasi ke-{index % len(texts) + 1}")

        if sent < len(antre_kirim):
            await asyncio.sleep(random.uniform(gap_min, gap_max))

    state.setdefault("daily", {})[day] = sent_today + sent
    save("state.json", state)
    if changed_targets:
        bersih = [t for t in targets if not t.get("_remove")]
        save("targets.json", {"note": "Username target. Channel dikirim ke grup diskusinya kalau ada.", "targets": bersih})
        dimatikan = sum(1 for t in bersih if not t.get("enabled", True))
        print(f"daftar target diperbarui: {len(targets) - len(bersih)} grup dihapus, {dimatikan} grup dimatikan")
    await client.disconnect()
    mark(state, "selesai", f"terkirim={sent} slot={slot}")
    print(f"selesai: {sent} pesan terkirim di slot {slot}")
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
