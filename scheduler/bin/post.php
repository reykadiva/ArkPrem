<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$opts = getopt('', ['dry-run', 'simulate', 'force', 'id:']);
$dryRun = array_key_exists('dry-run', $opts);
$simulate = array_key_exists('simulate', $opts);
$force = array_key_exists('force', $opts);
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
    $now = new DateTimeImmutable('now');
    $grace = (int) $store->setting('grace_minutes', 90);
    $failures = [];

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
            $id = $simulate ? 'simulated' : $publisher->send($channel, $text, (string) ($group['image'] ?? ''));
            $store->record($key, (string) $group['name'], $channel, true, $id);
            $store->advanceCursor((string) $group['id']);
            $logger->info(sprintf(
                '%s %s %s teks#%d terkirim id=%s',
                $at->format('Y-m-d H:i'),
                $channel,
                $group['name'],
                $index + 1,
                $id
            ));
        } catch (Throwable $e) {
            $store->record($key, (string) $group['name'], $channel, false, $e->getMessage());
            $failures[] = sprintf('%s %s: %s', $channel, $group['name'], $e->getMessage());
            $logger->error(sprintf(
                '%s %s %s teks#%d gagal: %s',
                $at->format('Y-m-d H:i'),
                $channel,
                $group['name'],
                $index + 1,
                $e->getMessage()
            ));
        }
    }

    if (!$dryRun) {
        $store->markRun();
        $store->save();
    }

    if ($failures !== [] && !$dryRun) {
        $notify->failures($failures);
    }
} catch (Throwable $e) {
    $logger->error('fatal: ' . $e->getMessage());
    try {
        (new Notify($store, new Http(), $logger))->send('arkprem scheduler mati di tengah jalan: ' . $e->getMessage());
    } catch (Throwable) {
    }
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
