<?php
declare(strict_types=1);

final class Store
{
    private const HISTORY_LIMIT = 900;

    /** nilai yang disimpan terenkripsi di store.json */
    private const SECRETS = [
        'telegram_bot_token',
        'tg_gh_token',
        'channels.threads.access_token',
    ];

    private array $data;
    private string $path;
    private bool $dirty = false;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? APP_ROOT . '/data/store.json';
        $this->data = $this->readFile();
        $this->purgeLegacyX();
    }

    /**
     * X udah ga dipakai. Sisa datanya dibuang sekali di sini: kredensial,
     * grup yang masih nunjuk ke X, dan baris riwayat hasil kiriman X.
     */
    private function purgeLegacyX(): void
    {
        $changed = false;

        if (isset($this->data['settings']['channels']['x'])) {
            unset($this->data['settings']['channels']['x']);
            $changed = true;
        }

        foreach ((array) ($this->data['groups'] ?? []) as $index => $group) {
            if (($group['channel'] ?? '') !== 'x') {
                continue;
            }
            $this->data['groups'][$index]['channel'] = 'threads';
            $this->data['groups'][$index]['enabled'] = false;
            $changed = true;
        }

        $history = [];
        $historyDropped = false;
        foreach ((array) ($this->data['history'] ?? []) as $row) {
            if (is_array($row) && ($row['channel'] ?? '') === 'x') {
                $historyDropped = true;
                continue;
            }
            $history[] = $row;
        }
        if ($historyDropped) {
            $this->data['history'] = $history;
            $changed = true;
        }

        if ($changed) {
            $this->markDirty();
            $this->save();
        }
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

    /** kanal yang kredensialnya ditolak dimatikan sementara biar ga nembak tiap 5 menit */
    public function blockChannel(string $name, string $reason): void
    {
        $this->applySettings(['channels' => [$name => [
            'blocked_at' => date('c'),
            'blocked_reason' => $reason,
        ]]]);
    }

    public function unblockChannel(string $name): void
    {
        $this->applySettings(['channels' => [$name => [
            'blocked_at' => '',
            'blocked_reason' => '',
        ]]]);
    }

    /** @return array{at:string,reason:string}|null */
    public function channelBlock(string $name, int $hours = 6): ?array
    {
        $channel = $this->channel($name);
        $at = (string) ($channel['blocked_at'] ?? '');
        if ($at === '') {
            return null;
        }

        return [
            'at' => $at,
            'reason' => (string) ($channel['blocked_reason'] ?? ''),
            'stale' => (time() - (int) strtotime($at)) > $hours * 3600,
        ];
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
    public function groups(): array
    {
        $groups = $this->data['groups'];
        usort($groups, static fn (array $a, array $b): int => [$a['channel'], $a['slots'][0] ?? '', $a['name']] <=> [$b['channel'], $b['slots'][0] ?? '', $b['name']]);

        return $groups;
    }

    public function group(string $id): ?array
    {
        foreach ($this->data['groups'] as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }

        return null;
    }

    public function saveGroup(array $input): array
    {
        $slots = [];
        foreach (preg_split('/[,;\s]+/', (string) ($input['slots'] ?? '')) ?: [] as $slot) {
            $slot = trim($slot);
            if ($slot === '') {
                continue;
            }
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $slot, $m) !== 1) {
                throw new RuntimeException('jam "' . $slot . '" ga valid, pakai format 08:00');
            }
            $slots[] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }
        $slots = array_values(array_unique($slots));
        sort($slots);
        if ($slots === []) {
            throw new RuntimeException('isi minimal satu jam, contoh 08:00, 12:00');
        }

        $rawTexts = (string) ($input['texts'] ?? '');
        $texts = array_values(array_filter(array_map(
            static fn (string $t): string => trim($t),
            preg_split('/^\s*-{3,}\s*$/m', $rawTexts) ?: []
        ), static fn (string $t): bool => $t !== ''));

        if ($texts === []) {
            throw new RuntimeException('isi minimal satu teks');
        }

        $channel = (string) ($input['channel'] ?? 'threads');
        if (!in_array($channel, ['threads'], true)) {
            throw new RuntimeException('channel harus threads atau x');
        }

        $limit = Publisher::limit($channel);
        foreach ($texts as $i => $text) {
            $parts = count(Splitter::parts($text, $limit));
            if ($parts > 10) {
                throw new RuntimeException(sprintf(
                    'teks ke-%d kepanjangan: %d char, jadi %d bagian, maksimal 10 bagian',
                    $i + 1,
                    Str::len($text),
                    $parts
                ));
            }
        }

        $images = [];
        foreach ((array) ($input['images'] ?? []) as $item) {
            $item = trim((string) $item);
            if ($item === '' || in_array($item, $images, true)) {
                continue;
            }
            if (str_starts_with($item, 'upload:') && $this->uploadFile(substr($item, 7)) === null) {
                throw new RuntimeException('gambar ' . $item . ' ga ada di server, upload ulang');
            }
            $images[] = $item;
        }
        $legacyImage = trim((string) ($input['image'] ?? ''));
        if ($images === [] && $legacyImage !== '') {
            $images[] = $legacyImage;
        }

        $group = [
            'id' => (string) ($input['id'] ?? ''),
            'name' => trim((string) ($input['name'] ?? '')),
            'channel' => $channel,
            'image' => $images[0] ?? '',
            'images' => $images,
            'image_cursor' => 0,
            'slots' => $slots,
            'texts' => $texts,
            'enabled' => !empty($input['enabled']),
            'created_at' => date('c'),
        ];

        if ($group['name'] === '') {
            throw new RuntimeException('nama grup masih kosong');
        }

        $existing = $group['id'] !== '' ? $this->group($group['id']) : null;
        if ($existing === null) {
            $group['id'] = 'grp_' . bin2hex(random_bytes(4));
            $group['cursor'] = 0;
            $this->data['groups'][] = $group;
        } else {
            $group['created_at'] = $existing['created_at'] ?? date('c');
            $group['cursor'] = (int) ($existing['cursor'] ?? 0);
            $group['image_cursor'] = (int) ($existing['image_cursor'] ?? 0);
            foreach ($this->data['groups'] as $index => $row) {
                if ($row['id'] === $group['id']) {
                    $this->data['groups'][$index] = $group;
                }
            }
        }

        $this->markDirty();

        return $group;
    }

    public function advanceCursor(string $id): void
    {
        foreach ($this->data['groups'] as $index => $group) {
            if ($group['id'] === $id) {
                $count = max(1, count($group['texts']));
                $this->data['groups'][$index]['cursor'] = ((int) ($group['cursor'] ?? 0) + 1) % $count;
                $images = is_array($group['images'] ?? null) ? $group['images'] : [];
                if (count($images) > 1) {
                    $this->data['groups'][$index]['image_cursor'] = ((int) ($group['image_cursor'] ?? 0) + 1) % count($images);
                }
            }
        }
        $this->markDirty();
    }

    public function pickImage(array $group): string
    {
        $images = is_array($group['images'] ?? null) ? $group['images'] : [];
        if ($images === []) {
            return '';
        }

        return (string) $images[((int) ($group['image_cursor'] ?? 0)) % count($images)];
    }

    public function deleteGroup(string $id): void
    {
        $this->data['groups'] = array_values(array_filter(
            $this->data['groups'],
            static fn (array $g): bool => $g['id'] !== $id
        ));
        $this->markDirty();
    }

    public function toggleGroup(string $id): void
    {
        foreach ($this->data['groups'] as $index => $group) {
            if ($group['id'] === $id) {
                $this->data['groups'][$index]['enabled'] = !$group['enabled'];
            }
        }
        $this->markDirty();
    }

    public function duplicateGroup(string $id): void
    {
        $source = $this->group($id);
        if ($source === null) {
            return;
        }
        $source['id'] = 'grp_' . bin2hex(random_bytes(4));
        $source['name'] = Str::cut($source['name'] . ' (copy)', 60);
        $source['cursor'] = 0;
        $source['created_at'] = date('c');
        $this->data['groups'][] = $source;
        $this->markDirty();
    }

    public function record(string $occurrence, string $label, string $channel, bool $ok, string $value): void
    {
        array_unshift($this->data['history'], [
            'occurrence' => $occurrence,
            'template_name' => $label,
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

    /** berapa kali slot yang sama udah dicoba dan gagal, buat mbatesin percobaan ulang */
    public function failuresFor(string $occurrence, string $channel): int
    {
        $count = 0;
        foreach ($this->data['history'] as $row) {
            if ($row['occurrence'] === $occurrence && $row['channel'] === $channel && $row['ok'] !== true) {
                $count++;
            }
        }

        return $count;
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
        $out = $this->data;
        $this->encryptSecrets($out);
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

    private function readFile(): array
    {
        if (!is_file($this->path)) {
            return $this->defaults();
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($decoded)) {
            return $this->defaults();
        }

        $defaults = $this->defaults();
        $decoded['settings'] = array_replace_recursive($defaults['settings'], $decoded['settings'] ?? []);
        $decoded += ['groups' => [], 'history' => [], 'uploads' => [], 'templates' => []];
        $decoded['groups'] = $this->migrate($decoded);
        $this->decryptSecrets($decoded);

        return $decoded;
    }

    private function decryptSecrets(array &$data): void
    {
        foreach (self::SECRETS as $path) {
            $value = self::pick($data['settings'], $path);
            if (!is_string($value) || !Secrets::isEncrypted($value)) {
                continue;
            }
            self::put($data['settings'], $path, Secrets::decrypt($value));
        }
    }

    private function encryptSecrets(array &$data): void
    {
        foreach (self::SECRETS as $path) {
            $value = self::pick($data['settings'], $path);
            if (!is_string($value) || $value === '') {
                continue;
            }
            self::put($data['settings'], $path, Secrets::encrypt($value));
        }
    }

    private static function pick(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }

        return $data;
    }

    private static function put(array &$data, string $path, mixed $value): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $target = &$data;
        foreach ($segments as $segment) {
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target[$last] = $value;
    }

    /** template lama (satu teks satu jam) diubah jadi grup rotasi sekali teks */
    private function migrate(array $decoded): array
    {
        $groups = is_array($decoded['groups'] ?? null) ? $decoded['groups'] : [];
        $legacy = is_array($decoded['templates'] ?? null) ? $decoded['templates'] : [];

        if ($groups !== [] || $legacy === []) {
            return self::normalizeGroups($groups);
        }

        foreach ($legacy as $template) {
            $channels = (array) ($template['channels'] ?? ['threads']);
            $body = (string) ($template['body'] ?? '');
            if ($body === '') {
                continue;
            }
            $groups[] = [
                'id' => 'grp_' . substr(hash('sha1', (string) ($template['id'] ?? $body)), 0, 8),
                'name' => (string) ($template['name'] ?? 'template lama'),
                'channel' => 'threads',
                'image' => (string) ($template['image'] ?? ''),
                'slots' => [(string) ($template['slot'] ?? '09:00')],
                'texts' => [$body],
                'enabled' => !empty($template['enabled']),
                'cursor' => 0,
                'created_at' => (string) ($template['created_at'] ?? date('c')),
            ];
        }

        return self::normalizeGroups($groups);
    }

    /** grup lama cuma punya satu gambar, sekarang gambar diputar kayak teks */
    private static function normalizeGroups(array $groups): array
    {
        foreach ($groups as $index => $group) {
            $images = is_array($group['images'] ?? null) ? $group['images'] : [];
            if ($images === [] && (string) ($group['image'] ?? '') !== '') {
                $images = [(string) $group['image']];
            }

            $groups[$index]['images'] = array_values(array_filter(
                $images,
                static fn (mixed $item): bool => is_string($item) && $item !== ''
            ));
            $groups[$index]['image_cursor'] = (int) ($group['image_cursor'] ?? 0);
            $groups[$index]['image'] = $groups[$index]['images'][0] ?? '';
        }

        return $groups;
    }

    private function defaults(): array
    {
        return [
            'version' => 3,
            'settings' => [
                'timezone' => 'Asia/Jakarta',
                'grace_minutes' => 90,
                'base_url' => '',
                'password_hash' => '',
                'last_run' => '',
                'paused' => false,
                'telegram_bot_token' => '',
                'telegram_chat_id' => '',
                'telegram_notify_success' => true,
                'telegram_notify_failure' => true,
                'telegram_mode' => 'detail',
                'telegram_offset' => 0,
                'jitter_seconds' => 90,
                'healthcheck_url' => '',
                'healthcheck_fail_url' => '',
                'log_retention_days' => 180,
                'token_alert' => '',
                'token_alert_at' => '',
                'maintenance_at' => '',
                'backup_at' => '',
                'channels' => [
                    'threads' => [
                        'enabled' => true,
                        'user_id' => '',
                        'access_token' => '',
                        'expires_at' => '',
                        'blocked_at' => '',
                        'blocked_reason' => '',
                    ],
                ],
            ],
            'groups' => [],
            'templates' => [],
            'history' => [],
            'uploads' => [],
        ];
    }
}
