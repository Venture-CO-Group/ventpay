<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The key has been used before, for something else.
 *
 * Idempotency means the same report costing once — not any report carrying a
 * familiar string being free. A key that already belongs to another wallet, or
 * to a different quantity, is a caller mistake: answering it with the earlier
 * movement charges nobody and hands out the service.
 *
 * Loud on purpose. The alternative failure is silent and permanent: a product
 * that reuses one key for every use would be billed exactly once, ever, and
 * the first invoice anybody questions would be a year late.
 */
final class ConsumptionKeyReused extends RuntimeException implements Conflict
{
    public function __construct(
        public readonly string $consumptionKey,
        string $because,
    ) {
        parent::__construct("The consumption key has already been used for {$because}.");
    }

    public function problemType(): string
    {
        return 'consumption-key-reused';
    }
}
