<?php
declare(strict_types=1);

final class Str
{
    // hosting tanpa ekstensi mbstring tetap harus bisa hitung panjang UTF-8 dengan benar
    public static function len(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        return (int) preg_match_all('/./us', $value);
    }

    public static function cut(string $value, int $length): string
    {
        return self::slice($value, 0, $length);
    }

    public static function slice(string $value, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return (string) mb_substr($value, $start, $length, 'UTF-8');
        }

        preg_match_all('/./us', $value, $matches);
        $chars = $matches[0] ?? [];

        return implode('', array_slice($chars, $start, $length));
    }

    public static function lastPos(string $value, string $needle): ?int
    {
        if (function_exists('mb_strrpos')) {
            $pos = mb_strrpos($value, $needle, 0, 'UTF-8');

            return $pos === false ? null : $pos;
        }

        $pos = strrpos($value, $needle);
        if ($pos === false) {
            return null;
        }

        return (int) preg_match_all('/./us', substr($value, 0, $pos));
    }
}
