<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$optss = getopt('', ['count:']);
$count = (int) ($optss['count'] ?? 3);

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$now = new DateTimeImmutable('now');

$templates = $store->templates();
printf("template: %d, waktu server: %s\n\n", count($templates), $now->format('Y-m-d H:i'));

foreach ($templates as $template) {
    printf("%s  [%s]  %s\n", $template['enabled'] ? 'ON ' : 'off', $template['id'], $template['name']);
    printf("     %s, channel: %s\n", Schedule::describe($template), implode(', ', $template['channels']));
    foreach (Schedule::upcoming($template, $now, $count) as $when) {
        printf("     - %s\n", $when->format('D Y-m-d H:i'));
    }
    printf("\n");
}
