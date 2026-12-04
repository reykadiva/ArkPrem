<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$opts = getopt('', ['with-key']);
$withKey = array_key_exists('with-key', $opts);

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$logger = new Logger('backup');
$notify = new Notify($store, new Http(60), $logger);

if (!$notify->configured()) {
    $logger->error('telegram belum diisi, backup ga bisa dikirim');
    exit(1);
}

$path = APP_ROOT . '/data/store.json';
if (!is_file($path)) {
    $logger->error('store.json belum ada, belum ada yang bisa dibackup');
    exit(1);
}

$token = (string) $store->setting('telegram_bot_token', '');
$chat = (string) $store->setting('telegram_chat_id', '');
$stamp = date('Ymd-His');
$http = new Http(120);

$sent = $http->request('POST', 'https://api.telegram.org/bot' . $token . '/sendDocument', [
    'multipart' => [
        'chat_id' => $chat,
        'caption' => "backup scheduler " . date('Y-m-d H:i') . "\n"
            . number_format((int) filesize($path) / 1024, 0, ',', '.') . " KB\n"
            . "kunci enkripsi: " . Secrets::keyFile(),
        'document' => [
            'contents' => (string) file_get_contents($path),
            'filename' => 'store-' . $stamp . '.json',
            'type' => 'application/json',
        ],
    ],
]);

if ($sent['status'] < 200 || $sent['status'] >= 300) {
    $logger->error('backup ditolak telegram http ' . $sent['status'] . ': ' . $sent['body']);
    exit(1);
}

if ($withKey) {
    $keyFile = Secrets::keyFile();
    if (is_file($keyFile)) {
        $key = new Http(60);
        $key->request('POST', 'https://api.telegram.org/bot' . $token . '/sendDocument', [
            'multipart' => [
                'chat_id' => $chat,
                'caption' => 'kunci enkripsi store scheduler. simpan di tempat aman, jangan digabung sama backup store-nya.',
                'document' => [
                    'contents' => (string) file_get_contents($keyFile),
                    'filename' => 'scheduler-store.key',
                    'type' => 'text/plain',
                ],
            ],
        ]);
        $logger->info('kunci enkripsi ikut dikirim');
    }
}

$store->applySettings(['backup_at' => date('c')]);
$store->save();
$logger->info('backup store.json terkirim ke telegram (' . $stamp . ')');
