<?php
declare(strict_types=1);

/** satu-satunya pintu masuk panel: sesi admin.php. ga ada password kedua. */
final class AdminGate
{
    private const MAX_AGE = 43200;
    private const BREAKGLASS_AGE = 7200;

    private bool $admin = false;
    private bool $breakglass = false;

    public static function boot(): self
    {
        if (session_status() === PHP_SESSION_NONE) {
            // nama dan parameter cookie ngikut admin.php, biar sesinya sama
            session_start();
        }

        $gate = new self();
        $gate->breakglass = is_file(APP_ROOT . '/storage/breakglass.enabled');
        $gate->admin = self::adminSessionOk();

        return $gate;
    }

    public function adminOk(): bool
    {
        return $this->admin;
    }

    public function breakglassOn(): bool
    {
        return $this->breakglass;
    }

    public function blocked(): bool
    {
        return !$this->admin && !$this->breakglass;
    }

    /** sesi admin masih ada tapi udah lewat 12 jam, harus login ulang dulu */
    public function expired(): bool
    {
        return !$this->admin && ($_SESSION['admin_logged'] ?? false) === true;
    }

    public function requireAdmin(): never
    {
        $target = '/admin.php?go=scheduler' . ($this->expired() ? '&expired=1' : '');
        header('Location: ' . $target, true, 302);
        exit;
    }

    public function breakglassOk(): bool
    {
        if (!$this->breakglass) {
            return false;
        }

        $at = (int) ($_SESSION['sched_breakglass_at'] ?? 0);

        return $at > 0 && (time() - $at) < self::BREAKGLASS_AGE;
    }

    public function openBreakglass(): void
    {
        $_SESSION['sched_breakglass_at'] = time();
    }

    public function closeBreakglass(): void
    {
        unset($_SESSION['sched_breakglass_at']);
    }

    /** kunci acak buat pemantau uptime yang ga punya sesi admin */
    public static function healthKey(): string
    {
        $path = APP_ROOT . '/storage/health.key';
        if (!is_file($path)) {
            @mkdir(dirname($path), 0775, true);
            $handle = @fopen($path, 'xb');
            if ($handle !== false) {
                fwrite($handle, bin2hex(random_bytes(16)));
                fclose($handle);
                @chmod($path, 0600);
            }
        }

        return is_file($path) ? trim((string) @file_get_contents($path)) : '';
    }

    private static function adminSessionOk(): bool
    {
        if (($_SESSION['admin_logged'] ?? false) !== true) {
            return false;
        }

        // sesi lama sebelum perubahan ini belum punya stempel, admin.php yang ngisi sekali
        $at = (int) ($_SESSION['ark_admin_at'] ?? 0);

        return $at > 0 && (time() - $at) <= self::MAX_AGE;
    }
}
