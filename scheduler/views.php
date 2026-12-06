<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function imageSrc(Store $store, string $image): string
{
    if ($image === '') {
        return '';
    }
    if (str_starts_with($image, 'upload:')) {
        return '?r=pimg&k=' . rawurlencode(substr($image, 7));
    }

    return $image;
}

function render(string $title, string $active, string $content, bool $bare = false): void
{
    $nav = [
        'dashboard' => 'Dasbor',
        'templates' => 'Template',
        'telegram' => 'Telegram',
        'history' => 'Riwayat',
        'logs' => 'Log',
        'settings' => 'Pengaturan',
    ];
    $flash = $_SESSION['sched_flash'] ?? null;
    unset($_SESSION['sched_flash']);
    $adminMode = (bool) ($GLOBALS['sched_admin_mode'] ?? false);
    $breakglass = (bool) ($GLOBALS['sched_breakglass'] ?? false);
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> - arkprem scheduler</title>
<link rel="icon" href="data:,">
<link rel="stylesheet" href="?r=asset&amp;f=app.css">
</head>
<body>
<header class="topbar">
    <div class="brand">
        <span class="brand-mark">AS</span>
        <span>arkprem scheduler</span>
    </div>
    <?php if (!$bare): ?>
    <nav class="nav">
        <?php foreach ($nav as $route => $label): ?>
            <a href="?r=<?= e($route) ?>" class="<?= $active === $route ? 'on' : '' ?>" <?= $active === $route ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$adminMode): ?>
    <form method="post" class="logout">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="do" value="logout">
        <button type="submit" class="btn btn-ghost">Keluar</button>
    </form>
    <?php else: ?>
    <div class="logout">
        <a class="btn btn-ghost" href="admin.php">&larr; Panel admin</a>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</header>
<main class="wrap">
    <?php if ($breakglass): ?>
        <p class="alert alert-bad" role="alert">Mode darurat aktif. panel ini ga lewat sesi admin. hapus <code>scheduler/storage/breakglass.enabled</code> kalau udah selesai.</p>
    <?php endif; ?>
    <?php if (is_array($flash)): ?>
        <p class="alert alert-<?= e($flash['type']) ?>" role="status"><?= e($flash['text']) ?></p>
    <?php endif; ?>
    <?= $content ?>
</main>
<script src="?r=asset&amp;f=app.js"></script>
</body>
</html>
    <?php
}

function statusChips(Store $store): string
{
    $threads = $store->channel('threads');
    $cron = (string) $store->setting('last_run', '');

    $threadsOk = !empty($threads['enabled']) && (string) ($threads['access_token'] ?? '') !== '';

    $chips = [
        [$threadsOk, 'Threads ' . ($threadsOk ? 'siap' : 'belum siap')],
        [$cron !== '', 'Cron ' . ago($cron)],
    ];

    $telegramOk = (string) $store->setting('telegram_bot_token', '') !== ''
        && (string) $store->setting('telegram_chat_id', '') !== '';
    $chips[] = [$telegramOk, 'Telegram ' . ($telegramOk ? 'siap' : 'belum diisi')];

    $backupAt = (string) $store->setting('backup_at', '');
    $backupAge = $backupAt === '' ? PHP_INT_MAX : time() - (int) strtotime($backupAt);
    $chips[] = [$backupAge < 14 * 86400, 'Backup ' . ($backupAt === '' ? 'belum pernah' : ago($backupAt))];

    if ($store->setting('paused', false)) {
        array_unshift($chips, [false, 'Dijeda']);
    }

    $html = '<div class="chips">';
    foreach ($chips as [$ok, $label]) {
        $html .= '<span class="chip"><i class="dot ' . ($ok ? 'ok' : 'off') . '" aria-hidden="true"></i>' . e($label) . '</span>';
    }

    return $html . '</div>';
}

function renderSetup(): void
{
    ob_start();
    ?>
    <section class="card narrow">
        <h1>Bikin password panel</h1>
        <p class="muted">Panel ini nyimpen token akun lo, jadi minimal 8 karakter. sekali set, cuma bisa diubah dari dalam panel.</p>
        <form method="post">
            <input type="hidden" name="do" value="setup">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <label class="field">
                <span class="label">Password</span>
                <input class="input" type="password" name="password" minlength="8" required autofocus>
            </label>
            <button class="btn btn-primary" type="submit">Simpan password</button>
        </form>
    </section>
    <?php
    render('Setup', 'setup', (string) ob_get_clean(), true);
}

function renderLogin(): void
{
    ob_start();
    ?>
    <section class="card narrow">
        <h1>Mode darurat</h1>
        <p class="muted">Akses normal panel ini lewat login admin di <code>admin.php</code>. halaman ini cuma kebuka kalau file <code>scheduler/storage/breakglass.enabled</code> ada di server, buat keadaan admin.php sendiri yang bermasalah.</p>
        <form method="post">
            <input type="hidden" name="do" value="login">
            <label class="field">
                <span class="label">Password darurat</span>
                <input class="input" type="password" name="password" required autofocus>
            </label>
            <button class="btn btn-primary" type="submit">Masuk</button>
        </form>
    </section>
    <?php
    render('Mode darurat', 'login', (string) ob_get_clean(), true);
}

function renderDashboard(Store $store): void
{
    $now = new DateTimeImmutable('now');
    $groups = $store->groups();
    $enabled = array_values(array_filter($groups, static fn (array $g): bool => $g['enabled']));

    $upcoming = [];
    foreach ($enabled as $group) {
        foreach (Schedule::upcoming($group, $now, 6) as $when) {
            $upcoming[] = ['when' => $when, 'group' => $group];
        }
    }
    usort($upcoming, static fn (array $a, array $b): int => $a['when'] <=> $b['when']);
    $upcoming = array_slice($upcoming, 0, 8);

    $sendPerDay = 0;
    $totalTexts = 0;
    $slots = [];
    foreach ($enabled as $group) {
        $sendPerDay += Schedule::perDay($group);
        $totalTexts += count($group['texts']);
        foreach ($group['slots'] as $slot) {
            $slots[$slot] = true;
        }
    }
    $slotPerDay = count($slots);

    $sent = $store->countSince(86400, true);
    $failed = $store->countSince(86400, false);
    $rows = $store->history(8);

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Dasbor</h1>
            <p class="muted"><?= e($now->format('l, j F Y, H:i')) ?> WIB</p>
        </div>
        <div class="head-side">
            <?= statusChips($store) ?>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="do" value="pause-toggle">
                <input type="hidden" name="back" value="dashboard">
                <button class="btn <?= $store->setting('paused', false) ? 'btn-primary' : 'btn-ghost' ?>" type="submit">
                    <?= $store->setting('paused', false) ? 'Jalankan lagi' : 'Jeda semua' ?>
                </button>
            </form>
        </div>
    </div>

    <?php foreach (['threads' => 'Threads'] as $channelKey => $channelLabel): ?>
        <?php $block = $store->channelBlock($channelKey); ?>
        <?php if ($block !== null && empty($block['stale'])): ?>
            <div class="alert alert-bad" role="alert">
                <strong><?= e($channelLabel) ?> ditahan sementara.</strong>
                <?= e($block['reason']) ?>
                <form method="post" class="inline-form">
                    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                    <input type="hidden" name="do" value="channel-unblock">
                    <input type="hidden" name="channel" value="<?= e($channelKey) ?>">
                    <button class="btn btn-ghost small" type="submit">Coba lagi sekarang</button>
                </form>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($store->setting('paused', false)): ?>
        <p class="alert alert-bad" role="status">
            Semua jadwal dijeda. cron tetap jalan tiap 5 menit tapi ga ngirim apa pun sampai lo klik Jalankan lagi.        </p>
    <?php endif; ?>

    <div class="stats">
        <div class="stat">
            <span class="stat-label">Template aktif</span>
            <strong class="tab"><?= count($enabled) ?></strong>
            <span class="muted">dari <?= count($groups) ?> grup</span>
        </div>
        <div class="stat">
            <span class="stat-label">Slot per hari</span>
            <strong class="tab"><?= $slotPerDay ?></strong>
            <span class="muted"><?= $sendPerDay ?> kiriman, <?= $totalTexts ?> teks diputar</span>
        </div>
        <div class="stat">
            <span class="stat-label">Terkirim 24 jam</span>
            <strong class="tab"><?= $sent ?></strong>
            <span class="muted">semua channel</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gagal 24 jam</span>
            <strong class="tab <?= $failed > 0 ? 'bad' : '' ?>"><?= $failed ?></strong>
            <a href="?r=history">lihat riwayat</a>
        </div>
    </div>

    <div class="split">
        <section class="card">
            <div class="card-head">
                <h2>Jadwal terdekat</h2>
                <a href="?r=templates">atur template</a>
            </div>
            <?php if ($upcoming === []): ?>
                <p class="empty">Belum ada template aktif. Bikin satu dulu di menu Template.</p>
            <?php else: ?>
                <ul class="timeline">
                    <?php foreach ($upcoming as $item): ?>
                        <li>
                            <time class="tab" datetime="<?= e($item['when']->format('c')) ?>"><?= e($item['when']->format('d M H:i')) ?></time>
                            <span class="grow"><?= e($item['group']['name']) ?></span>
                            <span class="muted"><?= e($item['group']['channel']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>Terakhir dikirim</h2>
                <a href="?r=history">semua</a>
            </div>
            <?php if ($rows === []): ?>
                <p class="empty">Belum ada yang dikirim. Cron pertama akan ngisi baris ini.</p>
            <?php else: ?>
                <ul class="feed">
                    <?php foreach ($rows as $row): ?>
                        <li>
                            <i class="dot <?= $row['ok'] ? 'ok' : 'bad' ?>" aria-hidden="true"></i>
                            <span class="grow"><?= e($row['template_name']) ?> <span class="muted"><?= e($row['channel']) ?></span></span>
                            <time class="tab muted" datetime="<?= e($row['at']) ?>"><?= e(date('d M H:i', (int) strtotime($row['at']))) ?></time>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
    <?php
    render('Dasbor', 'dashboard', (string) ob_get_clean());
}

function renderTemplates(Store $store): void
{
    $now = new DateTimeImmutable('now');
    $groups = $store->groups();

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Template</h1>
            <p class="muted">Tiap template punya jam sendiri, banyak teks yang diputar, dan satu channel. rotasi teks jalan otomatis tiap kali kirim.</p>
        </div>
        <a class="btn btn-primary" href="?r=editor">Template baru</a>
    </div>

    <?php if ($groups === []): ?>
        <section class="card">
            <p class="empty">Belum ada template. Klik Template baru buat bikin grup pertama.</p>
        </section>
    <?php else: ?>
        <div class="scroll">
            <table class="table">
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Nama</th>
                        <th>Channel</th>
                        <th>Jam</th>
                        <th>Teks</th>
                        <th>Berikutnya</th>
                        <th class="right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($groups as $group): ?>
                    <?php
                    $next = Schedule::upcoming($group, $now, 1);
                    $cursor = ((int) ($group['cursor'] ?? 0)) % max(1, count($group['texts']));
                    ?>
                    <tr>
                        <td><i class="dot <?= $group['enabled'] ? 'ok' : 'off' ?>" aria-hidden="true"></i><span class="sr"><?= $group['enabled'] ? 'aktif' : 'nonaktif' ?></span></td>
                        <td>
                            <a href="?r=editor&amp;id=<?= e($group['id']) ?>"><?= e($group['name']) ?></a>
                            <?php $imageCount = count((array) ($group['images'] ?? [])); ?>
                            <?php if ($imageCount === 1): ?>
                                <span class="tag">gambar</span>
                            <?php elseif ($imageCount > 1): ?>
                                <span class="tag"><?= $imageCount ?> gambar diputar</span>
                            <?php endif; ?>
                        </td>
                        <td class="muted"><?= e($group['channel']) ?></td>
                        <td class="tab"><?= e(implode(' / ', $group['slots'])) ?></td>
                        <td class="tab"><?= $cursor + 1 ?> / <?= count($group['texts']) ?></td>
                        <td class="tab"><?= $next === [] ? '-' : e($next[0]->format('d M H:i')) ?></td>
                        <td class="right actions">
                            <a class="btn btn-ghost small" href="?r=editor&amp;id=<?= e($group['id']) ?>">Ubah</a>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                                <input type="hidden" name="id" value="<?= e($group['id']) ?>">
                                <input type="hidden" name="do" value="group-toggle">
                                <button class="btn btn-ghost small" type="submit"><?= $group['enabled'] ? 'Matikan' : 'Nyalakan' ?></button>
                            </form>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                                <input type="hidden" name="id" value="<?= e($group['id']) ?>">
                                <input type="hidden" name="do" value="group-duplicate">
                                <button class="btn btn-ghost small" type="submit">Duplikat</button>
                            </form>
                            <form method="post" data-confirm="Hapus template <?= e($group['name']) ?>? riwayat kirimnya tetap disimpan.">
                                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                                <input type="hidden" name="id" value="<?= e($group['id']) ?>">
                                <input type="hidden" name="do" value="group-delete">
                                <button class="btn btn-danger small" type="submit">Hapus</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    render('Template', 'templates', (string) ob_get_clean());
}

function renderEditor(Store $store, ?array $group): void
{
    $isNew = $group === null;
    $group ??= [
        'id' => '',
        'name' => '',
        'channel' => 'threads',
        'images' => [],
        'image_cursor' => 0,
        'slots' => ['08:00', '12:00', '16:00', '20:00'],
        'texts' => [''],
        'enabled' => true,
    ];
    $images = is_array($group['images'] ?? null)
        ? array_values(array_filter($group['images'], static fn (mixed $i): bool => is_string($i) && $i !== ''))
        : [];
    if ($images === [] && (string) ($group['image'] ?? '') !== '') {
        $images = [(string) $group['image']];
    }
    $limit = Publisher::limit((string) $group['channel']);

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1><?= $isNew ? 'Template baru' : 'Ubah template' ?></h1>
            <p class="muted">Satu template = satu channel, beberapa jam, dan banyak teks yang diputar bergantian.</p>
        </div>
        <a class="btn btn-ghost" href="?r=templates">Balik ke daftar</a>
    </div>

    <form method="post" enctype="multipart/form-data" class="split">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="do" value="group-save">
        <input type="hidden" name="id" value="<?= e($group['id']) ?>">

        <section class="card">
            <label class="field">
                <span class="label">Nama template</span>
                <input class="input" type="text" name="name" value="<?= e($group['name']) ?>" maxlength="60" required placeholder="buyer threads pagi">
            </label>

            <fieldset class="field">
                <legend class="label">Channel</legend>
                <label class="check">
                    <input type="radio" name="channel" value="threads" <?= $group['channel'] === 'threads' ? 'checked' : '' ?>>
                    <span>Threads, maks 500 char per teks, bisa pakai gambar</span>
                </label>
            </fieldset>

            <label class="field">
                <span class="label">Jam posting</span>
                <input class="input tab" type="text" name="slots" value="<?= e(implode(', ', $group['slots'])) ?>" required placeholder="08:00, 12:00, 16:00, 20:00">
                <span class="hint">pisahkan pakai koma. tiap jam, satu teks berikutnya yang dipakai.</span>
            </label>

            <label class="field">
                <span class="label">Teks, satu per blok</span>
                <textarea class="input" name="texts" rows="16" data-multitext="" data-limit="<?= $limit ?>" required placeholder="teks pertama&#10;---&#10;teks kedua&#10;---&#10;teks ketiga"><?= e(implode("\n---\n", $group['texts'])) ?></textarea>
                <span class="hint" data-textinfo>0 blok, terpanjang 0 / <?= $limit ?> char</span>
            </label>

            <label class="check">
                <input type="checkbox" name="enabled" value="1" <?= $group['enabled'] ? 'checked' : '' ?>>
                <span>Aktif, ikut dijadwalkan cron</span>
            </label>

            <button class="btn btn-primary" type="submit">Simpan template</button>
        </section>

    </form>
    <?php
    render($isNew ? 'Template baru' : 'Ubah template', 'templates', (string) ob_get_clean());
}

function renderHistory(Store $store): void
{
    $rows = $store->history(120);
    $sent = $store->countSince(86400, true);
    $failed = $store->countSince(86400, false);

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Riwayat</h1>
            <p class="muted"><?= $sent ?> sukses dan <?= $failed ?> gagal dalam 24 jam terakhir.</p>
        </div>
        <a class="btn btn-ghost" href="?r=history">Muat ulang</a>
    </div>

    <?php if ($rows === []): ?>
        <section class="card">
            <p class="empty">Belum ada kiriman. begitu cron jalan, tiap percobaan muncul di sini.</p>
        </section>
    <?php else: ?>
        <div class="scroll">
            <table class="table">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Template</th>
                        <th>Channel</th>
                        <th>Status</th>
                        <th>Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="tab"><?= e(date('d M H:i', (int) strtotime($row['at']))) ?></td>
                        <td><?= e($row['template_name']) ?></td>
                        <td class="muted"><?= e($row['channel']) ?></td>
                        <td><i class="dot <?= $row['ok'] ? 'ok' : 'bad' ?>" aria-hidden="true"></i><?= $row['ok'] ? 'terkirim' : 'gagal' ?></td>
                        <td class="muted wrap-text"><?= e($row['value']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    render('Riwayat', 'history', (string) ob_get_clean());
}

function renderSettings(Store $store): void
{
    $threads = $store->channel('threads');
    $zones = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'Asia/Singapore', 'UTC'];

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Pengaturan</h1>
            <p class="muted">Kredensial disimpan terenkripsi di data/store.json. kuncinya file terpisah di luar public_html.</p>
        </div>
    </div>

    <form method="post" id="settings-form">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="do" value="settings-save">

        <section class="card">
            <h2>Umum</h2>
            <div class="field-row">
                <label class="field">
                    <span class="label">Zona waktu</span>
                    <select class="input" name="timezone">
                        <?php foreach ($zones as $zone): ?>
                            <option value="<?= e($zone) ?>" <?= $store->setting('timezone') === $zone ? 'selected' : '' ?>><?= e($zone) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span class="label">Toleransi telat (menit)</span>
                    <input class="input tab" type="number" name="grace_minutes" min="5" max="720" value="<?= e($store->setting('grace_minutes')) ?>">
                    <span class="hint">lewat dari ini, jadwal dilewati bukan dikirim telat.</span>
                </label>
            </div>
            <label class="field">
                <span class="label">Base URL</span>
                <input class="input" type="url" name="base_url" value="<?= e($store->setting('base_url')) ?>" placeholder="https://arkprem.web.id">
                <span class="hint">dipakai buat bikin URL gambar hasil upload. contoh: https://arkprem.web.id/scheduler.php</span>
            </label>
            <div class="field-row">
                <label class="field">
                    <span class="label">Acak jam (detik)</span>
                    <input class="input tab" type="number" name="jitter_seconds" min="0" max="600" value="<?= e($store->setting('jitter_seconds', 0)) ?>">
                    <span class="hint">tiap slot digeser acak 0 sampai angka ini, biar ga persis menit bulat terus. 0 = mati.</span>
                </label>
                <label class="field">
                    <span class="label">Simpan log (hari)</span>
                    <input class="input tab" type="number" name="log_retention_days" min="0" max="3650" value="<?= e($store->setting('log_retention_days', 180)) ?>">
                    <span class="hint">file log lebih tua dari ini dihapus otomatis. 0 = ga pernah dihapus.</span>
                </label>
            </div>
        </section>

        <section class="card">
            <h2>Threads</h2>
            <label class="check">
                <input type="checkbox" name="threads_enabled" value="1" <?= !empty($threads['enabled']) ? 'checked' : '' ?>>
                <span>Kirim ke Threads</span>
            </label>
            <label class="field">
                <span class="label">User ID</span>
                <input class="input tab" type="text" name="threads_user_id" value="<?= e($threads['user_id'] ?? '') ?>" placeholder="17841400000000000">
                <span class="hint">terisi otomatis waktu tes koneksi berhasil.</span>
            </label>
            <label class="field">
                <span class="label">Access token</span>
                <input class="input" type="password" name="threads_token" value="<?= e($threads['access_token'] ?? '') ?>" placeholder="THAA...">
                <span class="hint">token long lived berlaku 60 hari, cron mingguan yang memperbarui.</span>
            </label>
        </section>

        

        <section class="card">
            <h2>Keamanan</h2>
            <label class="field">
                <span class="label">Password baru</span>
                <input class="input" type="password" name="new_password" minlength="8" placeholder="kosongin kalau ga mau ganti">
            </label>
        </section>

        <section class="card">
            <h2>Notifikasi Telegram</h2>
            <p class="muted">Tiap kiriman ngabarin lo ke telegram: yang berhasil lengkap sama hasil validasinya, yang gagal lengkap sama tahap dan alasannya. kosongin token dan chat id kalau ga mau notifikasi.</p>
            <div class="field-row">
                <label class="field">
                    <span class="label">Bot token</span>
                    <input class="input" type="text" name="telegram_bot_token" value="<?= e($store->setting('telegram_bot_token')) ?>" placeholder="123456789:AA...">
                    <span class="hint">dari @BotFather di telegram.</span>
                </label>
                <label class="field">
                    <span class="label">Chat id</span>
                    <input class="input tab" type="text" name="telegram_chat_id" value="<?= e($store->setting('telegram_chat_id')) ?>" placeholder="123456789">
                    <span class="hint">kirim /start ke bot lo, lalu buka api.telegram.org/bot&lt;token&gt;/getUpdates, chat id ada di sana.</span>
                </label>
            </div>
            <label class="check">
                <input type="checkbox" name="telegram_notify_success" value="1" <?= $store->setting('telegram_notify_success', true) !== false ? 'checked' : '' ?>>
                Kabarin tiap kiriman berhasil
            </label>
            <label class="check">
                <input type="checkbox" name="telegram_notify_failure" value="1" <?= $store->setting('telegram_notify_failure', true) !== false ? 'checked' : '' ?>>
                Kabarin tiap kiriman gagal
            </label>
            <label class="field">
                <span class="label">Bentuk laporan</span>
                <select class="input" name="telegram_mode">
                    <option value="detail" <?= $store->setting('telegram_mode', 'detail') !== 'ringkas' ? 'selected' : '' ?>>detail, satu pesan per kiriman</option>
                    <option value="ringkas" <?= $store->setting('telegram_mode', 'detail') === 'ringkas' ? 'selected' : '' ?>>ringkas, satu pesan per putaran cron</option>
                </select>
                <span class="hint">detail: sekitar 8 pesan sehari buat 4 jadwal di 2 platform. ringkas: sekitar 4 pesan sehari.</span>
            </label>
        </section>

        <section class="card">
            <h2>Keandalan</h2>
            <p class="muted">URL ping dipanggil tiap putaran cron selama cron masih hidup. kalau cron mati, ping berhenti dan layanan pemantau yang ngabarin lo, jadi ga ada posting yang berhenti diam-diam.</p>
            <label class="field">
                <span class="label">URL ping saat normal</span>
                <input class="input" type="url" name="healthcheck_url" value="<?= e($store->setting('healthcheck_url')) ?>" placeholder="https://hc-ping.com/xxxxxxxx">
                <span class="hint">gratis di healthchecks.io. bikin check baru, tempel URL ping-nya di sini.</span>
            </label>
            <label class="field">
                <span class="label">URL ping saat ada yang gagal</span>
                <input class="input" type="url" name="healthcheck_fail_url" value="<?= e($store->setting('healthcheck_fail_url')) ?>" placeholder="https://hc-ping.com/xxxxxxxx/fail">
                <span class="hint">opsional. biar dashboard pemantau juga nandain putaran yang ada kiriman gagal.</span>
            </label>
            <p class="muted">Kunci enkripsi ada di <code><?= e(Secrets::keyFile()) ?></code>. simpan salinannya di tempat aman, karena tanpa file itu isi store.json ga kebaca.</p>
            <a class="btn btn-ghost" href="?r=key">Unduh kunci enkripsi</a>
        </section>

        <div class="save-bar">
            <button class="btn btn-primary" type="submit">Simpan pengaturan</button>
        </div>
    </form>

    <div class="split">
        <form method="post" class="card">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="test-threads">
            <input type="hidden" name="threads_token" value="<?= e($threads['access_token'] ?? '') ?>" data-mirror="threads_token">
            <h2>Tes koneksi Threads</h2>
            <p class="muted">Nembak API sekarang. kalau token masih hidup, user id lo ikut keisi otomatis.</p>
            <button class="btn" type="submit" <?= (string) ($threads['access_token'] ?? '') === '' ? 'disabled' : '' ?>>Tes Threads</button>
        </form>

        

        <form method="post" class="card">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="test-telegram">
            <input type="hidden" name="telegram_bot_token" value="<?= e($store->setting('telegram_bot_token')) ?>" data-mirror="telegram_bot_token">
            <input type="hidden" name="telegram_chat_id" value="<?= e($store->setting('telegram_chat_id')) ?>" data-mirror="telegram_chat_id">
            <h2>Tes notifikasi</h2>
            <p class="muted">Kirim dua contoh ke telegram: satu format kiriman berhasil, satu format kiriman gagal. isinya cuma contoh, ga ada post yang beneran jalan.</p>
            <button class="btn" type="submit" <?= (string) $store->setting('telegram_bot_token') === '' ? 'disabled' : '' ?>>Kirim tes</button>
        </form>

        <form method="post" class="card">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="backup-now">
            <h2>Backup sekarang</h2>
            <p class="muted">Kirim store.json ke telegram sekarang. cron juga ngirim sendiri tiap Senin jam 03:30.</p>
            <label class="check">
                <input type="checkbox" name="with_key" value="1">
                <span>Sekalian kirim file kunci enkripsi</span>
            </label>
            <button class="btn" type="submit" <?= (string) $store->setting('telegram_bot_token') === '' ? 'disabled' : '' ?>>Kirim backup</button>
        </form>
    </div>
    <?php
    render('Pengaturan', 'settings', (string) ob_get_clean());
}

function logTail(string $path, int $max): array
{
    if (!is_file($path)) {
        return [];
    }

    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return [];
    }

    if ((int) filesize($path) > 262144) {
        fseek($handle, -262144, SEEK_END);
        fgets($handle);
    }

    $lines = [];
    while (($line = fgets($handle)) !== false) {
        $lines[] = rtrim($line, "\r\n");
    }
    fclose($handle);

    return array_slice($lines, -$max);
}

function logInfo(string $name): array
{
    $map = [
        'tg-tick.log' => ['pemicu cron', 'Panggilan dari cron cPanel ke GitHub. Baris "dipicu 204" artinya workflow mulai jalan.'],
        'cron-calls.log' => ['panggilan cron', 'Bukti cron server memanggil cron_depo tiap menit, termasuk jenis SAPI-nya (cli atau web).'],
        'fatal.log' => ['error fatal', 'PHP berhenti mendadak. Kosong berarti tidak ada yang rusak.'],
        'cron.log' => ['output cron', 'Keluaran skrip cron lama: kirim promo, backup, dan refresh token.'],
    ];
    if (isset($map[$name])) {
        return $map[$name];
    }
    if (str_starts_with($name, 'post-')) {
        return ['kiriman promo', 'Hasil tiap percobaan kirim ke Threads. Satu baris per kejadian, urut per bulan.'];
    }
    if (str_starts_with($name, 'panel-')) {
        return ['panel admin', 'Aksi dari halaman panel: simpan setelan, tes koneksi, sinkron katalog.'];
    }

    return [preg_replace('/\.log$/', '', $name), 'Log lain di folder storage/logs.'];
}

function renderLogs(): void
{
    $dir = APP_ROOT . '/storage/logs';
    $files = glob($dir . '/*.log') ?: [];
    usort($files, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
    $names = array_map('basename', $files);

    $selected = (string) ($_GET['f'] ?? '');
    if (!in_array($selected, $names, true)) {
        $selected = $names[0] ?? '';
    }
    $errorsOnly = (string) ($_GET['err'] ?? '') === '1';

    $lines = $selected === '' ? [] : array_reverse(logTail($dir . '/' . $selected, 400));
    if ($errorsOnly) {
        $lines = array_values(array_filter($lines, static fn (string $line): bool =>
            stripos($line, 'ERROR') !== false || stripos($line, 'gagal') !== false || stripos($line, 'WARN') !== false));
    }
    [$label, $desc] = logInfo($selected);

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Log</h1>
            <p class="muted">Tiap file di bawah ini punya tugas sendiri. Baris terbaru selalu di paling atas.</p>
        </div>
        <a class="btn btn-ghost" href="?r=logs&amp;f=<?= e($selected) ?><?= $errorsOnly ? '&amp;err=1' : '' ?>">Muat ulang</a>
    </div>

    <?php if ($names === []): ?>
        <section class="card">
            <p class="empty">Belum ada file log. cron belum pernah nulis apa pun, atau belum pernah ada kejadian.</p>
        </section>
    <?php else: ?>
        <section class="card">
            <div class="card-head">
                <h2>Isi folder log</h2>
                <span class="muted tab"><?= count($names) ?> file</span>
            </div>
            <div class="scroll-x">
                <table class="table">
                    <thead><tr><th>nama</th><th>isinya apa</th><th>terakhir ditulis</th><th>ukuran</th></tr></thead>
                    <tbody>
                    <?php foreach ($files as $file):
                        $name = basename($file);
                        [$rowLabel, $rowDesc] = logInfo($name);
                        $size = (int) filesize($file);
                        ?>
                        <tr>
                            <td>
                                <a href="?r=logs&amp;f=<?= e($name) ?>"><?= e($rowLabel) ?></a>
                                <span class="muted tab"><?= e($name) ?></span>
                            </td>
                            <td class="muted"><?= e($rowDesc) ?></td>
                            <td class="muted"><?= e(ago(date('c', (int) filemtime($file)))) ?></td>
                            <td class="muted tab"><?= $size >= 1024 ? round($size / 1024, 1) . ' KB' : $size . ' B' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card">
            <div class="card-head">
                <h2><?= e($label) ?></h2>
                <span class="muted tab"><?= e($selected) ?>, <?= count($lines) ?> baris, terbaru di atas</span>
            </div>
            <p class="muted"><?= e($desc) ?></p>
            <div class="tabbar">
                <a class="tab <?= $errorsOnly ? '' : 'on' ?>" href="?r=logs&amp;f=<?= e($selected) ?>">semua baris</a>
                <a class="tab <?= $errorsOnly ? 'on' : '' ?>" href="?r=logs&amp;f=<?= e($selected) ?>&amp;err=1">hanya masalah</a>
            </div>
            <?php if ($lines === []): ?>
                <p class="empty">Kosong. Kalau file ini memang mencatat masalah, kosong berarti aman.</p>
            <?php else: ?>
                <pre class="logbox"><?php foreach ($lines as $line):
                    $bad = stripos($line, 'ERROR') !== false || stripos($line, 'gagal') !== false;
                    $ok = str_contains($line, 'dipicu 204') || stripos($line, 'sukses') !== false || str_contains($line, 'terkirim');
                    ?><span class="<?= $bad ? 'line-err' : ($ok ? 'line-ok' : '') ?>"><?= e($line) ?></span><?php echo "\n"; endforeach; ?></pre>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php
    render('Log', 'logs', (string) ob_get_clean());
}


function renderTelegram(Store $store): void
{
    $cloud = TgCloud::fromStore($store);
    $repo = (string) $store->setting('tg_repo', 'reykadiva/ArkPrem');
    $branch = (string) $store->setting('tg_branch', 'main');
    $hasToken = (string) $store->setting('tg_gh_token', '') !== '';

    $targets = [];
    $state = [];
    $campaign = [];
    $config = [];
    $error = '';
    $loaded = false;
    $lastRun = '';

    if (!$cloud->configured()) {
        $error = 'token github belum diisi, jadi panel ini belum bisa baca atau nulis apa pun.';
    } else {
        $tgtFile = $cloud->get('tools/telegram/targets.json');
        if ($tgtFile === null) {
            $error = 'repo kebaca tapi file userbot ga ketemu. cek nama repo dan branch di bawah.';
        } else {
            $loaded = true;
            $tgtJson = json_decode($tgtFile['content'], true);
            $targets = is_array($tgtJson['targets'] ?? null) ? $tgtJson['targets'] : [];
            $stFile = $cloud->get('tools/telegram/state.json');
            if ($stFile !== null) {
                $state = json_decode($stFile['content'], true) ?: [];
            }
            $cfgFile = $cloud->get('tools/telegram/settings.json');
            if ($cfgFile !== null) {
                $config = json_decode($cfgFile['content'], true) ?: [];
            }
            $campaignFile = $cloud->get('tools/telegram/campaign.json');
            if ($campaignFile !== null) {
                $campaign = json_decode($campaignFile['content'], true) ?: [];
            }
            $runFile = $cloud->get('tools/telegram/last-run.txt');
            if ($runFile !== null) {
                $lastRun = trim((string) $runFile['content']);
            }
        }
    }

    $enabled = (bool) ($config['enabled'] ?? $state['enabled'] ?? true);
    $today = gmdate('Y-m-d');
    $sentToday = (int) ($state['daily'][$today] ?? 0);
    $ramp = is_array($state['ramp'] ?? null) ? $state['ramp'] : [];
    $promo = is_array($state['promo'] ?? null) ? $state['promo'] : [];
    $verify = is_array($state['verify'] ?? null) ? $state['verify'] : [];
    $verifyCount = count($verify);
    $perRun = min(
        max(1, (int) ($config['per_run_max'] ?? 48)),
        max(1, (int) ($config['base_per_run'] ?? 8) + (int) ($config['step_per_run'] ?? 8) * (int) ($ramp['level'] ?? 0))
    );
    $rampLevel = (int) ($ramp['level'] ?? 0);
    $activeTargets = 0;
    foreach ($targets as $row) {
        if (!empty($row['enabled'])) {
            $activeTargets++;
        }
    }
    $cycle = $activeTargets > 0 ? (int) ceil($activeTargets / max(1, $perRun * 4)) : 0;

    ob_start();
    ?>
    <div class="page-head">
        <div>
            <h1>Telegram</h1>
            <p class="muted">Pengirim promo jalan di GitHub Actions, bukan di server ini. Panel ini cuma ngedit file dan nge-commit-nya ke repo.</p>
        </div>
        <a class="btn btn-ghost" href="?r=telegram">Muat ulang</a>
    </div>

    <?php if ($error !== ''): ?>
        <p class="alert alert-bad" role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <section class="card">
        <div class="card-head">
            <h2>Status pengirim</h2>
            <span class="muted tab"><?= $enabled ? 'nyala' : 'mati' ?></span>
        </div>
        <?php if ($loaded): ?>
            <div class="field-row">
                <div class="field">
                    <span class="label">Target aktif</span>
                    <p><?= $activeTargets ?> dari <?= count($targets) ?> grup</p>
                    <span class="hint">yang enabled dan cooldown-nya lewat aja yang dikirimi.</span>
                </div>
                <div class="field">
                    <span class="label">Per run sekarang</span>
                    <p><?= $perRun ?> pesan, tangga level <?= $rampLevel ?></p>
                    <span class="hint">4 run sehari: 08:00, 12:00, 16:00, 20:00 WIB.</span>
                </div>
                <div class="field">
                    <span class="label">Siklus penuh</span>
                    <p><?= $cycle === 0 ? 'belum ada target aktif' : 'sekitar ' . $cycle . ' hari' ?></p>
                    <span class="hint">perkiraan waktu sampai semua grup kebagian sekali.</span>
                </div>
                <div class="field">
                    <span class="label">Terkirim hari ini</span>
                    <p><?= $sentToday ?> pesan</p>
                </div>
            </div>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="do" value="tg-state-toggle">
                <button type="submit" class="btn <?= $enabled ? 'btn-ghost' : '' ?>"><?= $enabled ? 'Matikan pengirim' : 'Nyalakan pengirim' ?></button>
            </form>
        <?php else: ?>
            <p class="empty">Belum bisa baca status. Simpan koneksi GitHub dulu di bawah.</p>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Jalankan sekarang</h2>
        <p class="muted">Memulai satu run pengirim tanpa menunggu jam jadwal. Run-nya tetap jalan di GitHub, hasilnya muncul di laporan di bawah.</p>
        <?php if ($loaded): ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="do" value="tg-run-now">
                <div class="field-row">
                    <label class="field">
                        <span class="label">Slot yang dipakai</span>
                        <select class="input" name="force_slot">
                            <option value="">Ikut jam sekarang, kalau bukan jam slot tidak kirim</option>
                            <option value="08:00">Paksa 08:00, teks reseller</option>
                            <option value="12:00">Paksa 12:00, teks buyer</option>
                            <option value="16:00">Paksa 16:00, teks reseller</option>
                            <option value="20:00">Paksa 20:00, teks buyer</option>
                        </select>
                        <span class="hint">slot yang sama tidak dikirimi dua kali di hari yang sama.</span>
                    </label>
                    <div class="field">
                        <span class="label">Mode</span>
                        <label class="check">
                            <input type="checkbox" name="dry_run" value="1">
                            <span>Dry run: cuma tampilkan rencana, tidak mengirim</span>
                        </label>
                    </div>
                </div>
                <button type="submit" class="btn">Jalankan promo sekarang</button>
            </form>
        <?php else: ?>
            <p class="empty">Simpan koneksi GitHub dulu di bawah.</p>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head">
            <h2>Laporan run terakhir</h2>
            <?php if ($promo !== []): ?>
                <span class="muted tab">tahap: <?= e((string) ($promo['stage'] ?? '-')) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($promo !== []): ?>
            <p class="muted">
                <?= e((string) ($promo['detail'] ?? 'tanpa keterangan')) ?>
                <?php if (!empty($promo['at'])): ?>
                    &middot; <?= e(date('d M H:i', strtotime((string) $promo['at']) + 7 * 3600)) ?> WIB
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if ($lastRun === ''): ?>
            <p class="empty">Belum ada laporan. Jalankan sekali dari tab Actions di GitHub, satu laporan baru muncul tiap run.</p>
        <?php else: ?>
            <p class="hint">Isi pesan pengirim promo dari run paling baru, apa adanya.</p>
            <pre class="logbox"><?php
            $runLines = preg_split('/\R/', $lastRun) ?: [];
            $runLines = array_slice($runLines, -30);
            foreach ($runLines as $line):
                $bad = str_contains($line, 'gagal') || str_contains($line, 'ditolak') || str_contains($line, 'floodwait');
                $ok = str_contains($line, 'masuk') || str_contains($line, 'terkirim');
                ?><span class="<?= $bad ? 'line-err' : ($ok ? 'line-ok' : '') ?>"><?= e($line) ?></span><?php echo "\n"; endforeach; ?></pre>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Koneksi GitHub</h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="tg-settings-save">
            <div class="field-row">
                <label class="field">
                    <span class="label">Repo</span>
                    <input class="input" name="tg_repo" value="<?= e($repo) ?>" placeholder="reykadiva/ArkPrem">
                </label>
                <label class="field">
                    <span class="label">Branch</span>
                    <input class="input tab" name="tg_branch" value="<?= e($branch) ?>" placeholder="main">
                </label>
            </div>
            <label class="field">
                <span class="label">Token GitHub</span>
                <input class="input" type="password" name="tg_gh_token" value="" placeholder="<?= $hasToken ? 'sudah tersimpan, isi kalau mau ganti' : 'ghp_...' ?>">
                <span class="hint">fine-grained token, scope Contents read and write, cuma buat repo ini. disimpan terenkripsi, ga pernah ditampilin lagi.</span>
            </label>
            <button type="submit" class="btn">Simpan koneksi</button>
        </form>
    </section>

    <section class="card">
        <div class="card-head">
            <h2>Pengaturan pengirim</h2>
            <span class="muted tab">level tangga <?= (int) ($rampLevel) ?></span>
        </div>
        <p class="muted">Semua angka di sini dibaca pengirim tiap kali jalan. Tidak perlu buka GitHub sama sekali.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="tg-config-save">
            <label class="check">
                <input type="checkbox" name="enabled" value="1" <?= !empty($config['enabled']) ? 'checked' : '' ?>>
                <span>Pengirim nyala</span>
            </label>
            <label class="check">
                <input type="checkbox" name="autojoin" value="1" <?= !empty($config['autojoin']) ? 'checked' : '' ?>>
                <span>Join grup otomatis sebelum kirim</span>
            </label>
            <label class="check">
                <input type="checkbox" name="join_first" value="1" <?= !empty($config['join_first']) ? 'checked' : '' ?>>
                <span>Kalau masih ada grup yang belum diikuti, run ini hanya join dulu</span>
            </label>
            <div class="field-row">
                <label class="field">
                    <span class="label">Maks pesan per slot</span>
                    <input class="input tab" type="number" name="per_run_max" min="1" max="500" value="<?= e((string) ($config['per_run_max'] ?? 48)) ?>">
                    <span class="hint">batas atas tangga. 48 berarti semua target aktif kena tiap slot.</span>
                </label>
                <label class="field">
                    <span class="label">Maks pesan per hari</span>
                    <input class="input tab" type="number" name="daily_cap" min="1" max="2000" value="<?= e((string) ($config['daily_cap'] ?? 192)) ?>">
                    <span class="hint">rem keras. lewat dari ini, run berhenti sampai besok.</span>
                </label>
            </div>
            <label class="check">
                <input type="checkbox" name="use_ramp" value="1" <?= !empty($config['use_ramp']) ? 'checked' : '' ?>>
                <span>Pakai tangga pemanasan: mulai sedikit per slot lalu naik pelan-pelan</span>
            </label>
            <div class="field-row">
                <label class="field">
                    <span class="label">Mulai dari (per slot)</span>
                    <input class="input tab" type="number" name="base_per_run" min="1" max="200" value="<?= e((string) ($config['base_per_run'] ?? 8)) ?>">
                </label>
                <label class="field">
                    <span class="label">Naik berapa</span>
                    <input class="input tab" type="number" name="step_per_run" min="0" max="200" value="<?= e((string) ($config['step_per_run'] ?? 8)) ?>">
                </label>
                <label class="field">
                    <span class="label">Naik tiap berapa hari</span>
                    <input class="input tab" type="number" name="ramp_days" min="1" max="60" value="<?= e((string) ($config['ramp_days'] ?? 1)) ?>">
                </label>
            </div>
            <div class="field-row">
                <label class="field">
                    <span class="label">Maks join per run</span>
                    <input class="input tab" type="number" name="max_join" min="0" max="100" value="<?= e((string) ($config['max_join'] ?? 10)) ?>">
                </label>
                <label class="field">
                    <span class="label">Jeda antar pesan (detik)</span>
                    <input class="input tab" type="number" name="gap_min" min="5" max="3600" value="<?= e((string) (($config['gap_seconds'][0] ?? 40))) ?>">
                </label>
                <label class="field">
                    <span class="label">sampai</span>
                    <input class="input tab" type="number" name="gap_max" min="10" max="7200" value="<?= e((string) (($config['gap_seconds'][1] ?? 150))) ?>">
                </label>
            </div>
            <div class="field-row">
                <label class="field">
                    <span class="label">Jeda sebelum grup baru dikirimi (menit)</span>
                    <input class="input tab" type="number" name="min_join_age_min" min="0" max="1440" value="<?= e((string) ($config['min_join_age_min'] ?? 30)) ?>">
                    <span class="hint">grup yang baru diikuti ditunda dulu, dikirimi di slot berikutnya. 0 berarti langsung kirim.</span>
                </label>
            </div>
            <fieldset class="field">
                <legend class="label">Jenis teks per slot</legend>
                <div class="field-row">
                    <?php foreach (['08:00', '12:00', '16:00', '20:00'] as $slot):
                        $key = 'slot_' . str_replace(':', '', $slot);
                        $now = (string) (($config['slots'][$slot] ?? '') ?: ($slot === '12:00' || $slot === '20:00' ? 'buyer' : 'reseller'));
                        ?>
                        <label class="field">
                            <span class="label"><?= e($slot) ?> WIB</span>
                            <select class="input" name="<?= e($key) ?>">
                                <option value="buyer" <?= $now === 'buyer' ? 'selected' : '' ?>>buyer</option>
                                <option value="reseller" <?= $now === 'reseller' ? 'selected' : '' ?>>reseller</option>
                            </select>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="field">
                <legend class="label">Pemindai grup</legend>
                <label class="check">
                    <input type="checkbox" name="discover_enabled" value="1" <?= !empty($config['discover']['enabled']) ? 'checked' : '' ?>>
                    <span>Cari grup baru dan bersihkan grup mati otomatis, tiap 2 jam</span>
                </label>
                <div class="field-row">
                    <label class="field">
                        <span class="label">Grup baru per hari</span>
                        <input class="input tab" type="number" name="discover_daily" min="0" max="50" value="<?= e((string) (($config['discover']['daily_new'] ?? 5))) ?>">
                        <span class="hint">maksimal grup baru yang ditambahkan tiap hari.</span>
                    </label>
                    <label class="field">
                        <span class="label">Grup dicek per putaran</span>
                        <input class="input tab" type="number" name="discover_maintain" min="0" max="100" value="<?= e((string) (($config['discover']['maintain_per_run'] ?? 15))) ?>">
                        <span class="hint">berapa target lama diperiksa ulang tiap 2 jam, buat buang yang mati.</span>
                    </label>
                </div>
                <label class="field">
                    <span class="label">Kata kunci pencarian</span>
                    <textarea class="input" name="discover_queries" rows="5"><?= e(implode("\n", (array) ($config['discover']['queries'] ?? []))) ?></textarea>
                    <span class="hint">satu per baris. dipakai pencarian global Telegram buat cari grup baru.</span>
                </label>
            </fieldset>
            <fieldset class="field">
                <legend class="label">Balas otomatis DM</legend>
                <label class="check">
                    <input type="checkbox" name="autoreply_enabled" value="1" <?= !empty($config['autoreply']['enabled']) ? 'checked' : '' ?>>
                    <span>Balas setiap DM masuk ke akun promo, sekali per orang</span>
                </label>
                <div class="field-row">
                    <label class="field">
                        <span class="label">Jeda per orang (jam)</span>
                        <input class="input tab" type="number" name="autoreply_cooldown" min="1" max="168" value="<?= e((string) (($config['autoreply']['cooldown_hours'] ?? 12))) ?>">
                    </label>
                    <label class="field">
                        <span class="label">Maks balasan per putaran</span>
                        <input class="input tab" type="number" name="autoreply_max" min="1" max="100" value="<?= e((string) (($config['autoreply']['max_per_run'] ?? 20))) ?>">
                    </label>
                    <label class="field">
                        <span class="label">Chat diperiksa</span>
                        <input class="input tab" type="number" name="autoreply_dialogs" min="20" max="500" value="<?= e((string) (($config['autoreply']['dialogs_limit'] ?? 150))) ?>">
                    </label>
                </div>
                <label class="field">
                    <span class="label">Teks balasan</span>
                    <textarea class="input" name="autoreply_text" rows="5"><?= e((string) (($config['autoreply']['text'] ?? ''))) ?></textarea>
                    <span class="hint">dikirim apa adanya, baris baru dipertahankan. pesan yang masuk sebelum fitur ini nyala tidak dibalas.</span>
                </label>
            </fieldset>
            <button type="submit" class="btn">Simpan pengaturan</button>
        </form>
        <form method="post" class="inline-form">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="tg-ramp-bump">
            <button type="submit" class="btn btn-ghost">Naikkan level sekarang</button>
        </form>
    </section>
    <?php if ($loaded): ?>
    <section class="card">
        <div class="card-head">
            <h2>Katalog dari Threads</h2>
            <span class="muted tab"><?= $campaign === [] ? 'belum sinkron' : 'tersinkron' ?></span>
        </div>
        <p class="muted">Pengirim Telegram pakai teks dan gambar yang sama dengan Threads. Sinkron sekali di sini setiap habis ngedit template Threads.</p>
        <?php
        $slotKinds = ['08:00' => 'reseller', '12:00' => 'buyer', '16:00' => 'reseller', '20:00' => 'buyer'];
        $slotData = is_array($campaign['slots'] ?? null) ? $campaign['slots'] : [];
        ?>
        <table class="table">
            <thead><tr><th>slot</th><th>jenis</th><th>teks</th><th>gambar</th></tr></thead>
            <tbody>
            <?php foreach ($slotKinds as $slot => $kind):
                $block = is_array($slotData[$slot] ?? null) ? $slotData[$slot] : [];
                $textCount = count(is_array($block['texts'] ?? null) ? $block['texts'] : []);
                $imgCount = count(is_array($block['images'] ?? null) ? $block['images'] : []);
                ?>
                <tr>
                    <td><?= e($slot) ?> WIB</td>
                    <td><?= e($kind) ?></td>
                    <td><?= $textCount === 0 ? 'kosong' : $textCount . ' teks' ?></td>
                    <td><?= $imgCount === 0 ? 'tanpa gambar' : $imgCount . ' gambar' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="tg-campaign-sync">
            <button type="submit" class="btn">Sinkron katalog dari Threads</button>
        </form>
    </section>



    <section class="card">
        <div class="card-head">
            <h2>Daftar grup</h2>
            <span class="muted tab"><?= count($targets) ?> grup<?= $verifyCount > 0 ? ', ' . $verifyCount . ' tidak bisa menulis' : '' ?></span>
        </div>
        <p class="muted">Centang aktif buat ikut dikirimi. Centang hapus buat buang grup yang mati atau nolak promo. Dua-duanya baru berlaku setelah disimpan.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="do" value="tg-targets-save">
            <div class="scroll-x">
                <table class="table">
                    <thead>
                        <tr><th>aktif</th><th>hapus</th><th>username</th><th>catatan</th><th>terakhir kirim</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($targets as $index => $row):
                        $name = (string) ($row['username'] ?? '');
                        if ($name === '') {
                            continue;
                        }
                        $meta = is_array($state['targets'][$name] ?? null) ? $state['targets'][$name] : [];
                        ?>
                        <tr>
                            <td><input type="checkbox" name="on[<?= (int) $index ?>]" value="1" <?= !empty($row['enabled']) ? 'checked' : '' ?>></td>
                            <td><input type="checkbox" name="del[<?= (int) $index ?>]" value="1"></td>
                            <td><code><?= e($name) ?></code></td>
                            <td class="muted"><?php if (isset($verify[$name])): ?><strong>tidak bisa menulis</strong> / <?php endif; ?><?= e((string) ($row['note'] ?? '')) ?><?= !empty($meta['skip_reason']) ? ' / ' . e((string) $meta['skip_reason']) : '' ?></td>
                            <td class="muted"><?= e((string) ($meta['last_sent'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <label class="field">
                <span class="label">Tambah grup baru</span>
                <textarea class="input" name="new_targets" rows="3" placeholder="@namagrup atau namagrup, satu per baris atau pisah koma"></textarea>
                <span class="hint">username doang, tanpa https://t.me/. yang baru masuk langsung aktif.</span>
            </label>
            <button type="submit" class="btn">Simpan daftar grup</button>
        </form>
    </section>
    <?php endif; ?>
    <?php
    render('Telegram', 'telegram', (string) ob_get_clean());
}
