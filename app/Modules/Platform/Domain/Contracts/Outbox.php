<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Outbox\OutboxEvent;

/**
 * Records a domain event in the same transaction as the state change it
 * describes.
 *
 * Modules never dispatch to listeners directly. The whole point is that there
 * is no moment where the event left but the state did not, or the state
 * changed and the event vanished — and a direct dispatch reintroduces exactly
 * that gap.
 */
interface Outbox
{
    public function record(OutboxEvent $event): void;
}
