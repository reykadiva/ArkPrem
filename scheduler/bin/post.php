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

    foreach ($store->templates() as $template) {
        if ($onlyId !== null && $template['id'] !== $onlyId) {
            continue;
        }
        if (!$template['enabled']) {
            continue;
        }

        $occurrence = $force ? $now : Schedule::due($template, $now, $grace);
        if ($occurrence === null) {
            continue;
        }

        $key = Schedule::key($template, $occurrence);

        foreach ($template['channels'] as $channel) {
            if (empty($store->channel($channel)['enabled'])) {
                $logger->warn(sprintf('%s: channel %s lagi dimatikan di Pengaturan', $template['name'], $channel));
                continue;
            }
            if (!$force && $store->posted($key, $channel)) {
                continue;
            }

            if ($dryRun) {
                $logger->info(sprintf(
                    '[dry-run] %s %s %s (%d char)%s',
                    $occurrence->format('Y-m-d H:i'),
                    $channel,
                    $template['name'],
                    Str::len((string) $template['body']),
                    (string) ($template['image'] ?? '') !== '' ? ' + gambar' : ''
                ));
                continue;
            }

            try {
                $id = $simulate ? 'simulated' : $publisher->send($channel, $template);
                $store->record($key, $template, $channel, true, $id);
                $logger->info(sprintf(
                    '%s %s %s terkirim id=%s',
                    $occurrence->format('Y-m-d H:i'),
                    $channel,
                    $template['name'],
                    $id
                ));
            } catch (Throwable $e) {
                $store->record($key, $template, $channel, false, $e->getMessage());
                $failures[] = sprintf('%s %s: %s', $channel, $template['name'], $e->getMessage());
                $logger->error(sprintf(
                    '%s %s %s gagal: %s',
                    $occurrence->format('Y-m-d H:i'),
                    $channel,
                    $template['name'],
                    $e->getMessage()
                ));
            }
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
