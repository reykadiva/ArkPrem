<?php
declare(strict_types=1);

/**
 * Pembatas percobaan per IP buat endpoint yang bisa ditebak orang.
 * Catatan disimpan di luar public_html, jadi ga bisa diakses dari web.
 */
function ark_rl_dir(): string
{
    $candidates = [
        dirname(__DIR__) . '/.ark-rate',
        sys_get_temp_dir() . '/ark-rate',
    ];

    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
    }

    return '';
}

/** true kalau masih boleh, false kalau sudah kelewat batas */
function ark_rl_hit(string $bucket, int $limit, int $window): bool
{
    $dir = ark_rl_dir();
    if ($dir === '') {
        return true;
    }

    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0');
    $file = $dir . '/' . preg_replace('/[^a-z0-9_-]/i', '', $bucket) . '-' . hash('sha256', $ip) . '.json';
    $now = time();

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        return true;
    }

    flock($handle, LOCK_EX);
    $raw = (string) stream_get_contents($handle);
    $decoded = json_decode($raw, true);
    $hits = is_array($decoded) ? $decoded : [];
    $hits = array_values(array_filter($hits, static fn ($t): bool => (int) $t > $now - $window));

    $allow = count($hits) < $limit;
    if ($allow) {
        $hits[] = $now;
    }

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode($hits));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    // Catat pemblokiran ke Log Center (fail-safe, tidak mengubah keputusan allow/block).
    if (!$allow) {
        try {
            if (!function_exists('ark_log_anomaly')) {
                require_once __DIR__ . '/includes/log_center.php';
            }
            if (function_exists('ark_log_anomaly')) {
                $type = $bucket === 'cek-pesanan' ? 'spam' : 'rate_limit';
                ark_log_anomaly($type, $bucket, 'blocked', [
                    'reason' => 'Terlalu banyak permintaan: batas ' . $limit . ' hit per ' . $window . ' detik terlampaui',
                    'hit_count' => count($hits) . '/' . $limit,
                ]);
            }
        } catch (Throwable $e) {
            error_log('ratelimit log skipped: ' . $e->getMessage());
        }
    }

    return $allow;
}
