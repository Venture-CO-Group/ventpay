<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/** A full reversal of an issued document (specifikáció 13.3). */
final readonly class StornoRequest
{
    public function __construct(
        public string $number,
        public string $reason,
        public string $idempotencyKey,
    ) {}
}
