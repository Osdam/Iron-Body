<?php

namespace App\Services\Trainer;

use RuntimeException;

/** Rechazo previsto de una transferencia de socios: código, estado HTTP y quién se rechazó. */
class TransferRejected extends RuntimeException
{
    /** @param  list<array<string, mixed>>  $items */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $items = [],
    ) {
        parent::__construct($message);
    }
}
