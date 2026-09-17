<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

/**
 * One movement of tokens, as the caller sees it.
 *
 * Returned from a consumption so a repeat can be recognised without the caller
 * having to ask: the same id coming back means the same movement, not a second
 * one.
 */
final readonly class TokenMovement
{
    public function __construct(
        public string $id,
        public string $walletId,
        public int $amount,
        public string $kind,
        public ?string $consumptionKey = null,
    ) {}
}
