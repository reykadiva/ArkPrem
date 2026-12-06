<?php
declare(strict_types=1);

/**
 * Klien tipis GitHub Contents API. Panel admin pakai ini buat baca dan tulis
 * file userbot di repo, karena pengirimnya jalan di GitHub Actions, bukan di server ini.
 */
final class TgCloud
{
    private const API = 'https://api.github.com';

    public function __construct(
        private Http $http,
        private string $repo,
        private string $branch,
        private string $token
    ) {
    }

    public static function fromStore(Store $store): self
    {
        return new self(
            new Http(20),
            (string) $store->setting('tg_repo', 'reykadiva/ArkPrem'),
            (string) $store->setting('tg_branch', 'main'),
            (string) $store->setting('tg_gh_token', '')
        );
    }

    public function configured(): bool
    {
        return $this->token !== '' && $this->repo !== '';
    }

    /** @return array{content:string,sha:string}|null */
    public function get(string $path): ?array
    {
        if (!$this->configured()) {
            return null;
        }
        $url = self::API . '/repos/' . $this->repo . '/contents/' . ltrim($path, '/') . '?ref=' . rawurlencode($this->branch);
        $res = $this->http->request('GET', $url, ['headers' => $this->headers()]);
        if ($res['status'] !== 200 || !is_array($res['json'])) {
            return null;
        }
        $content = $res['json']['content'] ?? '';
        $sha = (string) ($res['json']['sha'] ?? '');
        if (!is_string($content) || $sha === '') {
            return null;
        }

        return ['content' => (string) base64_decode(str_replace("\n", '', $content), true), 'sha' => $sha];
    }

    public function put(string $path, string $content, string $message): bool
    {
        if (!$this->configured()) {
            return false;
        }
        $current = $this->get($path);
        $payload = [
            'message' => $message,
            'content' => base64_encode($content),
            'branch' => $this->branch,
        ];
        if ($current !== null) {
            $payload['sha'] = $current['sha'];
        }
        $url = self::API . '/repos/' . $this->repo . '/contents/' . ltrim($path, '/');
        $res = $this->http->request('PUT', $url, ['headers' => $this->headers(), 'json' => $payload]);

        return in_array($res['status'], [200, 201], true);
    }

    public function delete(string $path, string $message): bool
    {
        $current = $this->get($path);
        if ($current === null) {
            return false;
        }
        $url = self::API . '/repos/' . $this->repo . '/contents/' . ltrim($path, '/');
        $res = $this->http->request('DELETE', $url, [
            'headers' => $this->headers(),
            'json' => ['message' => $message, 'sha' => $current['sha'], 'branch' => $this->branch],
        ]);

        return $res['status'] === 200;
    }

    /** Picu workflow_dispatch dari panel. Input kosong berarti pakai nilai bawaan workflow. */
    public function dispatch(string $workflow, array $inputs = []): bool
    {
        if (!$this->configured()) {
            return false;
        }
        $url = self::API . '/repos/' . $this->repo . '/actions/workflows/' . rawurlencode($workflow) . '/dispatches';
        $payload = ['ref' => $this->branch];
        if ($inputs !== []) {
            $payload['inputs'] = $inputs;
        }
        $res = $this->http->request('POST', $url, ['headers' => $this->headers(), 'json' => $payload]);

        return $res['status'] === 204;
    }

    /** @return list<string> nama file di satu folder */
    public function listDir(string $path): array
    {
        if (!$this->configured()) {
            return [];
        }
        $url = self::API . '/repos/' . $this->repo . '/contents/' . ltrim($path, '/') . '?ref=' . rawurlencode($this->branch);
        $res = $this->http->request('GET', $url, ['headers' => $this->headers()]);
        if ($res['status'] !== 200 || !is_array($res['json']) || !array_is_list($res['json'])) {
            return [];
        }
        $names = [];
        foreach ($res['json'] as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'file' && isset($item['name'])) {
                $names[] = (string) $item['name'];
            }
        }
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function headers(): array
    {
        return [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: arkprem-scheduler',
        ];
    }
}
