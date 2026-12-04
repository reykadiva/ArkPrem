<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

$appRoot = __DIR__ . '/scheduler';
$logFile = $appRoot . '/storage/logs/fatal.log';

// diag nampilin path server, jadi cuma kebuka pakai kunci yang ada di file ini
$diagFile = $appRoot . '/storage/diag.key';
if (!is_file($diagFile)) {
    @mkdir(dirname($diagFile), 0775, true);
    @file_put_contents($diagFile, bin2hex(random_bytes(16)));
    @chmod($diagFile, 0600);
}
$diagKey = is_file($diagFile) ? trim((string) @file_get_contents($diagFile)) : '';

if (isset($_GET['diag']) && $diagKey !== '' && hash_equals($diagKey, (string) ($_GET['k'] ?? ''))) {
    $sessionOk = @session_start();
    header('Content-Type: text/plain; charset=utf-8');

    $check = static function (string $label, bool $ok, string $detail = ''): void {
        printf("%-22s %s %s\n", $label, $ok ? 'OK  ' : 'GAGAL', $detail);
    };

    echo "scheduler diag\n";
    echo str_repeat('=', 46) . "\n";
    $check('PHP', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION . ' (butuh 8.1+)');
    $check('SAPI', true, PHP_SAPI);
    echo "\n";

    foreach (['curl', 'json', 'session', 'openssl', 'mbstring', 'fileinfo'] as $ext) {
        $check('ext ' . $ext, extension_loaded($ext));
    }
    echo "\n";

    $check('folder scheduler', is_dir($appRoot), $appRoot);
    $check('app.php', is_file($appRoot . '/app.php'));
    $check('src/bootstrap.php', is_file($appRoot . '/src/bootstrap.php'));
    $check('views.php', is_file($appRoot . '/views.php'));
    echo "\n";

    $templates = is_dir($appRoot . '/templates') ? glob($appRoot . '/templates/*.md') : [];
    $check('templates', is_array($templates) && count($templates) > 0, count((array) $templates) . ' file');

    $probe = $appRoot . '/data/.write-probe';
    $writable = false;
    if (is_dir($appRoot . '/data')) {
        $writable = @file_put_contents($probe, 'x') !== false;
        @unlink($probe);
    }
    $check('data bisa ditulis', $writable, is_dir($appRoot . '/data') ? $appRoot . '/data' : 'folder data belum ada');
    $check('store.json ada', is_file($appRoot . '/data/store.json'), is_file($appRoot . '/data/store.json') ? 'sudah pernah setup' : 'belum, wajar kalau baru');
    $storageDir = $appRoot . '/storage/logs';
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0775, true);
    }
    $check('storage bisa ditulis', @is_writable($storageDir), $storageDir);
    echo "\n";

    $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/scheduler.php';
    $check('session', $sessionOk);
    echo "\n";

    echo "date_default_timezone: " . date_default_timezone_get() . "\n";
    echo "DOCUMENT_ROOT: " . ($_SERVER['DOCUMENT_ROOT'] ?? '-') . "\n";
    echo "scheduler.php: " . __FILE__ . "\n";
    exit;
}

try {
    require $appRoot . '/app.php';
} catch (Throwable $e) {
    $dir = dirname($logFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents($logFile, sprintf(
        "[%s] %s: %s in %s:%d\n%s\n\n",
        date('c'),
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    ), FILE_APPEND);

    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $versionNote = version_compare(PHP_VERSION, '8.1.0', '<')
        ? '<p><strong>PHP di domain ini ' . htmlspecialchars(PHP_VERSION) . ', scheduler butuh 8.1 ke atas.</strong> Naikkan versinya di cPanel, MultiPHP Manager, lalu reload.</p>'
        : '';
    // deploy lewat git pull sempat naruh app.php duluan sebelum file kelasnya nyampe
    $deployNote = str_contains($e->getMessage(), 'not found') && str_contains($e->getMessage(), 'Class "')
        ? '<p><strong>File aplikasi belum lengkap, biasanya karena deploy lagi jalan.</strong> Tunggu dua menit, lalu reload halaman ini.</p>'
        : '';
    echo '<!doctype html><meta charset="utf-8"><title>scheduler error</title>'
        . '<style>body{background:#0e1013;color:#e8eaed;font:15px/1.6 system-ui,sans-serif;padding:40px;max-width:820px;margin:0 auto}'
        . 'code,pre{background:#15181d;border:1px solid #262b33;border-radius:6px;padding:12px;display:block;white-space:pre-wrap;overflow-wrap:anywhere}'
        . 'a{color:#f0a44a}</style>'
        . '<h1>scheduler gagal jalan</h1>'
        . $versionNote
        . $deployNote
        . '<p>Pesan: <code>' . htmlspecialchars($e->getMessage()) . '</code></p>'
        . '<p>Lokasi: <code>' . htmlspecialchars($e->getFile() . ':' . $e->getLine()) . '</code></p>'
        . '<p>Detail lengkap ditulis ke <code>' . htmlspecialchars($logFile) . '</code>. Buka file itu di File Manager, bagian paling bawah.</p>'
        . '<p>Diagnosa cepat: tambahkan <code>&amp;k=</code> plus isi file <code>' . htmlspecialchars($diagFile) . '</code> ke URL ini.</p>';
}
