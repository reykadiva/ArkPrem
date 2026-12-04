<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$logger = new Logger('backup');

$result = (new Backup($store, new Http(120), $logger))->send(array_key_exists('with-key', getopt('', ['with-key'])));

if ($result['ok']) {
    $logger->info($result['info']);
    exit(0);
}

$logger->error($result['info']);
exit(1);
