<?php
declare(strict_types=1);

final class Publisher
{
    private const MAX_PARTS = 10;

    private Http $http;
    private Threads $threads;

    public function __construct(private Store $store, private Logger $logger)
    {
        $this->http = new Http();
        $this->threads = new Threads($this->http);
    }

    /**
     * @return array{channel:string,id:string,ids:string[],parts:int,chars:int,limit:int,media:string,ms:int}
     * @throws PublishException
     */
    public function send(string $channel, string $text, string $image): array
    {
        $started = microtime(true);
        $limit = self::limit($channel);
        $chars = Str::len($text);
        $parts = Splitter::parts($text, $limit);
        if (count($parts) > self::MAX_PARTS) {
            throw new PublishException(PublishException::VALIDATION, sprintf(
                'teks %d char, jadi %d bagian, maksimal %d',
                $chars,
                count($parts),
                self::MAX_PARTS
            ));
        }

        $ids = [];
        $media = '';
        $replyTo = null;

        try {
            foreach ($parts as $index => $part) {
                $attach = $index === 0 ? $image : '';
                [$id, $label] = match ($channel) {
                    'threads' => $this->publishThreads($part, $attach, $replyTo),
                    default => throw new PublishException(PublishException::CREDENTIALS, 'channel ga didukung: ' . $channel),
                };
                if ($index === 0) {
                    $media = $label;
                }
                $ids[] = $id;
                $replyTo = $id;
            }
        } catch (PublishException $e) {
            throw $ids === [] ? $e : new PublishException(
                $e->stage,
                $e->getMessage(),
                ($e->detail === '' ? '' : $e->detail . ' ') . 'bagian 1 sudah terkirim, id ' . $ids[0],
                $e->status
            );
        } catch (Throwable $e) {
            throw new PublishException(PublishException::NETWORK, $e->getMessage());
        }

        return [
            'channel' => $channel,
            'id' => $ids[0],
            'ids' => $ids,
            'parts' => count($ids),
            'chars' => $chars,
            'limit' => $limit,
            'media' => $media,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    public static function limit(string $channel): int
    {
        return 500;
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
    private function publishThreads(string $text, string $image, ?string $replyTo): array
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

        return [$this->threads->publish($userId, $token, $text, $url, $replyTo), $media];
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
}
