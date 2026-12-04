<?php
declare(strict_types=1);

final class Logger
{
    private string $path;

    public function __construct(string $channel)
    {
        $dir = APP_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $this->path = $dir . '/' . $channel . '-' . date('Y-m') . '.log';
    }

    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warn(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    private function write(string $level, string $message): void
    {
        $line = sprintf("[%s] %-5s %s\n", date('Y-m-d H:i:s'), $level, $message);
        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);

        // manual di terminal harus kelihatan, cron ga perlu salinan kedua di stdout
        $tty = defined('STDOUT') && function_exists('stream_isatty') && @stream_isatty(STDOUT);
        if ($tty || getenv('ARKSCHED_ECHO')) {
            fwrite($level === 'ERROR' ? STDERR : STDOUT, $line);
        }
    }
}
