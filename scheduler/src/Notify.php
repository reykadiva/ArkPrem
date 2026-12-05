<?php
declare(strict_types=1);

final class Notify
{
    private const LIMIT = 3800;
    private const DAYS = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
    private const MONTHS = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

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

    public function on(string $event): bool
    {
        $key = $event === 'success' ? 'telegram_notify_success' : 'telegram_notify_failure';

        return $this->configured() && $this->store->setting($key, true) !== false;
    }

    public function mode(): string
    {
        return (string) $this->store->setting('telegram_mode', 'detail') === 'ringkas' ? 'ringkas' : 'detail';
    }

    public function send(string $html): bool
    {
        if (!$this->configured()) {
            return false;
        }

        $token = (string) $this->store->setting('telegram_bot_token', '');
        $chat = (string) $this->store->setting('telegram_chat_id', '');

        if (Str::len($html) > self::LIMIT) {
            $html = Str::slice($html, 0, self::LIMIT) . "\n...";
        }

        try {
            $response = $this->http->request(
                'POST',
                'https://api.telegram.org/bot' . $token . '/sendMessage',
                ['form' => [
                    'chat_id' => $chat,
                    'text' => $html,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => 'true',
                ]]
            );

            if ($response['status'] >= 200 && $response['status'] < 300) {
                return true;
            }

            $reason = (string) ($response['json']['description'] ?? $response['body']);

            // kalau tag HTML-nya ditolak telegram, kirim ulang sebagai teks biasa biar pesannya tetap nyampe
            if (str_contains($reason, 'parse entities')) {
                $this->logger->warn('telegram nolak tag html, kirim ulang tanpa tag: ' . $reason);

                return $this->sendPlain(
                    html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    $token,
                    $chat
                );
            }

            $this->logger->warn('telegram ditolak http ' . $response['status'] . ': ' . $reason);

            return false;
        } catch (Throwable $e) {
            $this->logger->warn('telegram error: ' . $e->getMessage());

            return false;
        }
    }

    private function sendPlain(string $text, string $token, string $chat): bool
    {
        try {
            $response = $this->http->request(
                'POST',
                'https://api.telegram.org/bot' . $token . '/sendMessage',
                ['form' => [
                    'chat_id' => $chat,
                    'text' => $text,
                    'disable_web_page_preview' => 'true',
                ]]
            );

            return $response['status'] >= 200 && $response['status'] < 300;
        } catch (Throwable $e) {
            $this->logger->warn('telegram teks biasa juga gagal: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array{group:string,channel:string,slot:string,index:int,total:int,result:array} $ctx */
    public function posted(array $ctx): void
    {
        if (!$this->on('success')) {
            return;
        }

        $result = $ctx['result'];
        $lines = [
            '<b>terkirim ke ' . self::channelLabel($ctx['channel']) . '</b>',
            '',
            '<b>' . self::h($ctx['group']) . '</b>',
            self::when($ctx['slot']),
            sprintf('teks %d/%d, %d/%d char', $ctx['index'], $ctx['total'], (int) $result['chars'], (int) $result['limit']),
        ];

        if ((string) $result['media'] !== '') {
            $lines[] = 'gambar ' . self::h($result['media']);
        }

        if ((int) ($result['parts'] ?? 1) > 1) {
            $lines[] = 'dipecah jadi ' . (int) $result['parts'] . ' bagian';
        }

        $lines[] = 'id <code>' . self::h($result['id']) . '</code>';
        $lines[] = 'lama ' . number_format(((int) $result['ms']) / 1000, 1, ',', '.') . ' s';

        if ($ctx['channel'] === 'x') {
            $lines[] = '<a href="https://x.com/i/status/' . rawurlencode((string) $result['id']) . '">buka post di X</a>';
        }

        $this->send(implode("\n", $lines));
    }

    /** @param array{group:string,channel:string,slot:string,index:int,total:int,chars:int,limit:int} $ctx */
    public function failed(array $ctx, PublishException $e): void
    {
        if (!$this->on('failure')) {
            return;
        }

        $lines = [
            '<b>gagal kirim ke ' . self::channelLabel($ctx['channel']) . '</b>',
            '',
            '<b>' . self::h($ctx['group']) . '</b>',
            self::when($ctx['slot']),
            sprintf('teks %d/%d, %d/%d char', $ctx['index'], $ctx['total'], $ctx['chars'], $ctx['limit']),
            'tahap ' . self::h($e->stage),
            '',
            self::h($e->getMessage()),
        ];

        if ($e->status > 0) {
            $lines[] = 'http ' . $e->status;
        }

        if ($e->status === 402) {
            $lines[] = 'saldo kredit API X kosong, isi credit di console.x.com bagian Billing';
        }

        if ($e->detail !== '') {
            $lines[] = '<code>' . self::h(self::cut($e->detail, 300)) . '</code>';
        }

        $lines[] = '';
        $lines[] = 'cron nyoba lagi 5 menit kemudian, selama masih di dalam masa tenggang jadwal';

        $this->send(implode("\n", $lines));
    }

    /**
     * @param array<int,array{group:string,channel:string,index:int,total:int}> $posted
     * @param array<int,array{group:string,channel:string,index:int,total:int,error:PublishException}> $failed
     */
    public function digest(string $runAt, array $posted, array $failed): void
    {
        if (!$this->configured() || ($posted === [] && $failed === [])) {
            return;
        }

        $showOk = $this->on('success');
        $showBad = $this->on('failure');
        if (!$showOk && !$showBad) {
            return;
        }

        $lines = [sprintf('<b>laporan %s</b>', self::h($runAt))];
        $lines[] = sprintf(
            '%d terkirim, %d gagal',
            $showOk ? count($posted) : 0,
            $showBad ? count($failed) : 0
        );
        $lines[] = '';

        if ($showOk) {
            foreach ($posted as $row) {
                $lines[] = sprintf('%s %s, teks %d/%d', self::channelLabel($row['channel']), self::h($row['group']), $row['index'], $row['total']);
            }
        }

        if ($showBad) {
            foreach ($failed as $row) {
                $lines[] = sprintf(
                    '%s %s, teks %d/%d, %s',
                    self::channelLabel($row['channel']),
                    self::h($row['group']),
                    $row['index'],
                    $row['total'],
                    self::h($row['error']->short())
                );
            }
        }

        $this->send(implode("\n", $lines));
    }

    public function fatal(string $message): void
    {
        if (!$this->on('failure')) {
            return;
        }

        $this->send("<b>scheduler berhenti di tengah jalan</b>\n\n<code>" . self::h(self::cut($message, 600)) . '</code>');
    }

    public function tokenWarning(int $days, string $expiresAt): void
    {
        if (!$this->configured()) {
            return;
        }

        $when = $days <= 0
            ? 'token Threads udah kedaluwarsa'
            : 'token Threads tinggal ' . $days . ' hari';
        $until = $expiresAt === '' ? '' : "\nberlaku sampai " . self::when($expiresAt);

        $this->send(implode("\n", [
            '<b>' . self::h($when) . '</b>',
            $until,
            '',
            'refresh otomatis jalan tiap Senin jam 03:00. kalau mau sekarang:',
            '<code>php bin/refresh-token.php</code>',
        ]));
    }

    /** kanal dimatikan sementara karena kredensialnya ditolak, biar ga ada 18 pesan gagal per slot */
    public function channelBlocked(string $channel, string $reason, int $status = 0): void
    {
        if (!$this->configured()) {
            return;
        }

        if ($status === 402) {
            $hint = 'saldo kredit API X lo kosong. isi credit di console.x.com bagian Billing, lalu klik Tes X.';
        } elseif ($channel === 'x') {
            $hint = 'bikin access token baru di developers.x.com, tempel di Pengaturan, lalu klik Tes X.';
        } else {
            $hint = 'bikin long lived token baru di developers.facebook.com, tempel di Pengaturan, lalu klik Tes Threads.';
        }

        $this->send(implode("\n", [
            '<b>kanal ' . self::channelLabel($channel) . ' dimatikan sementara</b>',
            '',
            'alasan ' . self::h($reason),
            '',
            'kiriman ke ' . self::channelLabel($channel) . ' dilewati sampai kredensialnya dibenerin, atau otomatis nyoba lagi 6 jam lagi. platform lain tetap jalan.',
            '',
            self::h($hint),
        ]));
    }

    /** dua pesan contoh buat tombol tes di Pengaturan, isinya ngikutin format asli */
    public function samples(): array
    {
        $slot = (new DateTimeImmutable('tomorrow 08:00'))->format('Y-m-d H:i');

        $ok = [
            '<b>terkirim ke Threads</b>',
            '',
            '<b>Buyer Threads</b>',
            self::when($slot),
            'teks 1/15, 288/500 char',
            'gambar 118 KB',
            'id <code>17900000000000000</code>',
            'lama 1,4 s',
            '',
            '<i>ini contoh, bukan kiriman asli</i>',
        ];

        $error = new PublishException(
            PublishException::API,
            'threads gagal di tahap bikin container',
            '{"error":{"message":"Application does not have permission for this action","type":"OAuthException","code":10}}',
            403
        );

        $bad = [
            '<b>gagal kirim ke Threads</b>',
            '',
            '<b>Reseller Threads</b>',
            self::when($slot),
            'teks 8/15, 359/500 char',
            'tahap ' . $error->stage,
            '',
            self::h($error->getMessage()),
            'http 403',
            '<code>' . self::h(self::cut($error->detail, 300)) . '</code>',
            '',
            'cron nyoba lagi 5 menit kemudian, selama masih di dalam masa tenggang jadwal',
            '',
            '<i>ini contoh, bukan kiriman asli</i>',
        ];

        return [implode("\n", $ok), implode("\n", $bad)];
    }

    private static function channelLabel(string $channel): string
    {
        return $channel === 'x' ? 'X' : 'Threads';
    }

    private static function when(string $slot): string
    {
        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i', $slot);
        if ($date === false) {
            return 'jadwal ' . $slot;
        }

        return sprintf(
            'jadwal %s %d %s, %s',
            self::DAYS[(int) $date->format('w')],
            (int) $date->format('j'),
            self::MONTHS[(int) $date->format('n')],
            $date->format('H:i')
        );
    }

    private static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function cut(string $value, int $max): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        return Str::len($value) > $max ? Str::slice($value, 0, $max) . '...' : $value;
    }
}
