<?php
declare(strict_types=1);

final class Schedule
{
    public static function start(array $template): DateTimeImmutable
    {
        $date = $template['start_date'] ?? date('Y-m-d');
        $slot = $template['slot'] ?? '09:00';

        return new DateTimeImmutable($date . ' ' . $slot);
    }

    /** occurrence yang jatuh tempo sekarang, atau null */
    public static function due(array $template, DateTimeImmutable $now, int $graceMinutes): ?DateTimeImmutable
    {
        $start = self::start($template);
        if ($now < $start) {
            return null;
        }

        $every = self::interval($template);
        $days = (int) floor(($now->getTimestamp() - $start->getTimestamp()) / 86400);
        $index = intdiv($days, $every);
        $candidate = $start->modify('+' . ($index * $every) . ' days');

        $deadline = $candidate->modify('+' . $graceMinutes . ' minutes');

        return $candidate <= $now && $now <= $deadline ? $candidate : null;
    }

    /** @return DateTimeImmutable[] */
    public static function upcoming(array $template, DateTimeImmutable $now, int $count = 5): array
    {
        $start = self::start($template);
        $every = self::interval($template);

        $index = 0;
        if ($now > $start) {
            $days = (int) floor(($now->getTimestamp() - $start->getTimestamp()) / 86400);
            $index = intdiv($days, $every);
        }

        $out = [];
        while (count($out) < $count) {
            $candidate = $start->modify('+' . ($index * $every) . ' days');
            if ($candidate > $now) {
                $out[] = $candidate;
            }
            $index++;
            if ($index > 100000) {
                break;
            }
        }

        return $out;
    }

    public static function key(array $template, DateTimeImmutable $occurrence): string
    {
        return $template['id'] . '@' . $occurrence->format('Y-m-d H:i');
    }

    public static function describe(array $template): string
    {
        $every = self::interval($template);
        $times = 'jam ' . $template['slot'];

        if ($every === 1) {
            return 'tiap hari ' . $times;
        }
        if ($every === 7) {
            return 'tiap minggu ' . $times;
        }

        return 'tiap ' . $every . ' hari ' . $times;
    }

    private static function interval(array $template): int
    {
        return max(1, (int) ($template['every_days'] ?? 1));
    }
}
