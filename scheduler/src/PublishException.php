<?php
declare(strict_types=1);

final class PublishException extends RuntimeException
{
    public const VALIDATION = 'validasi';
    public const CREDENTIALS = 'kredensial';
    public const API = 'api';
    public const NETWORK = 'jaringan';

    public function __construct(
        public readonly string $stage,
        string $reason,
        public readonly string $detail = '',
        public readonly int $status = 0,
    ) {
        parent::__construct($reason);
    }

    public function short(): string
    {
        $line = $this->stage . ': ' . $this->getMessage();

        return $this->status > 0 ? $line . ' (http ' . $this->status . ')' : $line;
    }
}
