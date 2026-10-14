<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Closure;

/**
 * The tenant every query runs as.
 *
 * Binding a tenant is not a convenience for the query builder: the
 * implementation also tells PostgreSQL, so row level security enforces the same
 * boundary on raw SQL. Application-level filtering alone gets forgotten once.
 */
interface TenantContext
{
    public function has(): bool;

    /**
     * @throws TenantContextMissing when no tenant is bound
     */
    public function id(): string;

    /**
     * The test or live world this context reads and writes (ADR 0004).
     *
     * @throws TenantContextMissing when no tenant is bound
     */
    public function mode(): Mode;

    /**
     * @param  Mode|null  $mode  null: the deployment's own mode — live with
     *                           `PAYMENTS_LIVE` on, test otherwise. A
     *                           transition default (U2a); U2b makes the mode
     *                           a required argument.
     */
    public function bind(string $tenantId, ?Mode $mode = null): void;

    public function forget(): void;

    /**
     * Run a callback as one tenant, then restore whatever was bound before —
     * including when the callback throws.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runFor(string $tenantId, Closure $callback, ?Mode $mode = null): mixed;
}
