<?php
declare(strict_types=1);

/**
 * Pemicu workflow GitHub dari cron cPanel.
 *
 * Penjadwal GitHub kadang tidak jalan untuk workflow yang baru ditambahkan,
 * sementara cron cPanel di server ini terbukti jalan tiap menit. Skrip ini
 * memanggil workflow_dispatch lewat API, jadi jadwalnya dipegang server sendiri.
 *
 * Pakai:
 *   php scheduler/bin/tg-tick.php            balas otomatis
 *   php scheduler/bin/tg-tick.php promo      pengirim promo
 *   php scheduler/bin/tg-tick.php scan       pemindai grup
 *
 * Cron cPanel, tiap 2 menit untuk balas otomatis:
 */

// */2 * * * * /usr/local/bin/php /home/arkpremw/public_html/scheduler/bin/tg-tick.php > /dev/null 2>&1

require __DIR__ . '/../src/bootstrap.php';

$store = new Store();
date_default_timezone_set((string) $store->setting('timezone', 'Asia/Jakarta'));
$token = trim((string) $store->setting('tg_gh_token', ''));
$repo = trim((string) $store->setting('tg_repo', 'reykadiva/ArkPrem'));
$branch = trim((string) $store->setting('tg_branch', 'main')) ?: 'main';

$workflows = [
    'reply' => 'telegram-inbox.yml',
    'promo' => 'telegram-promo.yml',
    'scan' => 'telegram-scan.yml',
];

$which = (string) ($argv[1] ?? 'reply');
if (!isset($workflows[$which])) {
    fwrite(STDERR, "pilihan tidak dikenal: {$which}. pakai reply, promo, atau scan\n");
    exit(2);
}

$logDir = APP_ROOT . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$note = static function (string $line) use ($logDir): void {
    @file_put_contents($logDir . '/tg-tick.log', date('c') . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
};

if ($token === '') {
    $note('token github belum diisi di panel');
    fwrite(STDERR, "token github belum diisi di panel, tab Telegram\n");
    exit(1);
}

/**
 * Pengirim promo hanya berguna di jam slot. Memicunya tiap jam cuma bikin run
 * kosong yang menghabiskan menit Actions dan menimpa laporan run sebelumnya.
 * Jam di sini cermin dari tools/telegram/settings.json.
 */
if ($which === 'promo' && ($argv[2] ?? '') !== 'paksa') {
    $jam = (int) date('G');
    if (!in_array($jam, [8, 12, 16, 20], true)) {
        $note("promo: lewat, jam {$jam} bukan jam slot");
        exit(0);
    }
}

$url = 'https://api.github.com/repos/' . $repo . '/actions/workflows/' . $workflows[$which] . '/dispatches';
$handle = curl_init($url);
curl_setopt_array($handle, [
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'Content-Type: application/json',
        'User-Agent: arkprem-cron',
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'ref' => $branch,
        // Sebutkan inputnya sendiri. Tanpa ini workflow memakai nilai bawaan,
        // dan dulu bawaannya dry run, jadi jadwal otomatis tidak pernah kirim.
        'inputs' => [
            'dry_run' => false,
            'audit' => false,
            'force_slot' => '',
        ],
    ], JSON_UNESCAPED_SLASHES),
    CURLOPT_TIMEOUT => 25,
]);
$body = (string) curl_exec($handle);
$status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
$error = (string) curl_error($handle);
curl_close($handle);

if ($status === 204) {
    $note($which . ': dipicu 204');
    exit(0);
}

$note($which . ": gagal http {$status} {$error} " . substr($body, 0, 200));
fwrite(STDERR, "gagal memicu {$which}: http {$status}\n");
if ($body !== '') {
    fwrite(STDERR, substr($body, 0, 300) . "\n");
}
exit(1);
