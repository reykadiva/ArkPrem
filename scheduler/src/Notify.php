<?php
declare(strict_types=1);

final class Notify
{
    public function __construct(
        private Store $store,
        private Http $http,
        private Logger $logger,
    ) {
    }

    public function configured(): bool
    {
        return (string) $this->store->setting('telegram_bot_token', '') !== ''
            && (string) $this->store->setting('telegram_chat_id', '') !== '';
    }

    public function send(string $text): bool
    {
        if (!$this->configured()) {
            return false;
        }

        $token = (string) $this->store->setting('telegram_bot_token', '');
        $chat = (string) $this->store->setting('telegram_chat_id', '');

        try {
            $response = $this->http->request(
                'POST',
                'https://api.telegram.org/bot' . $token . '/sendMessage',
                ['form' => [
                    'chat_id' => $chat,
                    'text' => $text,
                    'disable_web_page_preview' => 'true',
                ]]
            );

            if ($response['status'] >= 200 && $response['status'] < 300) {
                return true;
            }

            $this->logger->warn('telegram ditolak http ' . $response['status'] . ': ' . $response['body']);

            return false;
        } catch (Throwable $e) {
            $this->logger->warn('telegram error: ' . $e->getMessage());

            return false;
        }
    }

    /** @param string[] $failures */
    public function failures(array $failures): void
    {
        if ($failures === []) {
            return;
        }

        $body = "arkprem scheduler: " . count($failures) . " kiriman gagal\n\n"
            . implode("\n", array_slice($failures, 0, 8));

        if (count($failures) > 8) {
            $body .= "\n... dan " . (count($failures) - 8) . ' lainnya';
        }

        $this->send($body);
    }
}
