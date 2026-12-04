<?php
declare(strict_types=1);

/** perintah masuk lewat chat bot, dibaca tiap putaran cron */
final class TelegramBot
{
    public function __construct(
        private Store $store,
        private Http $http,
        private Notify $notify,
        private Publisher $publisher,
        private Logger $logger,
    ) {
    }

    public function poll(): void
    {
        if (!$this->notify->configured()) {
            return;
        }

        $token = (string) $this->store->setting('telegram_bot_token', '');
        $chat = (string) $this->store->setting('telegram_chat_id', '');
        $offset = (int) $this->store->setting('telegram_offset', 0);
        $first = $offset === 0;

        $url = 'https://api.telegram.org/bot' . $token . '/getUpdates'
            . '?timeout=0&limit=10&allowed_updates=' . rawurlencode('["message"]')
            . ($offset > 0 ? '&offset=' . ($offset + 1) : '');

        try {
            $response = $this->http->request('GET', $url);
        } catch (Throwable $e) {
            $this->logger->warn('bot: getUpdates gagal, ' . $e->getMessage());

            return;
        }

        $updates = $response['json']['result'] ?? null;
        if ($response['status'] !== 200 || !is_array($updates)) {
            return;
        }

        $last = $offset;
        foreach ($updates as $update) {
            $last = max($last, (int) ($update['update_id'] ?? 0));
            $message = $update['message'] ?? null;
            if (!is_array($message) || (string) ($message['chat']['id'] ?? '') !== $chat) {
                continue;
            }
            $text = trim((string) ($message['text'] ?? ''));
            if ($text === '' || !str_starts_with($text, '/')) {
                continue;
            }
            if ($first && time() - (int) ($message['date'] ?? 0) > 300) {
                continue;
            }
            try {
                $this->handle($text);
            } catch (Throwable $e) {
                $this->logger->error('bot: perintah "' . $text . '" gagal, ' . $e->getMessage());
                $this->reply('perintah itu gagal: ' . $e->getMessage());
            }
        }

        if ($last !== $offset) {
            $this->store->applySettings(['telegram_offset' => $last]);
            $this->store->save();
        }
    }

    private function handle(string $raw): void
    {
        $pieces = preg_split('/\s+/', $raw) ?: [];
        $command = strtolower((string) preg_replace('/@.*$/', '', (string) array_shift($pieces)));
        $arg = (string) ($pieces[0] ?? '');

        match ($command) {
            '/status' => $this->status(),
            '/jadwal' => $this->jadwal(),
            '/pause' => $this->setPaused(true),
            '/lanjut' => $this->setPaused(false),
            '/kirim' => $this->kirim($arg),
            default => $this->reply(implode("\n", [
                '<b>perintah</b>',
                '/status, ringkasan scheduler',
                '/jadwal, enam jadwal berikutnya',
                '/kirim &lt;nomor&gt;, kirim teks berikutnya sekarang',
                '/pause, stop semua jadwal',
                '/lanjut, jalanin lagi',
            ])),
        };
    }

    private function status(): void
    {
        $groups = $this->store->groups();
        $active = array_values(array_filter($groups, static fn (array $g): bool => !empty($g['enabled'])));
        $days = null;
        $expires = (string) ($this->store->channel('threads')['expires_at'] ?? '');
        if ($expires !== '') {
            $days = (int) floor(((int) strtotime($expires) - time()) / 86400);
        }

        $lines = [
            '<b>status</b>',
            '',
            'cron ' . self::ago((string) $this->store->setting('last_run', '')),
            'jadwal ' . ($this->store->setting('paused', false) ? 'dijeda' : 'jalan'),
            'grup aktif ' . count($active) . ' dari ' . count($groups),
            'threads ' . ($days === null ? 'expiry belum kecatat' : ($days <= 0 ? 'token kedaluwarsa' : 'token ' . $days . ' hari lagi')),
            'x ' . (trim((string) ($this->store->channel('x')['oauth2_access_token'] ?? '')) === '' ? 'belum ada token' : 'OAuth 2.0 siap'),
            sprintf('24 jam terakhir %d terkirim, %d gagal', $this->store->countSince(86400, true), $this->store->countSince(86400, false)),
        ];

        if ($groups !== []) {
            $lines[] = '';
            foreach ($groups as $index => $group) {
                $lines[] = sprintf(
                    '%d. %s %s, %s, teks %d/%d%s',
                    $index + 1,
                    self::channel($group['channel']),
                    htmlspecialchars((string) $group['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    implode(' ', $group['slots']),
                    ((int) ($group['cursor'] ?? 0) % max(1, count($group['texts']))) + 1,
                    count($group['texts']),
                    empty($group['enabled']) ? ' (nonaktif)' : ''
                );
            }
        }

        $this->reply(implode("\n", $lines));
    }

    private function jadwal(): void
    {
        $now = new DateTimeImmutable('now');
        $rows = [];
        foreach ($this->store->groups() as $group) {
            if (empty($group['enabled'])) {
                continue;
            }
            foreach (Schedule::upcoming($group, $now, 2) as $at) {
                $rows[] = ['at' => $at, 'group' => $group];
            }
        }

        if ($rows === []) {
            $this->reply('belum ada jadwal aktif.');

            return;
        }

        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $lines = ['<b>jadwal berikutnya</b>', ''];
        foreach (array_slice($rows, 0, 6) as $row) {
            $group = $row['group'];
            $lines[] = sprintf(
                '%s %s %s, teks %d/%d',
                self::day($row['at']),
                self::channel($group['channel']),
                htmlspecialchars((string) $group['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                ((int) ($group['cursor'] ?? 0) % max(1, count($group['texts']))) + 1,
                count($group['texts'])
            );
        }

        $this->reply(implode("\n", $lines));
    }

    private function setPaused(bool $paused): void
    {
        $this->store->applySettings(['paused' => $paused]);
        $this->store->save();
        $this->reply($paused ? 'jadwal dijeda. cron tetap ngecek, tapi ga ngirim apa pun.' : 'jadwal jalan lagi.');
    }

    private function kirim(string $arg): void
    {
        if ($arg === '' || !ctype_digit($arg)) {
            $this->reply('pakai nomor grup, contoh /kirim 2. nomornya ada di /status');

            return;
        }

        $groups = $this->store->groups();
        $index = (int) $arg - 1;
        $group = $groups[$index] ?? null;
        if ($group === null) {
            $this->reply('nomor ' . $arg . ' ga ada, sekarang cuma sampai ' . count($groups));

            return;
        }
        if (empty($group['enabled'])) {
            $this->reply('grup itu lagi nonaktif, aktifin dulu di panel');

            return;
        }
        if (empty($this->store->channel($group['channel'])['enabled'])) {
            $this->reply('channel ' . self::channel($group['channel']) . ' lagi dimatikan di Pengaturan');

            return;
        }

        $texts = $group['texts'];
        $position = ((int) ($group['cursor'] ?? 0)) % max(1, count($texts));
        $text = (string) $texts[$position];
        $image = $this->store->pickImage($group);

        try {
            $result = $this->publisher->send((string) $group['channel'], $text, $image);
        } catch (PublishException $e) {
            $lines = [
                '<b>gagal kirim manual</b>',
                htmlspecialchars((string) $group['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'tahap ' . $e->stage . ': ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ];
            if ($e->status > 0) {
                $lines[] = 'http ' . $e->status;
            }
            if ($e->detail !== '') {
                $lines[] = '<code>' . htmlspecialchars(Str::cut($e->detail, 300), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
            }
            $this->reply(implode("\n", $lines));

            return;
        }

        $this->store->record('manual@' . date('Y-m-d H:i'), (string) $group['name'], (string) $group['channel'], true, $result['id']);
        $this->store->advanceCursor((string) $group['id']);
        $this->store->save();

        $lines = [
            '<b>terkirim manual</b>',
            htmlspecialchars((string) $group['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            sprintf('teks %d/%d, %d char', $position + 1, count($texts), $result['chars']),
        ];
        if ($result['parts'] > 1) {
            $lines[] = 'dipecah jadi ' . $result['parts'] . ' bagian';
        }
        $lines[] = 'id <code>' . htmlspecialchars((string) $result['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
        $lines[] = number_format($result['ms'] / 1000, 1, ',', '.') . ' s';

        $this->reply(implode("\n", $lines));
    }

    private function reply(string $html): void
    {
        $this->notify->send($html);
    }

    private static function channel(string $channel): string
    {
        return $channel === 'x' ? 'X' : 'Threads';
    }

    private static function day(DateTimeImmutable $at): string
    {
        $days = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        $months = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

        return sprintf(
            '%s %d %s %s',
            $days[(int) $at->format('w')],
            (int) $at->format('j'),
            $months[(int) $at->format('n')],
            $at->format('H:i')
        );
    }

    private static function ago(string $iso): string
    {
        if ($iso === '') {
            return 'belum pernah jalan';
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
}
