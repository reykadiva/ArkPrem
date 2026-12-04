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

    /**
     * @return array{channel:string,id:string,chars:int,limit:int,media:string,ms:int}
     * @throws PublishException
     */
    public function send(string $channel, string $text, string $image): array
    {
        $started = microtime(true);
        $limit = self::limit($channel);
        $chars = Str::len($text);
        $this->assertLength($chars, $channel);

        try {
            [$id, $media] = match ($channel) {
                'threads' => $this->publishThreads($text, $image),
                'x' => $this->publishX($text, $image),
                default => throw new PublishException(PublishException::CREDENTIALS, 'channel ga didukung: ' . $channel),
            };
        } catch (PublishException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new PublishException(PublishException::NETWORK, $e->getMessage());
        }

        return [
            'channel' => $channel,
            'id' => $id,
            'chars' => $chars,
            'limit' => $limit,
            'media' => $media,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    public static function limit(string $channel): int
    {
        return $channel === 'x' ? 280 : 500;
    }

    public function imageUrl(string $image, string $baseUrl): ?string
    {
        if ($image === '') {
            return null;
        }
        if (str_starts_with($image, 'upload:')) {
            $key = substr($image, 7);
            if ($this->store->uploadFile($key) === null) {
                throw new PublishException(PublishException::VALIDATION, 'gambar yang ditautkan udah ga ada di server, upload ulang atau kosongin');
            }
            $base = rtrim($this->store->setting('base_url', '') ?: $baseUrl, '/');
            if ($base === '') {
                throw new PublishException(PublishException::CREDENTIALS, 'isi base URL di Pengaturan dulu, Threads butuh link gambar publik');
            }

            return $base . '/scheduler.php?r=pimg&k=' . rawurlencode($key);
        }

        return $image;
    }

    /** @return array{0:string,1:string} */
    private function publishThreads(string $text, string $image): array
    {
        $settings = $this->store->channel('threads');
        $userId = trim((string) ($settings['user_id'] ?? ''));
        if ($userId === '') {
            throw new PublishException(PublishException::CREDENTIALS, 'user id threads belum keisi, klik Tes Threads di Pengaturan');
        }

        $token = trim((string) ($settings['access_token'] ?? ''));
        if ($token === '') {
            throw new PublishException(PublishException::CREDENTIALS, 'access token threads kosong, isi di Pengaturan');
        }

        $url = $this->imageUrl($image, (string) $this->store->setting('base_url', ''));
        $media = $url === null ? '' : $this->mediaLabel($image);

        return [$this->threads->publish($userId, $token, $text, $url), $media];
    }

    /** @return array{0:string,1:string} */
    private function publishX(string $text, string $image): array
    {
        $settings = $this->store->channel('x');
        $bearer = trim((string) ($settings['oauth2_access_token'] ?? ''));
        $oauth1 = !empty($settings['consumer_key'])
            && !empty($settings['consumer_secret'])
            && !empty($settings['access_token'])
            && !empty($settings['access_token_secret']);

        if ($bearer === '' && !$oauth1) {
            throw new PublishException(PublishException::CREDENTIALS, 'x: isi OAuth 2.0 access token, atau lengkapi 4 kunci OAuth 1.0a di Pengaturan');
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

        // media X cuma jalan lewat OAuth 1.0a, app baru ga punya opsi itu
        $binary = null;
        $media = '';
        if ($oauth1 && !empty($settings['post_media']) && $image !== '') {
            $binary = $this->fetchImageBytes($image);
            if ($binary !== null) {
                $media = self::humanBytes(strlen($binary));
            }
        }

        return [$client->tweet($text, $binary), $media];
    }

    private function fetchImageBytes(string $image): ?string
    {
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

    private function mediaLabel(string $image): string
    {
        if (str_starts_with($image, 'upload:')) {
            $path = $this->store->uploadFile(substr($image, 7));

            return $path === null ? 'gambar' : self::humanBytes((int) filesize($path));
        }

        return 'gambar dari url';
    }

    private static function humanBytes(int $bytes): string
    {
        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', '.') . ' MB'
            : number_format(max(1, (int) round($bytes / 1024)), 0, ',', '.') . ' KB';
    }

    private function assertLength(int $chars, string $channel): void
    {
        $limit = self::limit($channel);
        if ($chars > $limit) {
            throw new PublishException(PublishException::VALIDATION, sprintf(
                'teks %d char, batas %s %d char. pendekin dulu di panel',
                $chars,
                strtoupper($channel),
                $limit
            ));
        }
    }
}
