<?php
declare(strict_types=1);

final class X
{
    private const UPLOAD = 'https://upload.twitter.com/1.1/media/upload.json';
    private const TOKEN = 'https://api.x.com/2/oauth2/token';
    private const AUTHORIZE = 'https://x.com/i/oauth2/authorize';

    public const SCOPES = ['tweet.read', 'tweet.write', 'users.read', 'offline.access'];

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function newVerifier(): string
    {
        return bin2hex(random_bytes(48));
    }

    public function authorizeUrl(string $clientId, string $redirectUri, string $state, string $challenge): string
    {
        return self::AUTHORIZE . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', self::SCOPES),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token:string,refresh_token:string,expires_in:int} */
    public function exchangeCode(string $code, string $verifier, string $clientId, string $clientSecret, string $redirectUri): array
    {
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        if ($clientSecret !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode(rawurlencode($clientId) . ':' . rawurlencode($clientSecret));
        }

        $options = [
            'headers' => $headers,
            'form' => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => $clientId,
                'redirect_uri' => $redirectUri,
                'code_verifier' => $verifier,
            ],
        ];

        $response = $this->http->request('POST', self::TOKEN, $options);
        $location = $response['headers']['location'] ?? '';
        if ($response['status'] >= 300 && $response['status'] < 400 && $location !== '') {
            $response = $this->http->request('POST', $location, $options);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = (string) ($response['json']['error_description'] ?? $response['json']['error'] ?? $response['body']);
            throw new PublishException(PublishException::CREDENTIALS, 'tukar kode otorisasi x ditolak', $detail, $response['status']);
        }

        return [
            'access_token' => (string) ($response['json']['access_token'] ?? ''),
            'refresh_token' => (string) ($response['json']['refresh_token'] ?? ''),
            'expires_in' => (int) ($response['json']['expires_in'] ?? 0),
        ];
    }

    public function __construct(
        private Http $http,
        private ?string $consumerKey = null,
        private ?string $consumerSecret = null,
        private ?string $accessToken = null,
        private ?string $accessSecret = null,
        private string $apiBase = 'https://api.x.com/2',
        private ?string $bearer = null,
    ) {
    }

    public function tweet(string $text, ?string $imageBinary = null, ?string $replyTo = null): string
    {
        $payload = ['text' => $text];

        if ($replyTo !== null) {
            $payload['reply'] = ['in_reply_to_tweet_id' => $replyTo];
        }

        if ($imageBinary !== null && (string) $this->accessSecret !== '') {
            $mediaId = $this->uploadMedia($imageBinary);
            if ($mediaId !== null) {
                $payload['media'] = ['media_ids' => [$mediaId]];
            }
        }

        $url = $this->apiBase . '/tweets';
        $response = $this->http->request('POST', $url, [
            'headers' => [
                $this->authHeader('POST', $url, []),
                'User-Agent: arkprem-scheduler',
            ],
            'json' => $payload,
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = (string) ($response['json']['detail'] ?? $response['json']['title'] ?? $response['body']);
            throw new PublishException(PublishException::API, 'x nolak tweet', $detail, $response['status']);
        }

        $id = $response['json']['data']['id'] ?? null;
        if ($id === null) {
            throw new PublishException(PublishException::API, 'x ga balikin tweet id', (string) $response['body']);
        }

        return (string) $id;
    }

    /** @return array{id:string,username:string} */
    public function me(): array
    {
        $url = $this->apiBase . '/users/me';
        $response = $this->http->request('GET', $url, [
            'headers' => [
                $this->authHeader('GET', $url, []),
                'User-Agent: arkprem-scheduler',
            ],
        ]);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = (string) ($response['json']['detail'] ?? $response['json']['title'] ?? $response['body']);
            throw new PublishException(PublishException::API, 'x nolak kredensial', $detail, $response['status']);
        }

        return [
            'id' => (string) ($response['json']['data']['id'] ?? ''),
            'username' => (string) ($response['json']['data']['username'] ?? ''),
        ];
    }

    /** @return array{access_token:string,refresh_token:string,expires_in:int} */
    public function refreshOauth2(string $refreshToken, string $clientId, ?string $clientSecret = null): array
    {
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        if ($clientSecret !== null && $clientSecret !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode(rawurlencode($clientId) . ':' . rawurlencode($clientSecret));
        }

        $options = [
            'headers' => $headers,
            'form' => [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => $clientId,
            ],
        ];

        $response = $this->http->request('POST', self::TOKEN, $options);

        // endpoint token kadang balikin redirect, body form ga ikut kalau dibiarin ngikutin sendiri
        $location = $response['headers']['location'] ?? '';
        if ($response['status'] >= 300 && $response['status'] < 400 && $location !== '') {
            $response = $this->http->request('POST', $location, $options);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = (string) ($response['json']['error_description'] ?? $response['json']['error'] ?? $response['body']);
            throw new PublishException(PublishException::CREDENTIALS, 'refresh oauth2 x ditolak', $detail, $response['status']);
        }

        return [
            'access_token' => (string) ($response['json']['access_token'] ?? ''),
            'refresh_token' => (string) ($response['json']['refresh_token'] ?? $refreshToken),
            'expires_in' => (int) ($response['json']['expires_in'] ?? 0),
        ];
    }

    private function authHeader(string $method, string $url, array $query): string
    {
        if ((string) $this->bearer !== '') {
            return 'Authorization: Bearer ' . $this->bearer;
        }

        return 'Authorization: ' . $this->authorization($method, $url, $query);
    }

    /** null artinya media dilewati, teks tetap dikirim */
    private function uploadMedia(string $binary): ?string
    {
        if ((string) $this->accessSecret === '') {
            return null;
        }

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
            'oauth_consumer_key' => (string) $this->consumerKey,
            'oauth_nonce' => bin2hex(random_bytes(16)),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp' => (string) time(),
            'oauth_token' => (string) $this->accessToken,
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

        $signingKey = rawurlencode((string) $this->consumerSecret) . '&' . rawurlencode((string) $this->accessSecret);
        $params['oauth_signature'] = base64_encode(hash_hmac('sha1', $baseString, $signingKey, true));

        $header = [];
        foreach ($params as $key => $value) {
            $header[] = rawurlencode((string) $key) . '="' . rawurlencode((string) $value) . '"';
        }

        return 'OAuth ' . implode(', ', $header);
    }
}
