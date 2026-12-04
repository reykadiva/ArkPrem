<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$logger = new Logger('token');

$token = (string) ($store->channel('threads')['access_token'] ?? '');
if ($token === '') {
    $logger->error('access token threads kosong, isi dulu di panel');
    exit(1);
}

try {
    $result = (new Threads(new Http()))->refresh($token);
    if ($result['access_token'] === '') {
        throw new RuntimeException('respons refresh ga ada access_token');
    }
    $store->applySettings(['channels' => ['threads' => [
        'access_token' => $result['access_token'],
        'expires_at' => date('c', time() + $result['expires_in']),
    ]]]);
    $store->save();
    $logger->info(sprintf(
        'token threads diperbarui, berlaku %d hari',
        (int) round($result['expires_in'] / 86400)
    ));
} catch (Throwable $e) {
    $logger->error('refresh gagal: ' . $e->getMessage());
    try {
        (new Notify($store, new Http(), $logger))->fatal('refresh token Threads gagal, ' . $e->getMessage());
    } catch (Throwable) {
    }
    exit(1);
}
