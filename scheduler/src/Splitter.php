<?php
declare(strict_types=1);

/** teks yang lewat batas channel dipecah di batas kalimat, bukan dipotong di tengah kata */
final class Splitter
{
    /** @return string[] */
    public static function parts(string $text, int $limit): array
    {
        $text = trim($text);
        if ($text === '' || Str::len($text) <= $limit) {
            return [$text];
        }

        $parts = [];
        $rest = $text;
        while (Str::len($rest) > $limit) {
            $window = Str::slice($rest, 0, $limit);
            $cut = self::breakPoint($window);
            if ($cut < intdiv($limit, 2)) {
                $cut = $limit;
            }
            $parts[] = rtrim(Str::slice($rest, 0, $cut));
            $rest = ltrim(Str::slice($rest, $cut));
        }

        if ($rest !== '') {
            $parts[] = $rest;
        }

        return $parts;
    }

    private static function breakPoint(string $window): int
    {
        foreach (["\n\n", "\n", '. ', '! ', '? ', '; ', ', '] as $needle) {
            $pos = Str::lastPos($window, $needle);
            if ($pos !== null && $pos > 0) {
                // tanda baca ikut bagian sebelumnya, spasi dan baris baru ikut bagian berikutnya
                return $pos + ($needle === "\n\n" || $needle === "\n" ? 0 : strlen($needle));
            }
        }

        $pos = Str::lastPos($window, ' ');

        return $pos !== null && $pos > 0 ? $pos : 0;
    }
}
