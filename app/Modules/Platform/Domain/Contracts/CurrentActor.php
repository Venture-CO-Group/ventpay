<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Audit\AuditActor;

/**
 * Who is making the current change.
 *
 * Audit rows are append-only and kept for years, so an actor recorded wrongly
 * is recorded wrongly for ever. "Who published this plan version, whose price
 * the customer is now disputing" is precisely the question an admin API is
 * audited to answer, and `system` is not an answer.
 *
 * Bound per request by the middleware that authenticated the caller; a
 * scheduled job or a relay leaves it unbound, and system is then the truth.
 */
interface CurrentActor
{
    public function actor(): AuditActor;

    public function bind(AuditActor $actor): void;

    public function forget(): void;
}
