<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$opts = getopt('', ['dry-run', 'simulate', 'force', 'id:', 'no-notify']);
$dryRun = array_key_exists('dry-run', $opts);
$simulate = array_key_exists('simulate', $opts);
$force = array_key_exists('force', $opts);
$noNotify = array_key_exists('no-notify', $opts);
$onlyId = isset($opts['id']) ? (string) $opts['id'] : null;

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$logger = new Logger('post');

$storage = APP_ROOT . '/storage';
if (!is_dir($storage)) {
    @mkdir($storage, 0775, true);
}

$lock = @fopen($storage . '/run.lock', 'c');
if ($lock === false) {
    $logger->error('storage ga bisa ditulis, cek permission folder storage');
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    $logger->warn('run sebelumnya masih jalan, keluar');
    exit(0);
}

try {
    if ($store->setting('paused', false) && !$force) {
        if (!$dryRun) {
            $store->markRun();
            $store->save();
        }
        exit(0);
    }

    $publisher = new Publisher($store, $logger);
    $notify = new Notify($store, new Http(), $logger);
    $mode = $notify->mode();
    $now = new DateTimeImmutable('now');
    $grace = (int) $store->setting('grace_minutes', 90);
    $sent = [];
    $failed = [];

    foreach ($store->groups() as $group) {
        if ($onlyId !== null && $group['id'] !== $onlyId) {
            continue;
        }
        if (!$group['enabled']) {
            continue;
        }

        $channel = (string) $group['channel'];
        if (empty($store->channel($channel)['enabled'])) {
            $logger->warn(sprintf('%s: channel %s lagi dimatikan di Pengaturan', $group['name'], $channel));
            continue;
        }

        if ($force) {
            $at = $now;
        } else {
            $due = Schedule::due($group, $now, $grace);
            if ($due === null) {
                continue;
            }
            $at = $due['at'];
        }

        $key = Schedule::key($group, $at);
        if (!$force && $store->posted($key, $channel)) {
            continue;
        }

        $texts = $group['texts'];
        if ($texts === []) {
            continue;
        }
        $index = ((int) ($group['cursor'] ?? 0)) % count($texts);
        $text = $texts[$index];
        $context = [
            'group' => (string) $group['name'],
            'channel' => $channel,
            'slot' => $at->format('Y-m-d H:i'),
            'index' => $index + 1,
            'total' => count($texts),
            'chars' => Str::len($text),
            'limit' => Publisher::limit($channel),
        ];

        if ($dryRun) {
            $logger->info(sprintf(
                '[dry-run] %s %s %s teks#%d/%d (%d char)%s',
                $at->format('Y-m-d H:i'),
                $channel,
                $group['name'],
                $index + 1,
                count($texts),
                Str::len($text),
                (string) ($group['image'] ?? '') !== '' && $channel === 'threads' ? ' + gambar' : ''
            ));
            continue;
        }

        try {
            $result = $simulate
                ? [
                    'channel' => $channel,
                    'id' => 'simulated',
                    'chars' => Str::len($text),
                    'limit' => Publisher::limit($channel),
                    'media' => '',
                    'ms' => 0,
                ]
                : $publisher->send($channel, $text, (string) ($group['image'] ?? ''));

            $store->record($key, (string) $group['name'], $channel, true, (string) $result['id']);
            $store->advanceCursor((string) $group['id']);
            $logger->info(sprintf(
                '%s %s %s teks#%d terkirim id=%s (%d char, %s)',
                $at->format('Y-m-d H:i'),
                $channel,
                $group['name'],
                $index + 1,
                $result['id'],
                $result['chars'],
                $result['media'] === '' ? 'tanpa gambar' : 'gambar ' . $result['media']
            ));

            if (!$simulate) {
                $sent[] = $context + ['result' => $result];
                if (!$noNotify && $mode === 'detail') {
                    $notify->posted($context + ['result' => $result]);
                }
            }
        } catch (Throwable $e) {
            $error = $e instanceof PublishException
                ? $e
                : new PublishException(PublishException::NETWORK, $e->getMessage());

            $store->record($key, (string) $group['name'], $channel, false, $error->short());
            $logger->error(sprintf(
                '%s %s %s teks#%d gagal [%s]: %s%s',
                $at->format('Y-m-d H:i'),
                $channel,
                $group['name'],
                $index + 1,
                $error->stage,
                $error->getMessage(),
                $error->detail === '' ? '' : ' | ' . $error->detail
            ));

            if (!$simulate) {
                $failed[] = $context + ['error' => $error];
                if (!$noNotify && $mode === 'detail') {
                    $notify->failed($context, $error);
                }
            }
        }
    }

    if (!$dryRun) {
        $store->markRun();
        $store->save();
    }

    if (!$simulate && !$noNotify && $mode === 'ringkas' && ($sent !== [] || $failed !== [])) {
        $notify->digest($now->format('H:i'), $sent, $failed);
    }
} catch (Throwable $e) {
    $logger->error('fatal: ' . $e->getMessage());
    try {
        (new Notify($store, new Http(), $logger))->fatal($e->getMessage());
    } catch (Throwable) {
    }
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
