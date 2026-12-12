<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\PublicLink\PublicLinkRoute;
use DateTimeInterface;

/**
 * ADR 0007: how a request that carries nothing but a token finds its tenant.
 * One store for every kind of token page, kept by Platform; a module registers
 * its own resource under its own kind and resolves only that kind.
 *
 * The store is read by token hash from anywhere (the request has no tenant
 * yet) and written only for the tenant bound (row-level security); a route is
 * never re-pointed.
 */
interface PublicLinkRoutes
{
    /** Inside the bound tenant and world; within the caller's transaction. */
    public function register(string $kind, OpaqueToken $token, string $resourceId, DateTimeInterface $expiresAt): void;

    /** Null for a token that names nothing of this kind. */
    public function resolve(string $kind, string $token): ?PublicLinkRoute;
}
