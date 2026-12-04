<?php
declare(strict_types=1);

final class Publisher
{
    private Http $http;
    private Threads $threads;

    public function __construct(private Store $store, private Logger $logger)
    {
        $this->http = new Http();
        $this->threads = new Threads($this->http);
    }

    public function send(string $channel, array $template): string
    {
        return match ($channel) {
            'threads' => $this->sendThreads($template),
            'x' => $this->sendX($template),
            default => throw new RuntimeException('channel ga didukung: ' . $channel),
        };
    }

    public function imageUrl(array $template, string $baseUrl): ?string
    {
        $image = (string) ($template['image'] ?? '');
        if ($image === '') {
            return null;
        }
        if (str_starts_with($image, 'upload:')) {
            $key = substr($image, 7);
            if ($this->store->uploadFile($key) === null) {
                return null;
            }
            $base = rtrim($this->store->setting('base_url', '') ?: $baseUrl, '/');
            if ($base === '') {
                throw new RuntimeException('isi base URL di Pengaturan dulu, Threads butuh link gambar publik');
            }

            return $base . '/scheduler.php?r=pimg&k=' . rawurlencode($key);
        }

        return $image;
    }

    private function sendThreads(array $template): string
    {
        $settings = $this->store->channel('threads');
        $userId = (string) ($settings['user_id'] ?? '');
        if ($userId === '') {
            throw new RuntimeException('threads: user id belum diisi di Pengaturan');
        }

        $token = (string) ($settings['access_token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('threads: access token kosong, isi di Pengaturan lalu tes koneksi');
        }

        $text = $this->bodyFor($template, 'threads');
        $image = $this->imageUrl($template, $this->store->setting('base_url', '') ?: 'https://localhost');

        return $this->threads->publish($userId, $token, $text, $image);
    }

    private function sendX(array $template): string
    {
        $settings = $this->store->channel('x');
        $bearer = (string) ($settings['oauth2_access_token'] ?? '');
        $oauth1 = !empty($settings['consumer_key'])
            && !empty($settings['consumer_secret'])
            && !empty($settings['access_token'])
            && !empty($settings['access_token_secret']);

        if ($bearer === '' && !$oauth1) {
            throw new RuntimeException('x: isi OAuth 2.0 access token, atau lengkapi 4 kunci OAuth 1.0a di Pengaturan');
        }

        if ($bearer !== '') {
            $bearer = $this->freshBearer($settings);
        }

        $client = new X(
            $this->http,
            (string) ($settings['consumer_key'] ?? ''),
            (string) ($settings['consumer_secret'] ?? ''),
            (string) ($settings['access_token'] ?? ''),
            (string) ($settings['access_token_secret'] ?? ''),
            (string) ($settings['api_base'] ?? 'https://api.x.com/2'),
            $bearer === '' ? null : $bearer,
        );

        $text = $this->bodyFor($template, 'x');

        $image = null;
        if ($oauth1 && !empty($settings['post_media']) && (string) ($template['image'] ?? '') !== '') {
            $image = $this->manualUploadBytes($template);
        }

        return $client->tweet($text, $image);
    }

    /** token OAuth 2.0 X cuma hidup sekitar 2 jam, jadi diperbarui sendiri sebelum kirim */
    private function freshBearer(array $settings): string
    {
        $access = (string) $settings['oauth2_access_token'];
        $refresh = (string) ($settings['oauth2_refresh_token'] ?? '');
        $clientId = (string) ($settings['oauth2_client_id'] ?? '') !== ''
            ? (string) $settings['oauth2_client_id']
            : (string) ($settings['consumer_key'] ?? '');

        if ($refresh === '' || $clientId === '') {
            return $access;
        }

        $issued = (int) strtotime((string) ($settings['oauth2_issued_at'] ?? ''));
        if ($issued > 0 && (time() - $issued) < 3600) {
            return $access;
        }

        try {
            $fresh = (new X($this->http))->refreshOauth2(
                $refresh,
                $clientId,
                (string) ($settings['oauth2_client_secret'] ?? '')
            );
            if ($fresh['access_token'] === '') {
                return $access;
            }

            $this->store->applySettings(['channels' => ['x' => [
                'oauth2_access_token' => $fresh['access_token'],
                'oauth2_refresh_token' => $fresh['refresh_token'],
                'oauth2_issued_at' => date('c'),
            ]]]);
            $this->store->save();
            $this->logger->info('x: access token diperbarui otomatis');

            return $fresh['access_token'];
        } catch (Throwable $e) {
            $this->logger->warn('x: refresh token gagal, pakai yang lama, ' . $e->getMessage());

            return $access;
        }
    }

    private function manualUploadBytes(array $template): ?string
    {
        $image = (string) ($template['image'] ?? '');

        if (str_starts_with($image, 'upload:')) {
            $path = $this->store->uploadFile(substr($image, 7));

            return $path === null ? null : (string) file_get_contents($path);
        }

        try {
            return $this->http->download($image);
        } catch (Throwable $e) {
            $this->logger->warn('x: gambar dilewati, ' . $e->getMessage());

            return null;
        }
    }

    private function bodyFor(array $template, string $channel): string
    {
        $limit = $channel === 'x' ? 280 : 500;
        $length = Str::len((string) $template['body']);
        if ($length > $limit) {
            throw new RuntimeException(sprintf(
                '%s: teks %d char, batasnya %d. pendekin dulu di panel',
                $channel,
                $length,
                $limit
            ));
        }

        return (string) $template['body'];
    }
}
