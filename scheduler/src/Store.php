<?php
declare(strict_types=1);

final class Store
{
    private const HISTORY_LIMIT = 800;

    private array $data;
    private string $path;
    private bool $dirty = false;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? APP_ROOT . '/data/store.json';
        $this->data = $this->readFile();
    }

    public function settings(): array
    {
        return $this->data['settings'];
    }

    public function setting(string $key, mixed $fallback = null): mixed
    {
        return $this->data['settings'][$key] ?? $fallback;
    }

    public function channel(string $name): array
    {
        return $this->data['settings']['channels'][$name] ?? [];
    }

    public function applySettings(array $patch): void
    {
        $this->data['settings'] = array_replace_recursive($this->data['settings'], $patch);
        $this->markDirty();
    }

    public function passwordHash(): string
    {
        return (string) ($this->data['settings']['password_hash'] ?? '');
    }

    public function setPasswordHash(string $hash): void
    {
        $this->data['settings']['password_hash'] = $hash;
        $this->markDirty();
    }

    /** @return array[] */
    public function templates(): array
    {
        $templates = $this->data['templates'];
        usort($templates, static function (array $a, array $b): int {
            return [$a['slot'], $a['name']] <=> [$b['slot'], $b['name']];
        });

        return $templates;
    }

    public function template(string $id): ?array
    {
        foreach ($this->data['templates'] as $template) {
            if ($template['id'] === $id) {
                return $template;
            }
        }

        return null;
    }

    public function saveTemplate(array $input): array
    {
        $template = [
            'id' => (string) ($input['id'] ?? ''),
            'name' => trim((string) ($input['name'] ?? '')),
            'body' => trim(str_replace("\r\n", "\n", (string) ($input['body'] ?? ''))),
            'channels' => array_values(array_intersect(
                array_map('strval', (array) ($input['channels'] ?? [])),
                ['threads', 'x']
            )),
            'image' => trim((string) ($input['image'] ?? '')),
            'slot' => substr(trim((string) ($input['slot'] ?? '09:00')), 0, 5),
            'every_days' => max(1, min(365, (int) ($input['every_days'] ?? 1))),
            'start_date' => trim((string) ($input['start_date'] ?? date('Y-m-d'))),
            'enabled' => !empty($input['enabled']),
            'created_at' => date('c'),
        ];

        $this->validate($template);

        $existing = $template['id'] !== '' ? $this->template($template['id']) : null;
        if ($existing === null) {
            $template['id'] = 'tpl_' . bin2hex(random_bytes(4));
            $this->data['templates'][] = $template;
        } else {
            $template['created_at'] = $existing['created_at'] ?? date('c');
            foreach ($this->data['templates'] as $index => $row) {
                if ($row['id'] === $template['id']) {
                    $this->data['templates'][$index] = $template;
                }
            }
        }

        $this->markDirty();

        return $template;
    }

    public function deleteTemplate(string $id): void
    {
        $this->data['templates'] = array_values(array_filter(
            $this->data['templates'],
            static fn (array $t): bool => $t['id'] !== $id
        ));
        $this->markDirty();
    }

    public function toggleTemplate(string $id): void
    {
        foreach ($this->data['templates'] as $index => $template) {
            if ($template['id'] === $id) {
                $this->data['templates'][$index]['enabled'] = !$template['enabled'];
            }
        }
        $this->markDirty();
    }

    public function duplicateTemplate(string $id): void
    {
        $source = $this->template($id);
        if ($source === null) {
            return;
        }
        $source['id'] = 'tpl_' . bin2hex(random_bytes(4));
        $source['name'] = Str::cut($source['name'] . ' (copy)', 60);
        $source['created_at'] = date('c');
        $this->data['templates'][] = $source;
        $this->markDirty();
    }

    public function record(string $occurrence, array $template, string $channel, bool $ok, string $value): void
    {
        array_unshift($this->data['history'], [
            'occurrence' => $occurrence,
            'template_id' => (string) ($template['id'] ?? ''),
            'template_name' => (string) ($template['name'] ?? ''),
            'channel' => $channel,
            'ok' => $ok,
            'value' => $value,
            'at' => date('c'),
        ]);

        if (count($this->data['history']) > self::HISTORY_LIMIT) {
            $this->data['history'] = array_slice($this->data['history'], 0, self::HISTORY_LIMIT);
        }

        $this->markDirty();
    }

    public function posted(string $occurrence, string $channel): bool
    {
        foreach ($this->data['history'] as $row) {
            if ($row['occurrence'] === $occurrence && $row['channel'] === $channel && $row['ok'] === true) {
                return true;
            }
        }

        return false;
    }

    public function history(int $limit = 100, ?bool $onlyFailed = null): array
    {
        $rows = $this->data['history'];
        if ($onlyFailed === true) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['ok'] !== true));
        }
        if ($onlyFailed === false) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['ok'] === true));
        }

        return array_slice($rows, 0, $limit);
    }

    public function countSince(int $seconds, ?bool $ok = null): int
    {
        $cutoff = time() - $seconds;
        $count = 0;
        foreach ($this->data['history'] as $row) {
            if (strtotime((string) $row['at']) < $cutoff) {
                continue;
            }
            if ($ok !== null && $row['ok'] !== $ok) {
                continue;
            }
            $count++;
        }

        return $count;
    }

    public function addUpload(string $key, string $filename): void
    {
        $this->data['uploads'][$key] = $filename;
        $this->markDirty();
    }

    public function uploadFile(string $key): ?string
    {
        $name = $this->data['uploads'][$key] ?? null;
        if ($name === null) {
            return null;
        }
        $path = APP_ROOT . '/data/uploads/' . $name;

        return is_file($path) ? $path : null;
    }

    public function markRun(): void
    {
        $this->data['settings']['last_run'] = date('c');
        $this->markDirty();
    }

    public function save(): void
    {
        if (!$this->dirty) {
            return;
        }

        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $temp = $this->path . '.tmp';
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temp, $json, LOCK_EX) === false) {
            throw new RuntimeException('ga bisa nulis ' . $this->path . ', cek permission folder data');
        }
        @chmod($temp, 0600);
        rename($temp, $this->path);
        $this->dirty = false;
    }

    private function markDirty(): void
    {
        $this->dirty = true;
    }

    private function validate(array $template): void
    {
        if ($template['name'] === '') {
            throw new RuntimeException('nama template masih kosong');
        }
        if ($template['body'] === '') {
            throw new RuntimeException('teks post masih kosong');
        }
        if ($template['channels'] === []) {
            throw new RuntimeException('pilih minimal satu channel');
        }
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $template['slot']) !== 1) {
            throw new RuntimeException('jam harus format HH:MM, contoh 09:30');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $template['start_date']) !== 1
            || strtotime($template['start_date']) === false) {
            throw new RuntimeException('tanggal mulai harus format YYYY-MM-DD');
        }

        $length = Str::len($template['body']);
        foreach ($template['channels'] as $channel) {
            $limit = $channel === 'x' ? 280 : 500;
            if ($length > $limit) {
                throw new RuntimeException(sprintf('teks %d char, %s cuma boleh %d', $length, $channel, $limit));
            }
        }
    }

    private function readFile(): array
    {
        if (!is_file($this->path)) {
            return array_replace($this->defaults(), ['templates' => $this->importMarkdown()]);
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($decoded)) {
            return $this->defaults();
        }

        $defaults = $this->defaults();
        $decoded['settings'] = array_replace_recursive($defaults['settings'], $decoded['settings'] ?? []);
        $decoded += ['templates' => [], 'history' => [], 'uploads' => []];

        return $decoded;
    }

    private function defaults(): array
    {
        return [
            'version' => 1,
            'settings' => [
                'timezone' => 'Asia/Jakarta',
                'grace_minutes' => 90,
                'base_url' => '',
                'password_hash' => '',
                'last_run' => '',
                'paused' => false,
                'telegram_bot_token' => '',
                'telegram_chat_id' => '',
                'channels' => [
                    'threads' => [
                        'enabled' => true,
                        'user_id' => '',
                        'access_token' => '',
                        'expires_at' => '',
                    ],
                    'x' => [
                        'enabled' => false,
                        'consumer_key' => '',
                        'consumer_secret' => '',
                        'access_token' => '',
                        'access_token_secret' => '',
                        'oauth2_access_token' => '',
                        'oauth2_refresh_token' => '',
                        'oauth2_client_id' => '',
                        'oauth2_client_secret' => '',
                        'oauth2_issued_at' => '',
                        'post_media' => false,
                        'api_base' => 'https://api.x.com/2',
                    ],
                ],
            ],
            'templates' => [],
            'history' => [],
            'uploads' => [],
        ];
    }

    /** @return array[] */
    private function importMarkdown(): array
    {
        $files = glob(APP_ROOT . '/templates/*.md') ?: [];
        sort($files);
        $templates = [];

        foreach ($files as $index => $file) {
            $raw = (string) file_get_contents($file);
            $meta = ['channels' => 'threads', 'image' => ''];
            $body = $raw;

            if (preg_match('/^---\R(.*?)\R---\R?(.*)$/s', $raw, $m) === 1) {
                $body = $m[2];
                foreach (preg_split('/\R/', $m[1]) ?: [] as $line) {
                    $parts = explode(':', trim($line), 2);
                    if (count($parts) === 2) {
                        $meta[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                }
            }

            $channels = array_values(array_intersect(
                array_map(static fn (string $c): string => strtolower(trim($c)), explode(',', $meta['channels'])),
                ['threads', 'x']
            ));

            $templates[] = [
                'id' => 'tpl_' . bin2hex(random_bytes(4)),
                'name' => pathinfo($file, PATHINFO_FILENAME),
                'body' => trim($body),
                'channels' => $channels === [] ? ['threads'] : $channels,
                'image' => $meta['image'],
                'slot' => $index % 2 === 0 ? '09:00' : '19:00',
                'every_days' => 1,
                'start_date' => date('Y-m-d'),
                'enabled' => true,
                'created_at' => date('c'),
            ];
        }

        return $templates;
    }
}
