<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * Answers which tenant the current caller runs as, or null when there is none.
 *
 * Deliberately transport-free: the Domain layer does not know that a caller
 * arrives over HTTP. Identity implements it, and this interface is the only
 * thing that crosses between the two modules.
 */
interface TenantResolver
{
    /**
     * Where the resolved caller is left on the request.
     *
     * The key lives on the contract rather than in the implementation,
     * because everything downstream — rate limiting, audit attribution —
     * needs to read it, and importing Identity's infrastructure to learn a
     * string is exactly the module boundary crossing the contract tests
     * forbid.
     */
    public const IDENTITY_ATTRIBUTE = 'ventpay.service_identity';

    public function resolve(): ?string;

    /**
     * The world the caller resolved by `resolve()` works in (ADR 0004 §7). For
     * a family application it is its credential's — a test client reads and
     * writes test, as a Stripe test key does — never something the request
     * asks for.
     */
    public function mode(): Mode;
}
