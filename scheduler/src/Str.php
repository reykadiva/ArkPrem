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
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length, 'UTF-8');
        }

        preg_match('/^.{0,' . $length . '}/us', $value, $m);

        return $m[0] ?? '';
    }
}
