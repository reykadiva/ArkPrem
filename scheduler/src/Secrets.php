<?php
declare(strict_types=1);

/** token disimpan terenkripsi di store.json, kuncinya di luar public_html */
final class Secrets
{
    private const PREFIX = 'enc:v1:';
    private static ?string $key = null;
    private static bool $failed = false;

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    public static function available(): bool
    {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '' || self::isEncrypted($plain) || !self::available()) {
            return $plain;
        }

        $key = self::key();
        if ($key === null) {
            return $plain;
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            return $plain;
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $value): string
    {
        if (!self::isEncrypted($value)) {
            return $value;
        }

        $key = self::key();
        if ($key === null || !self::available()) {
            return '';
        }

        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }

        $plain = openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16)
        );

        return $plain === false ? '' : $plain;
    }

    public static function keyFile(): string
    {
        foreach (self::candidates() as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return self::candidates()[0];
    }

    public static function keyExists(): bool
    {
        foreach (self::candidates() as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    private static function candidates(): array
    {
        return [
            dirname(dirname(APP_ROOT)) . '/.scheduler-store.key',
            APP_ROOT . '/storage/store.key',
        ];
    }

    private static function key(): ?string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        if (self::$failed) {
            return null;
        }

        foreach (self::candidates() as $path) {
            if (is_file($path)) {
                $raw = @file_get_contents($path);
                $key = $raw === false ? '' : base64_decode(trim($raw), true);
                if (is_string($key) && strlen($key) === 32) {
                    return self::$key = $key;
                }
            }
        }

        foreach (self::candidates() as $path) {
            $dir = dirname($path);
            if (!is_dir($dir) || !is_writable($dir)) {
                continue;
            }
            // bikin dengan mode eksklusif biar cron dan panel ga bikin kunci berbeda di detik yang sama
            $fresh = random_bytes(32);
            $handle = @fopen($path, 'xb');
            if ($handle !== false) {
                fwrite($handle, base64_encode($fresh) . "\n");
                fclose($handle);
                @chmod($path, 0600);
            }
            $raw = @file_get_contents($path);
            $key = $raw === false ? '' : base64_decode(trim($raw), true);
            if (is_string($key) && strlen($key) === 32) {
                return self::$key = $key;
            }
        }

        self::$failed = true;

        return null;
    }
}
