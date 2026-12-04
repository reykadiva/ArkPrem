<?php
declare(strict_types=1);

final class X
{
    private const UPLOAD = 'https://upload.twitter.com/1.1/media/upload.json';

    public function __construct(
        private Http $http,
        private string $consumerKey,
        private string $consumerSecret,
        private string $accessToken,
        private string $accessSecret,
        private string $apiBase = 'https://api.x.com/2',
    ) {
    }

    public function tweet(string $text, ?string $imageBinary = null): string
    {
        $payload = ['text' => $text];

        if ($imageBinary !== null) {
            $mediaId = $this->uploadMedia($imageBinary);
            if ($mediaId !== null) {
                $payload['media'] = ['media_ids' => [$mediaId]];
            }
        }

        $url = $this->apiBase . '/tweets';
        $response = $this->http->request('POST', $url, [
            'headers' => [
                'Authorization: ' . $this->authorization('POST', $url, []),
                'User-Agent: arkprem-scheduler',
            ],
            'json' => $payload,
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = $response['json']['detail'] ?? $response['body'];
            throw new RuntimeException(sprintf('x tweet http %d: %s', $response['status'], $detail));
        }

        $id = $response['json']['data']['id'] ?? null;
        if ($id === null) {
            throw new RuntimeException('x ga balikin tweet id: ' . $response['body']);
        }

        return (string) $id;
    }

    /** @return array{id:string,username:string} */
    public function me(): array
    {
        $url = $this->apiBase . '/users/me';
        $response = $this->http->request('GET', $url, [
            'headers' => [
                'Authorization: ' . $this->authorization('GET', $url, []),
                'User-Agent: arkprem-scheduler',
            ],
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = $response['json']['detail'] ?? $response['body'];
            throw new RuntimeException(sprintf('x cek kredensial http %d: %s', $response['status'], $detail));
        }

        return [
            'id' => (string) ($response['json']['data']['id'] ?? ''),
            'username' => (string) ($response['json']['data']['username'] ?? ''),
        ];
    }

    /** null artinya media dilewati, teks tetap dikirim */
    private function uploadMedia(string $binary): ?string
    {
        $response = $this->http->request('POST', self::UPLOAD, [
            'headers' => [
                'Authorization: ' . $this->authorization('POST', self::UPLOAD, []),
                'User-Agent: arkprem-scheduler',
            ],
            'multipart' => [
                'media' => [
                    'contents' => $binary,
                    'filename' => 'post.png',
                    'type' => 'image/png',
                ],
            ],
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            return null;
        }

        $id = $response['json']['media_id_string'] ?? null;

        return $id === null ? null : (string) $id;
    }

    private function authorization(string $method, string $url, array $query): string
    {
        $params = [
            'oauth_consumer_key' => $this->consumerKey,
            'oauth_nonce' => bin2hex(random_bytes(16)),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp' => (string) time(),
            'oauth_token' => $this->accessToken,
            'oauth_version' => '1.0',
        ];

        $signatureParams = array_merge($params, $query);
        ksort($signatureParams, SORT_STRING);

        $pairs = [];
        foreach ($signatureParams as $key => $value) {
            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }

        $baseString = strtoupper($method)
            . '&' . rawurlencode($url)
            . '&' . rawurlencode(implode('&', $pairs));

        $signingKey = rawurlencode($this->consumerSecret) . '&' . rawurlencode($this->accessSecret);
        $params['oauth_signature'] = base64_encode(hash_hmac('sha1', $baseString, $signingKey, true));

        $header = [];
        foreach ($params as $key => $value) {
            $header[] = rawurlencode((string) $key) . '="' . rawurlencode((string) $value) . '"';
        }

        return 'OAuth ' . implode(', ', $header);
    }
}
