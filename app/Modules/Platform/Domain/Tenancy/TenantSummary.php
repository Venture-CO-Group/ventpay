<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

/**
 * The little a scheduled job needs to know about a tenant it is about to bind.
 *
 * Deliberately three fields. A job enumerating tenants has no business reading
 * their settings, and a fuller object here would be the thing that makes it
 * easy to.
 */
final readonly class TenantSummary
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $timezone,
    ) {}
}
