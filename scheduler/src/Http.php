<?php
declare(strict_types=1);

final class Http
{
    public function __construct(private int $timeout = 30)
    {
    }

    /**
     * @param array{headers?:string[],json?:mixed,form?:array,multipart?:array} $options
     * @return array{status:int,body:string,json:?array}
     */
    public function request(string $method, string $url, array $options = []): array
    {
        $headers = $options['headers'] ?? [];
        $body = null;

        // endpoint token X nolak baca body kalau Content-Type-nya dobel, jadi dibuang dulu lalu dipasang satu
        $headers = array_values(array_filter(
            $headers,
            static fn (string $header): bool => stripos(trim($header), 'content-type:') !== 0
        ));

        if (array_key_exists('json', $options)) {
            $body = json_encode($options['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        } elseif (isset($options['form'])) {
            $body = http_build_query($options['form'], '', '&', PHP_QUERY_RFC3986);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif (isset($options['multipart'])) {
            $boundary = bin2hex(random_bytes(12));
            $body = $this->multipart($options['multipart'], $boundary);
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        }

        $handle = curl_init($url);
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            // body POST ga boleh diikutin redirect, curl bakal ngubahnya jadi GET dan body-nya ilang
            CURLOPT_FOLLOWLOCATION => $body === null,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($raw === false) {
            throw new RuntimeException('request gagal: ' . $error);
        }

        $decoded = json_decode((string) $raw, true);

        return [
            'status' => $status,
            'body' => (string) $raw,
            'json' => is_array($decoded) ? $decoded : null,
            'headers' => $responseHeaders,
        ];
    }

    public function download(string $url): string
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
        ]);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($raw === false || $status >= 400) {
            throw new RuntimeException("download {$url} gagal (http {$status}) {$error}");
        }

        return (string) $raw;
    }

    private function multipart(array $fields, string $boundary): string
    {
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= '--' . $boundary . "\r\n";
            if (is_array($value)) {
                $filename = $value['filename'] ?? 'blob';
                $type = $value['type'] ?? 'application/octet-stream';
                $out .= 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $filename . '"' . "\r\n";
                $out .= 'Content-Type: ' . $type . "\r\n\r\n";
                $out .= $value['contents'] . "\r\n";
                continue;
            }
            $out .= 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n";
            $out .= (string) $value . "\r\n";
        }

        return $out . '--' . $boundary . "--\r\n";
    }
}
