<?php
declare(strict_types=1);

final class Threads
{
    private const BASE = 'https://graph.threads.net/v1.0';
    private const REFRESH = 'https://graph.threads.net/refresh_access_token';

    public function __construct(private Http $http)
    {
    }

    public function publish(string $userId, string $token, string $text, ?string $imageUrl = null, int $timeout = 60): string
    {
        $params = [
            'media_type' => $imageUrl === null ? 'TEXT' : 'IMAGE',
            'text' => $text,
            'access_token' => $token,
        ];
        if ($imageUrl !== null) {
            $params['image_url'] = $imageUrl;
        }

        $created = $this->http->request('POST', self::BASE . '/' . rawurlencode($userId) . '/threads', ['form' => $params]);
        $this->assertOk($created, 'bikin container');
        $creationId = $created['json']['id'] ?? null;
        if ($creationId === null) {
            throw new RuntimeException('container ga balikin id: ' . $created['body']);
        }

        $this->awaitContainer($userId, $token, (string) $creationId, $timeout);

        $published = $this->http->request('POST', self::BASE . '/' . rawurlencode($userId) . '/threads_publish', [
            'form' => ['creation_id' => (string) $creationId, 'access_token' => $token],
        ]);
        $this->assertOk($published, 'publish container');
        $id = $published['json']['id'] ?? null;
        if ($id === null) {
            throw new RuntimeException('publish ga balikin id: ' . $published['body']);
        }

        return (string) $id;
    }

    /** @return array{access_token:string,expires_in:int} */
    public function refresh(string $token): array
    {
        $response = $this->http->request('GET', self::REFRESH . '?grant_type=th_refresh_token&access_token=' . rawurlencode($token));
        $this->assertOk($response, 'refresh token');

        return [
            'access_token' => (string) ($response['json']['access_token'] ?? ''),
            'expires_in' => (int) ($response['json']['expires_in'] ?? 0),
        ];
    }

    /** @return array{id:string,username:string} */
    public function profile(string $token): array
    {
        $response = $this->http->request(
            'GET',
            self::BASE . '/me?fields=id,username&access_token=' . rawurlencode($token)
        );
        $this->assertOk($response, 'cek profil');

        return [
            'id' => (string) ($response['json']['id'] ?? ''),
            'username' => (string) ($response['json']['username'] ?? ''),
        ];
    }

    private function awaitContainer(string $userId, string $token, string $creationId, int $timeout): void
    {
        $deadline = time() + $timeout;
        while (time() < $deadline) {
            $status = $this->http->request('GET', sprintf(
                '%s/%s?fields=status,error_message&access_token=%s',
                self::BASE . '/' . rawurlencode($userId),
                rawurlencode($creationId),
                rawurlencode($token)
            ));
            $this->assertOk($status, 'cek status container');
            $phase = $status['json']['status'] ?? 'FINISHED';
            if ($phase === 'FINISHED') {
                return;
            }
            if ($phase === 'ERROR' || $phase === 'EXPIRED') {
                $message = $status['json']['error_message'] ?? $phase;
                throw new RuntimeException('container gagal: ' . $message);
            }
            sleep(3);
        }
    }

    private function assertOk(array $response, string $stage): void
    {
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return;
        }
        $detail = $response['json']['error']['message'] ?? $response['body'];
        throw new RuntimeException(sprintf('threads %s http %d: %s', $stage, $response['status'], $detail));
    }
}
