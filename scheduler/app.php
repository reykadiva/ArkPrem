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
        'x' => trim((string) ($store->channel('x')['oauth2_access_token'] ?? '')) !== '',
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

if ($route === 'xauth') {
    $channelX = $store->channel('x');
    $clientId = trim((string) ($channelX['oauth2_client_id'] ?? '')) ?: trim((string) ($channelX['consumer_key'] ?? ''));
    $clientSecret = trim((string) ($channelX['oauth2_client_secret'] ?? ''));
    $redirect = trim((string) $store->setting('x_redirect_uri', ''))
        ?: 'https://arkprem.web.id/scheduler.php?r=xauth';
    $pkce = is_array($_SESSION['x_pkce'] ?? null) ? $_SESSION['x_pkce'] : null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            flash('bad', 'form kedaluwarsa, coba lagi');
            go('xauth');
        }

        $action = (string) ($_POST['do'] ?? '');

        if ($action === 'x-auth-start') {
            $redirect = trim((string) ($_POST['redirect_uri'] ?? '')) ?: $redirect;
            $store->applySettings(['x_redirect_uri' => $redirect]);
            $store->save();
            $verifier = X::newVerifier();
            $_SESSION['x_pkce'] = ['verifier' => $verifier, 'state' => bin2hex(random_bytes(16)), 'at' => time()];
            header('Location: ' . (new X(new Http()))->authorizeUrl(
                $clientId,
                $redirect,
                (string) $_SESSION['x_pkce']['state'],
                X::challenge($verifier)
            ));
            exit;
        }

        if ($action === 'x-auth-finish') {
            $pasted = trim((string) ($_POST['callback'] ?? ''));
            $query = (string) parse_url($pasted, PHP_URL_QUERY);
            parse_str($query !== '' ? $query : $pasted, $params);
            $_GET['code'] = (string) ($params['code'] ?? '');
            $_GET['state'] = (string) ($params['state'] ?? '');
            $_GET['error'] = (string) ($params['error'] ?? '');
        }
    }

    $code = (string) ($_GET['code'] ?? '');
    $state = (string) ($_GET['state'] ?? '');
    $denied = (string) ($_GET['error'] ?? '');

    if ($denied !== '') {
        flash('bad', 'x nolak otorisasi: ' . $denied);
        go('xauth');
    }

    if ($code !== '') {
        if ($pkce === null) {
            flash('bad', 'sesi otorisasi ilang, mulai dari langkah 1 lagi');
            go('xauth');
        }
        if ($state !== '' && !hash_equals((string) $pkce['state'], $state)) {
            flash('bad', 'state ga cocok, mulai dari langkah 1 lagi');
            go('xauth');
        }

        try {
            $token = (new X(new Http(60)))->exchangeCode(
                $code,
                (string) $pkce['verifier'],
                $clientId,
                $clientSecret,
                $redirect
            );
            $store->applySettings(['channels' => ['x' => [
                'oauth2_access_token' => $token['access_token'],
                'oauth2_refresh_token' => $token['refresh_token'],
                'oauth2_issued_at' => date('c'),
            ]]]);
            $store->unblockChannel('x');
            $store->save();
            unset($_SESSION['x_pkce']);
            flash('ok', 'token x baru kesimpen, klik Tes X buat mastiin');
        } catch (PublishException $e) {
            $detail = $e->detail === '' ? '' : ': ' . Str::cut($e->detail, 220);
            flash('bad', $e->getMessage() . $detail);
        }
        go('xauth');
    }

    renderXAuth($store, $clientId, $redirect, $pkce !== null);
    exit;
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

            case 'tg-templates-save':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $texts = [];
                foreach ((array) ($_POST['tpl'] ?? []) as $row) {
                    $text = trim(str_replace("\r", '', (string) $row));
                    if ($text !== '') {
                        $texts[] = $text;
                    }
                }
                if (count($texts) === 0) {
                    flash('bad', 'semua template kosong, ga ada yang disimpan');
                    go('telegram');
                }
                $payload = json_encode([
                    'version' => 2,
                    'note' => 'Template promo arkprem. {link} diganti otomatis jadi https://arkprem.web.id/?ref=tg_<username>.',
                    'templates' => $texts,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/templates.json', $payload . "\n", 'chore(telegram): update template dari panel admin');
                flash($ok ? 'ok' : 'bad', $ok ? count($texts) . ' template disimpan, run berikutnya langsung pakai' : 'gagal commit ke github, cek token');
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
                foreach ($rows as $row) {
                    $name = (string) ($row['username'] ?? '');
                    if ($name === '' || isset($drop[$name])) {
                        if ($name !== '') {
                            $deleted++;
                        }
                        continue;
                    }
                    $row['enabled'] = isset($keepOn[$name]);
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

            case 'tg-image-upload':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $file = $_FILES['tg_image'] ?? null;
                if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
                    flash('bad', 'ga ada file yang kekirim');
                    go('telegram');
                }
                if ((int) ($file['size'] ?? 0) > 4 * 1024 * 1024) {
                    flash('bad', 'gambar lebih dari 4MB, perkecil dulu');
                    go('telegram');
                }
                $info = @getimagesize((string) $file['tmp_name']);
                $ext = match (is_array($info) ? (int) $info[2] : 0) {
                    IMAGETYPE_PNG => 'png',
                    IMAGETYPE_JPEG => 'jpg',
                    IMAGETYPE_WEBP => 'webp',
                    default => '',
                };
                if ($ext === '') {
                    flash('bad', 'format gambar harus png, jpg, atau webp');
                    go('telegram');
                }
                $name = 'promo-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
                $binary = (string) @file_get_contents((string) $file['tmp_name']);
                $ok = $cloud->put('tools/telegram/images/' . $name, $binary, 'chore(telegram): tambah gambar promo dari panel');
                flash($ok ? 'ok' : 'bad', $ok ? 'gambar masuk repo: ' . $name : 'gagal upload gambar ke github');
                go('telegram');

            case 'tg-state-toggle':
                $cloud = TgCloud::fromStore($store);
                if (!$cloud->configured()) {
                    flash('bad', 'token github belum diisi');
                    go('telegram');
                }
                $current = $cloud->get('tools/telegram/state.json');
                $state = $current !== null ? json_decode($current['content'], true) : null;
                if (!is_array($state)) {
                    $state = ['enabled' => true, 'recent_templates' => [], 'daily' => [], 'targets' => []];
                }
                $state['enabled'] = !($state['enabled'] ?? true);
                $payload = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $ok = $cloud->put('tools/telegram/state.json', $payload . "\n", 'chore(telegram): ' . ((bool) $state['enabled'] ? 'nyalakan' : 'matikan') . ' pengirim dari panel');
                flash($ok ? 'ok' : 'bad', $ok ? ((bool) $state['enabled'] ? 'pengirim dinyalakan' : 'pengirim dimatikan') : 'gagal commit ke github');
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
                        'x' => [
                            'enabled' => !empty($_POST['x_enabled']),
                            'consumer_key' => trim((string) ($_POST['x_consumer_key'] ?? '')),
                            'consumer_secret' => trim((string) ($_POST['x_consumer_secret'] ?? '')),
                            'access_token' => trim((string) ($_POST['x_access_token'] ?? '')),
                            'access_token_secret' => trim((string) ($_POST['x_access_secret'] ?? '')),
                            'oauth2_access_token' => trim((string) ($_POST['x_oauth2_access_token'] ?? '')),
                            'oauth2_refresh_token' => trim((string) ($_POST['x_oauth2_refresh_token'] ?? '')),
                            'oauth2_client_id' => trim((string) ($_POST['x_oauth2_client_id'] ?? '')),
                            'oauth2_client_secret' => trim((string) ($_POST['x_oauth2_client_secret'] ?? '')),
                            'post_media' => !empty($_POST['x_media']),
                            'api_base' => trim((string) ($_POST['x_api_base'] ?? '')) ?: 'https://api.x.com/2',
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

            case 'test-x':
                $bearer = trim((string) ($_POST['x_oauth2_access_token'] ?? ''));
                $refresh = trim((string) ($_POST['x_oauth2_refresh_token'] ?? ''));
                $clientId = trim((string) ($_POST['x_oauth2_client_id'] ?? ''));
                $clientSecret = trim((string) ($_POST['x_oauth2_client_secret'] ?? ''));

                // tes = sekalian buktiin refresh token masih idup, karena access token cuma 2 jam
                if ($bearer !== '' && $refresh !== '' && $clientId !== '') {
                    try {
                        $fresh = (new X(new Http()))->refreshOauth2($refresh, $clientId, $clientSecret);
                        if ($fresh['access_token'] !== '') {
                            $bearer = $fresh['access_token'];
                            $store->applySettings(['channels' => ['x' => [
                                'oauth2_access_token' => $fresh['access_token'],
                                'oauth2_refresh_token' => $fresh['refresh_token'],
                                'oauth2_issued_at' => date('c'),
                            ]]]);
                            $store->save();
                        }
                    } catch (PublishException $e) {
                        $detail = $e->detail === '' ? '' : ' | ' . Str::cut($e->detail, 200);
                        flash('bad', 'refresh token ditolak: ' . $e->getMessage() . $detail);
                        go('settings');
                    }
                }

                $client = new X(
                    new Http(),
                    trim((string) ($_POST['x_consumer_key'] ?? '')),
                    trim((string) ($_POST['x_consumer_secret'] ?? '')),
                    trim((string) ($_POST['x_access_token'] ?? '')),
                    trim((string) ($_POST['x_access_secret'] ?? '')),
                    'https://api.x.com/2',
                    $bearer === '' ? null : $bearer
                );
                $me = $client->me();
                $store->unblockChannel('x');
                $store->save();
                flash('ok', 'x nyambung sebagai @' . $me['username'] . ' pakai ' . ($bearer === '' ? 'OAuth 1.0a' : 'OAuth 2.0'));
                go('settings');

            case 'channel-unblock':
                $target = (string) ($_POST['channel'] ?? '');
                if (in_array($target, ['threads', 'x'], true)) {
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
