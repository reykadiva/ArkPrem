<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));

$gate = AdminGate::boot();
$adminMode = $gate->adminOk();
$GLOBALS['sched_admin_mode'] = $adminMode;
$GLOBALS['sched_breakglass'] = $gate->breakglassOn() && !$adminMode;

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

require __DIR__ . '/views.php';

function csrf(): string
{
    if (empty($_SESSION['sched_csrf'])) {
        $_SESSION['sched_csrf'] = bin2hex(random_bytes(16));
    }

    return $_SESSION['sched_csrf'];
}

function csrf_ok(): bool
{
    return isset($_POST['csrf'], $_SESSION['sched_csrf'])
        && hash_equals((string) $_SESSION['sched_csrf'], (string) $_POST['csrf']);
}

function go(string $route, string $extra = ''): void
{
    header('Location: ?r=' . urlencode($route) . $extra);
    exit;
}

function flash(string $type, string $text): void
{
    $_SESSION['sched_flash'] = ['type' => $type, 'text' => $text];
}

function ago(string $iso): string
{
    if ($iso === '') {
        return 'belum pernah';
    }
    $diff = time() - (int) strtotime($iso);
    if ($diff < 60) {
        return $diff . ' detik lalu';
    }
    if ($diff < 3600) {
        return intdiv($diff, 60) . ' menit lalu';
    }
    if ($diff < 86400) {
        return intdiv($diff, 3600) . ' jam lalu';
    }

    return intdiv($diff, 86400) . ' hari lalu';
}

$route = (string) ($_GET['r'] ?? 'dashboard');
$needsSetup = !$adminMode && $store->passwordHash() === '';
$authed = $adminMode || $gate->breakglassOk();

if ($route === 'asset') {
    $assets = ['app.css' => 'text/css; charset=utf-8', 'app.js' => 'application/javascript; charset=utf-8'];
    $name = basename((string) ($_GET['f'] ?? ''));
    $file = __DIR__ . '/assets/' . $name;
    if (!isset($assets[$name]) || !is_file($file)) {
        http_response_code(404);
        exit('not found');
    }
    header('Content-Type: ' . $assets[$name]);
    header('Cache-Control: public, max-age=3600');
    readfile($file);
    exit;
}

if ($route === 'pimg') {    $path = $store->uploadFile((string) ($_GET['k'] ?? ''));
    if ($path === null) {
        http_response_code(404);
        exit('not found');
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'][$ext]
        ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=86400');
    readfile($path);
    exit;
}

if ($route === 'health') {
    $keyOk = hash_equals(AdminGate::healthKey(), (string) ($_GET['k'] ?? ''));
    if (!$adminMode && !$keyOk) {
        http_response_code(403);
        exit('forbidden');
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $threads = $store->channel('threads');
    echo json_encode([
        'ok' => true,
        'cron' => (string) $store->setting('last_run', ''),
        'paused' => (bool) $store->setting('paused', false),
        'groups' => count($store->groups()),
        'threads' => trim((string) ($threads['access_token'] ?? '')) !== '',
        'secrets' => Secrets::available() ? 'enc' : 'plain',
        'history24' => $store->countSince(86400),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($route === 'key') {
    if (!$authed) {
        http_response_code(403);
        exit('forbidden');
    }
    $path = Secrets::keyFile();
    if (!is_file($path)) {
        http_response_code(404);
        exit('kunci belum dibikin');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="scheduler-store.key"');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

if (!$authed && $gate->blocked()) {
    $gate->requireAdmin();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['do'] ?? '');

    if ($adminMode) {
        if ($action === 'logout') {
            unset($_SESSION['sched_csrf'], $_SESSION['sched_flash']);
            go('dashboard');
        }
    } elseif ($action === 'setup' && $needsSetup) {
        if (!csrf_ok()) {
            flash('bad', 'form kedaluwarsa, coba lagi');
            go('setup');
        }
        $password = (string) ($_POST['password'] ?? '');
        if (Str::len($password) < 8) {
            flash('bad', 'password minimal 8 karakter');
            go('setup');
        }
        $store->setPasswordHash(password_hash($password, PASSWORD_DEFAULT));
        $store->save();
        $gate->openBreakglass();
        flash('ok', 'password darurat tersimpan');
        go('dashboard');
    } elseif ($action === 'login') {
        $fails = (int) ($_SESSION['sched_fails'] ?? 0);
        $blockedUntil = (int) ($_SESSION['sched_blocked_until'] ?? 0);
        if ($blockedUntil > time()) {
            flash('bad', 'kebanyakan percobaan. coba lagi dalam ' . ceil(($blockedUntil - time()) / 60) . ' menit');
            go('login');
        }
        if (password_verify((string) ($_POST['password'] ?? ''), $store->passwordHash())) {
            session_regenerate_id(true);
            $gate->openBreakglass();
            unset($_SESSION['sched_fails'], $_SESSION['sched_blocked_until']);
            go('dashboard');
        }
        $_SESSION['sched_fails'] = $fails + 1;
        if ($fails + 1 >= 7) {
            $_SESSION['sched_blocked_until'] = time() + 300;
        }
        flash('bad', 'password salah');
        go('login');
    } elseif ($action === 'logout') {
        $gate->closeBreakglass();
        unset($_SESSION['sched_csrf']);
        go('login');
    }

    if (!$authed || $needsSetup || !csrf_ok()) {
        flash('bad', 'sesi habis, login ulang');
        go('login');
    }

    try {
        switch ($action) {
            case 'group-save':
                $existing = (string) ($_POST['id'] ?? '') !== '' ? $store->group((string) $_POST['id']) : null;
                $images = [];
                $drop = array_map('strval', (array) ($_POST['drop'] ?? []));
                foreach ((array) ($existing['images'] ?? []) as $item) {
                    if (!in_array((string) $item, $drop, true)) {
                        $images[] = (string) $item;
                    }
                }
                $url = trim((string) ($_POST['image'] ?? ''));
                if ($url !== '') {
                    $images[] = $url;
                }
                $uploaded = handleUpload($store);
                if ($uploaded !== '') {
                    $images[] = $uploaded;
                }
                if (isset($_POST['image_clear'])) {
                    $images = [];
                }
                $saved = $store->saveGroup([
                    'id' => (string) ($_POST['id'] ?? ''),
                    'name' => $_POST['name'] ?? '',
                    'texts' => $_POST['texts'] ?? '',
                    'channel' => $_POST['channel'] ?? 'threads',
                    'images' => array_values(array_unique($images)),
                    'slots' => $_POST['slots'] ?? '',
                    'enabled' => !empty($_POST['enabled']),
                ]);
                $store->save();
                flash('ok', 'template disimpan: ' . $saved['name'] . ' (' . count($saved['texts']) . ' teks, ' . count($saved['images']) . ' gambar)');
                go('templates');

            case 'group-delete':
                $store->deleteGroup((string) ($_POST['id'] ?? ''));
                $store->save();
                flash('ok', 'template dihapus');
                go('templates');

            case 'group-toggle':
                $store->toggleGroup((string) ($_POST['id'] ?? ''));
                $store->save();
                go('templates');

            case 'group-duplicate':
                $store->duplicateGroup((string) ($_POST['id'] ?? ''));
                $store->save();
                flash('ok', 'template diduplikat');
                go('templates');

            case 'pause-toggle':
                $paused = (bool) $store->setting('paused', false);
                $store->applySettings(['paused' => !$paused]);
                $store->save();
                flash('ok', $paused ? 'jadwal jalan lagi' : 'semua jadwal dijeda');
                go(($_POST['back'] ?? 'dashboard') === 'templates' ? 'templates' : 'dashboard');

            case 'test-telegram':
                $store->applySettings([
                    'telegram_bot_token' => trim((string) ($_POST['telegram_bot_token'] ?? '')),
                    'telegram_chat_id' => trim((string) ($_POST['telegram_chat_id'] ?? '')),
                ]);
                $store->save();
                $notify = new Notify($store, new Http(), new Logger('panel'));
                $delivered = 0;
                foreach ($notify->samples() as $sample) {
                    if ($notify->send($sample)) {
                        $delivered++;
                    }
                }
                flash(
                    $delivered === 2 ? 'ok' : 'bad',
                    $delivered === 2
                        ? 'dua contoh notifikasi kekirim, cek telegram'
                        : 'cuma ' . $delivered . ' dari 2 pesan yang nyampe, cek token bot dan chat id'
                );
                go('settings');

            case 'backup-now':
                $result = (new Backup($store, new Http(120), new Logger('panel')))
                    ->send(!empty($_POST['with_key']));
                flash($result['ok'] ? 'ok' : 'bad', $result['info']);
                go('settings');

            case 'tg-settings-save':
                $store->applySettings([
                    'tg_repo' => trim((string) ($_POST['tg_repo'] ?? '')) ?: 'reykadiva/ArkPrem',
                    'tg_branch' => trim((string) ($_POST['tg_branch'] ?? '')) ?: 'main',
                ]);
                $token = trim((string) ($_POST['tg_gh_token'] ?? ''));
                if ($token !== '') {
                    $store->applySettings(['tg_gh_token' => $token]);
                }
                $store->save();
                $cloud = TgCloud::fromStore($store);
                $probe = $cloud->configured() ? $cloud->get('tools/telegram/targets.json') : null;
                flash(
                    $probe !== null ? 'ok' : 'bad',
                    $probe !== null ? 'koneksi github jalan, targets.json kebaca' : 'belum bisa baca repo, cek token dan nama repo'
                );
                go('telegram');

            case 'tg-targets-save':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $current = $cloud->get('tools/telegram/targets.json');
                if ($current === null) {
                    flash('bad', 'targets.json ga kebaca dari repo');
                    go('telegram');
                }
                $data = json_decode($current['content'], true);
                $rows = is_array($data['targets'] ?? null) ? $data['targets'] : [];
                $keepOn = (array) ($_POST['on'] ?? []);
                $drop = (array) ($_POST['del'] ?? []);
                $out = [];
                $deleted = 0;
                foreach ($rows as $index => $row) {
                    $name = (string) ($row['username'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    if (isset($drop[$index])) {
                        $deleted++;
                        continue;
                    }
                    $row['enabled'] = isset($keepOn[$index]);
                    $out[] = $row;
                }
                $known = [];
                foreach ($out as $row) {
                    $known[strtolower((string) $row['username'])] = true;
                }
                $added = 0;
                foreach (preg_split('/[\s,]+/', (string) ($_POST['new_targets'] ?? '')) ?: [] as $name) {
                    $name = ltrim(trim($name), '@');
                    if ($name === '' || !preg_match('/^[A-Za-z0-9_]{4,32}$/', $name)) {
                        continue;
                    }
                    if (isset($known[strtolower($name)])) {
                        continue;
                    }
                    $known[strtolower($name)] = true;
                    $out[] = ['username' => $name, 'enabled' => true, 'note' => 'tambah manual dari panel'];
                    $added++;
                }
                $payload = json_encode([
                    'note' => 'Username target. Channel dikirim ke grup diskusinya kalau ada. enabled=false artinya dilewati.',
                    'targets' => $out,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/targets.json', $payload . "\n", 'chore(telegram): update daftar target dari panel admin');
                $msg = $ok
                    ? count($out) . ' target tersimpan (' . $added . ' baru, ' . $deleted . ' dihapus)'
                    : 'gagal commit ke github';
                flash($ok ? 'ok' : 'bad', $msg);
                go('telegram');

            case 'tg-state-toggle':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $file = $cloud->get('tools/telegram/settings.json');
                $config = $file !== null ? json_decode($file['content'], true) : null;
                if (!is_array($config)) {
                    $config = ['enabled' => true];
                }
                $config['enabled'] = !($config['enabled'] ?? true);
                $payload = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/settings.json', $payload . "\n", 'chore(telegram): ' . ((bool) $config['enabled'] ? 'nyalakan' : 'matikan') . ' pengirim dari panel');
                flash($ok ? 'ok' : 'bad', $ok ? ((bool) $config['enabled'] ? 'pengirim dinyalakan' : 'pengirim dimatikan') : 'gagal commit ke github');
                go('telegram');

            case 'tg-config-save':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $file = $cloud->get('tools/telegram/settings.json');
                if ($file === null) {
                    flash('bad', 'settings.json ga kebaca dari repo, simpan koneksi github dulu');
                    go('telegram');
                }
                $config = json_decode($file['content'], true);
                if (!is_array($config)) {
                    $config = [];
                }
                $config['enabled'] = !empty($_POST['enabled']);
                $config['autojoin'] = !empty($_POST['autojoin']);
                $config['per_run_max'] = max(1, min(500, (int) ($_POST['per_run_max'] ?? 48)));
                $config['daily_cap'] = max(1, min(2000, (int) ($_POST['daily_cap'] ?? 192)));
                $config['base_per_run'] = max(1, min(200, (int) ($_POST['base_per_run'] ?? 8)));
                $config['step_per_run'] = max(0, min(200, (int) ($_POST['step_per_run'] ?? 8)));
                $config['ramp_days'] = max(1, min(60, (int) ($_POST['ramp_days'] ?? 1)));
                $config['use_ramp'] = !empty($_POST['use_ramp']);
                $config['max_join'] = max(0, min(100, (int) ($_POST['max_join'] ?? 10)));
                $config['min_join_age_min'] = max(0, min(1440, (int) ($_POST['min_join_age_min'] ?? 30)));
                $config['gap_seconds'] = [
                    max(5, min(3600, (int) ($_POST['gap_min'] ?? 40))),
                    max(10, min(7200, (int) ($_POST['gap_max'] ?? 150))),
                ];
                $config['join_first'] = !empty($_POST['join_first']);
                $discover = is_array($config['discover'] ?? null) ? $config['discover'] : [];
                $discover['enabled'] = !empty($_POST['discover_enabled']);
                $discover['daily_new'] = max(0, min(50, (int) ($_POST['discover_daily'] ?? 5)));
                $discover['maintain_per_run'] = max(0, min(100, (int) ($_POST['discover_maintain'] ?? 15)));
                $queries = [];
                foreach (preg_split('/\r?\n/', (string) ($_POST['discover_queries'] ?? '')) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $queries[] = $line;
                    }
                }
                if ($queries !== []) {
                    $discover['queries'] = array_values(array_unique($queries));
                }
                $config['discover'] = $discover;
                $auto = is_array($config['autoreply'] ?? null) ? $config['autoreply'] : [];
                $auto['enabled'] = !empty($_POST['autoreply_enabled']);
                $auto['cooldown_hours'] = max(1, min(168, (int) ($_POST['autoreply_cooldown'] ?? 12)));
                $auto['max_per_run'] = max(1, min(100, (int) ($_POST['autoreply_max'] ?? 20)));
                $auto['dialogs_limit'] = max(20, min(500, (int) ($_POST['autoreply_dialogs'] ?? 150)));
                $teks = trim(str_replace("\r", "", (string) ($_POST['autoreply_text'] ?? '')));
                if ($teks !== '') {
                    $auto['text'] = $teks;
                }
                $config['autoreply'] = $auto;

                $slots = [];
                foreach (['08:00', '12:00', '16:00', '20:00'] as $slot) {
                    $kind = (string) ($_POST['slot_' . str_replace(':', '', $slot)] ?? 'buyer');
                    $slots[$slot] = $kind === 'reseller' ? 'reseller' : 'buyer';
                }
                $config['slots'] = $slots;
                $payload = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/settings.json', $payload . "\n", 'chore(telegram): update pengaturan pengirim dari panel');
                flash($ok ? 'ok' : 'bad', $ok ? 'pengaturan pengirim disimpan, run berikutnya langsung pakai' : 'gagal commit pengaturan ke github');
                go('telegram');

            case 'tg-ramp-bump':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $file = $cloud->get('tools/telegram/state.json');
                $state = $file !== null ? json_decode($file['content'], true) : null;
                if (!is_array($state)) {
                    $state = ['enabled' => true, 'daily' => [], 'targets' => []];
                }
                $ramp = is_array($state['ramp'] ?? null) ? $state['ramp'] : [];
                $ramp['level'] = (int) ($ramp['level'] ?? 0) + 1;
                $ramp['last_bump'] = date('c');
                $ramp['floods'] = 0;
                $state['ramp'] = $ramp;
                $payload = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/state.json', $payload . "\n", 'chore(telegram): naikkan level tangga dari panel');
                flash($ok ? 'ok' : 'bad', $ok ? 'level tangga sekarang ' . (int) $ramp['level'] : 'gagal commit ke github');
                go('telegram');

            case 'tg-run-now':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $inputs = ['dry_run' => !empty($_POST['dry_run'])];
                $slot = trim((string) ($_POST['force_slot'] ?? ''));
                if ($slot !== '') {
                    $inputs['force_slot'] = $slot;
                }
                $ok = $cloud->dispatch('telegram-promo.yml', $inputs);
                if (!$ok) {
                    flash('bad', 'gagal memicu run. cek token github dan nama repo di bawah');
                } elseif (!empty($inputs['dry_run'])) {
                    flash('ok', 'dry run dipicu. cuma lihat, tidak ada yang dikirim');
                } elseif ($slot !== '') {
                    flash('ok', 'run dipicu untuk slot ' . $slot . '. hasilnya muncul di laporan run terakhir');
                } else {
                    flash('ok', 'run dipicu mengikuti jam slot sekarang. hasilnya muncul di laporan run terakhir');
                }
                go('telegram');

            case 'tg-campaign-sync':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $base = rtrim((string) $store->setting('base_url', ''), '/');
                if ($base === '') {
                    $base = 'https://arkprem.web.id';
                }
                $pools = [
                    'buyer' => ['texts' => [], 'images' => []],
                    'reseller' => ['texts' => [], 'images' => []],
                ];
                $mapped = 0;
                foreach ($store->groups() as $group) {
                    if ((string) ($group['channel'] ?? 'threads') !== 'threads') {
                        continue;
                    }
                    $name = strtolower((string) ($group['name'] ?? ''));
                    $kind = str_contains($name, 'reseller') ? 'reseller' : (str_contains($name, 'buyer') ? 'buyer' : '');
                    if ($kind === '') {
                        continue;
                    }
                    $mapped++;
                    foreach ((array) ($group['texts'] ?? []) as $text) {
                        $text = trim((string) $text);
                        if ($text !== '') {
                            $pools[$kind]['texts'][] = $text;
                        }
                    }
                    foreach ((array) ($group['images'] ?? []) as $image) {
                        $image = (string) $image;
                        if ($image === '') {
                            continue;
                        }
                        $pools[$kind]['images'][] = str_starts_with($image, 'upload:')
                            ? $base . '/scheduler.php?r=pimg&k=' . rawurlencode(substr($image, 7))
                            : $image;
                    }
                }
                if ($mapped === 0) {
                    flash('bad', 'ga ada grup Threads yang namanya mengandung buyer atau reseller, jadi katalognya ga bisa ditentukan');
                    go('telegram');
                }
                foreach (['buyer', 'reseller'] as $kind) {
                    if ($pools[$kind]['texts'] === []) {
                        $other = $kind === 'buyer' ? 'reseller' : 'buyer';
                        $pools[$kind] = $pools[$other];
                    }
                    $pools[$kind]['texts'] = array_values(array_unique($pools[$kind]['texts']));
                    $pools[$kind]['images'] = array_values(array_unique($pools[$kind]['images']));
                }
                $campaign = [
                    'generatedAt' => date('c'),
                    'source' => 'scheduler threads',
                    'slots' => [],
                ];
                foreach (['08:00' => 'reseller', '12:00' => 'buyer', '16:00' => 'reseller', '20:00' => 'buyer'] as $slot => $kind) {
                    $campaign['slots'][$slot] = [
                        'kind' => $kind,
                        'texts' => $pools[$kind]['texts'],
                        'images' => $pools[$kind]['images'],
                    ];
                }
                $payload = json_encode($campaign, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/campaign.json', $payload . "\n", 'chore(telegram): sinkron katalog dari threads');
                flash(
                    $ok ? 'ok' : 'bad',
                    $ok
                        ? sprintf(
                            'katalog tersinkron: %d teks reseller, %d teks buyer, %d gambar',
                            count($pools['reseller']['texts']),
                            count($pools['buyer']['texts']),
                            count(array_unique(array_merge($pools['buyer']['images'], $pools['reseller']['images'])))
                        )
                        : 'gagal commit katalog ke github'
                );
                go('telegram');

            case 'settings-save':                $patch = [
                    'timezone' => (string) ($_POST['timezone'] ?? 'Asia/Jakarta'),
                    'grace_minutes' => max(5, min(720, (int) ($_POST['grace_minutes'] ?? 90))),
                    'base_url' => rtrim(trim((string) ($_POST['base_url'] ?? '')), '/'),
                    'telegram_bot_token' => trim((string) ($_POST['telegram_bot_token'] ?? '')),
                    'telegram_chat_id' => trim((string) ($_POST['telegram_chat_id'] ?? '')),
                    'telegram_notify_success' => !empty($_POST['telegram_notify_success']),
                    'telegram_notify_failure' => !empty($_POST['telegram_notify_failure']),
                    'telegram_mode' => (string) ($_POST['telegram_mode'] ?? 'detail') === 'ringkas' ? 'ringkas' : 'detail',
                    'jitter_seconds' => max(0, min(600, (int) ($_POST['jitter_seconds'] ?? 0))),
                    'healthcheck_url' => trim((string) ($_POST['healthcheck_url'] ?? '')),
                    'healthcheck_fail_url' => trim((string) ($_POST['healthcheck_fail_url'] ?? '')),
                    'log_retention_days' => max(0, min(3650, (int) ($_POST['log_retention_days'] ?? 180))),
                    'channels' => [
                        'threads' => [
                            'enabled' => !empty($_POST['threads_enabled']),
                            'user_id' => trim((string) ($_POST['threads_user_id'] ?? '')),
                            'access_token' => trim((string) ($_POST['threads_token'] ?? '')),
                        ],
                    ],
                ];
                $store->applySettings($patch);

                $newPassword = (string) ($_POST['new_password'] ?? '');
                if ($newPassword !== '') {
                    if (Str::len($newPassword) < 8) {
                        throw new RuntimeException('password baru minimal 8 karakter');
                    }
                    $store->setPasswordHash(password_hash($newPassword, PASSWORD_DEFAULT));
                }

                $store->save();
                flash('ok', 'pengaturan disimpan');
                go('settings');

            case 'test-threads':
                $token = trim((string) ($_POST['threads_token'] ?? ''));
                $client = new Threads(new Http(60));
                $profile = $client->profile($token);
                $container = $client->checkContainer($profile['id'], $token);
                $store->applySettings(['channels' => ['threads' => [
                    'access_token' => $token,
                    'user_id' => $profile['id'],
                ]]]);
                $store->unblockChannel('threads');
                $store->save();
                flash('ok', 'threads nyambung sebagai @' . $profile['username'] . ', container dan cek status jalan (id ' . $container . ')');
                go('settings');

            case 'channel-unblock':
                $target = (string) ($_POST['channel'] ?? '');
                if ($target === 'threads') {
                    $store->unblockChannel($target);
                    $store->save();
                    flash('ok', 'kanal ' . $target . ' nyala lagi, cron coba di putaran berikutnya');
                }
                go('dashboard');

            default:
                flash('bad', 'aksi ga dikenal');
                go('dashboard');
        }
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if ($e instanceof PublishException && $e->detail !== '') {
            $message .= ': ' . Str::cut($e->detail, 200);
        }
        flash('bad', $message);
        go($action === 'group-save' ? 'templates' : 'settings');
    }
}

function handleUpload(Store $store): string
{
    $file = $_FILES['image_file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('upload gagal, kode ' . $file['error']);
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('gambar lebih dari 5MB');
    }

    $info = @getimagesize($file['tmp_name']);
    if ($info === false) {
        throw new RuntimeException('file itu bukan gambar');
    }

    $ext = match ($info[2]) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF => 'gif',
        default => throw new RuntimeException('format gambar ga didukung, pakai jpg atau png'),
    };

    $dir = APP_ROOT . '/data/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $key = bin2hex(random_bytes(12));
    $name = $key . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('ga bisa simpan gambar ke folder data/uploads');
    }
    $store->addUpload($key, $name);

    return 'upload:' . $key;
}

if (!$authed) {
    if ($needsSetup) {
        renderSetup();
        exit;
    }
    renderLogin();
    exit;
}

switch ($route) {
    case 'templates':
        renderTemplates($store);
        break;
    case 'telegram':
        renderTelegram($store);
        break;
    case 'editor':
        $id = (string) ($_GET['id'] ?? '');
        renderEditor($store, $id === '' ? null : $store->group($id));
        break;
    case 'history':
        renderHistory($store);
        break;
    case 'logs':
        renderLogs();
        break;
    case 'settings':
        renderSettings($store);
        break;
    default:
        renderDashboard($store);
}
