<?php
declare(strict_types=1);

/** store.json dikirim ke telegram, karena backup hosting sering ga ke mana-mana */
final class Backup
{
    public function __construct(
        private Store $store,
        private Http $http,
        private Logger $logger,
    ) {
    }

    public function configured(): bool
    {
        return (string) $this->store->setting('telegram_bot_token', '') !== ''
            && (string) $this->store->setting('telegram_chat_id', '') !== '';
    }

    /** @return array{ok:bool,info:string} */
    public function send(bool $withKey = false): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'info' => 'telegram belum diisi di Pengaturan'];
        }

        $path = APP_ROOT . '/data/store.json';
        if (!is_file($path)) {
            return ['ok' => false, 'info' => 'store.json belum ada'];
        }

        $token = (string) $this->store->setting('telegram_bot_token', '');
        $chat = (string) $this->store->setting('telegram_chat_id', '');
        $stamp = date('Ymd-His');
        $size = number_format((int) filesize($path) / 1024, 0, ',', '.') . ' KB';

        $response = $this->http->request('POST', 'https://api.telegram.org/bot' . $token . '/sendDocument', [
            'multipart' => [
                'chat_id' => $chat,
                'caption' => 'backup scheduler ' . date('Y-m-d H:i') . "\n" . $size,
                'document' => [
                    'contents' => (string) file_get_contents($path),
                    'filename' => 'store-' . $stamp . '.json',
                    'type' => 'application/json',
                ],
            ],
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $reason = (string) ($response['json']['description'] ?? $response['body']);
            $this->logger->error('backup ditolak telegram http ' . $response['status'] . ': ' . $reason);

            return ['ok' => false, 'info' => 'telegram nolak: ' . $reason];
        }

        if ($withKey) {
            $keyFile = Secrets::keyFile();
            if (is_file($keyFile)) {
                $this->http->request('POST', 'https://api.telegram.org/bot' . $token . '/sendDocument', [
                    'multipart' => [
                        'chat_id' => $chat,
                        'caption' => 'kunci enkripsi store. simpan terpisah dari backup store-nya.',
                        'document' => [
                            'contents' => (string) file_get_contents($keyFile),
                            'filename' => 'scheduler-store.key',
                            'type' => 'text/plain',
                        ],
                    ],
                ]);
            }
        }

        $this->store->applySettings(['backup_at' => date('c')]);
        $this->store->save();
        $this->logger->info('backup store.json terkirim ke telegram (' . $stamp . ', ' . $size . ')');

        return ['ok' => true, 'info' => 'backup ' . $size . ' terkirim ke telegram'];
    }
}
