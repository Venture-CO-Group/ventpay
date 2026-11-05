<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * A charge taken as paid, read back (CaptureReadback). `providerState` is the
 * provider's own word for it, kept short and whitelisted by the adapter — for
 * an operator's alarm only, never for a tenant (the outbox alarms that carry
 * it are not deliverable webhooks).
 */
final readonly class CaptureReading
{
    public const TAKEN = 'taken';

    public const UNCAPTURED = 'uncaptured';

    public const LOST = 'lost';

    /** The provider does not know the charge, or knows it for another amount. */
    public const CONTRADICTED = 'contradicted';

    /** @param self::TAKEN|self::UNCAPTURED|self::LOST|self::CONTRADICTED $outcome */
    public function __construct(
        public string $outcome,
        public string $providerState,
    ) {}
}
