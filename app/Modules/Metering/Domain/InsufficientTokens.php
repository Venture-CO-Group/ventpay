<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * There are not enough tokens, and going negative is not on offer
 * (specifikáció 16.4).
 *
 * Refusing is the whole point. A balance that slides below zero because
 * nobody stopped it means the service ran for free until somebody noticed —
 * and the customer discovers the debt as a surprise. The calling app decides
 * what happens next: block the action, or offer a purchase.
 */
final class InsufficientTokens extends RuntimeException implements Conflict
{
    public function __construct(
        public readonly int $requested,
        public readonly int $available,
    ) {
        parent::__construct(
            "The wallet has {$available} token(s) available and {$requested} were asked for."
        );
    }

    public function problemType(): string
    {
        return 'insufficient-tokens';
    }
}
