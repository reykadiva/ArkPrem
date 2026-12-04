<?php
declare(strict_types=1);

final class Schedule
{
    /** @return array{slot:string,at:DateTimeImmutable}|null */
    public static function due(array $group, DateTimeImmutable $now, int $graceMinutes, int $jitterSeconds = 0): ?array
    {
        foreach ($group['slots'] ?? [] as $slot) {
            $at = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $slot);
            if ($now < $at) {
                continue;
            }
            if ($now < $at->modify('+' . self::offset($group, $at, $jitterSeconds) . ' seconds')) {
                continue;
            }
            if ($now <= $at->modify('+' . $graceMinutes . ' minutes')) {
                return ['slot' => $slot, 'at' => $at];
            }
        }

        return null;
    }

    /** geser acak per slot, tapi nilainya sama tiap kali cron ngecek slot yang sama */
    public static function offset(array $group, DateTimeImmutable $at, int $jitterSeconds): int
    {
        if ($jitterSeconds <= 0) {
            return 0;
        }

        return crc32(self::key($group, $at)) % $jitterSeconds;
    }

    /** @return DateTimeImmutable[] */
    public static function upcoming(array $group, DateTimeImmutable $now, int $count = 5): array
    {
        $out = [];
        $days = 0;

        while (count($out) < $count && $days < 14) {
            $day = $now->modify('+' . $days . ' days')->format('Y-m-d');
            foreach ($group['slots'] ?? [] as $slot) {
                $at = new DateTimeImmutable($day . ' ' . $slot);
                if ($at > $now) {
                    $out[] = $at;
                }
            }
            $days++;
        }

        usort($out, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        return array_slice($out, 0, $count);
    }

    public static function key(array $group, DateTimeImmutable $at): string
    {
        return $group['id'] . '@' . $at->format('Y-m-d H:i');
    }

    public static function describe(array $group): string
    {
        $slots = $group['slots'] ?? [];
        $count = count($group['texts'] ?? []);

        return sprintf('jam %s, %d teks diputar', implode(' / ', $slots), $count);
    }

    /** berapa kiriman per hari untuk satu grup */
    public static function perDay(array $group): int
    {
        return count($group['slots'] ?? []);
    }
}
