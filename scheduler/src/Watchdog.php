<?php
declare(strict_types=1);

/** tugas yang cukup jalan sekali tiap putaran cron: bersihin log, ingetin token, lapor ke healthcheck */
final class Watchdog
{
    public function __construct(
        private Store $store,
        private Http $http,
        private Logger $logger,
        private Notify $notify,
    ) {
    }

    public function afterRun(bool $allOk): void
    {
        $this->trimLogs();
        $this->tokenAlert();
        $this->ping($allOk);
    }

    /** hari ini udah lewat, nanti refresh token gagal tanpa ada yang sadar */
    public function tokenDays(): ?int
    {
        $expires = (string) ($this->store->channel('threads')['expires_at'] ?? '');
        if ($expires === '') {
            return null;
        }

        return (int) floor(((int) strtotime($expires) - time()) / 86400);
    }

    private function trimLogs(): void
    {
        $days = (int) $this->store->setting('log_retention_days', 180);
        if ($days <= 0 || (string) $this->store->setting('maintenance_at', '') === date('Y-m-d')) {
            return;
        }

        $cutoff = time() - $days * 86400;
        $removed = 0;
        foreach (glob(APP_ROOT . '/storage/logs/*.log') ?: [] as $file) {
            if ((int) filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        $this->store->applySettings(['maintenance_at' => date('Y-m-d')]);
        $this->store->save();

        if ($removed > 0) {
            $this->logger->info('log lebih dari ' . $days . ' hari dibersihkan: ' . $removed . ' file');
        }
    }

    private function tokenAlert(): void
    {
        $days = $this->tokenDays();
        if ($days === null) {
            return;
        }

        $sent = (string) $this->store->setting('token_alert', '');
        if ($days > 14) {
            if ($sent !== '') {
                $this->store->applySettings(['token_alert' => '']);
                $this->store->save();
            }

            return;
        }

        $mark = $days <= 0 ? 0 : ($days <= 1 ? 1 : ($days <= 3 ? 3 : ($days <= 7 ? 7 : 14)));
        if ($sent === (string) $mark) {
            return;
        }

        $expires = (string) ($this->store->channel('threads')['expires_at'] ?? '');
        $this->notify->tokenWarning($days, $expires);
        $this->store->applySettings(['token_alert' => (string) $mark, 'token_alert_at' => date('c')]);
        $this->store->save();
    }

    private function ping(bool $allOk): void
    {
        $url = trim((string) $this->store->setting('healthcheck_url', ''));
        if ($url === '') {
            return;
        }

        if (!$allOk) {
            $fail = trim((string) $this->store->setting('healthcheck_fail_url', ''));
            if ($fail !== '') {
                $url = $fail;
            }
        }

        try {
            $this->http->request('GET', $url);
        } catch (Throwable $e) {
            $this->logger->warn('healthcheck ga kehubung: ' . $e->getMessage());
        }
    }
}
