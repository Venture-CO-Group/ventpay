<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\PublicLink;

use App\Modules\Platform\Domain\Tenancy\Mode;
use DateTimeImmutable;

/** Where a token leads: a resource of one kind, in one tenant and world. */
final readonly class PublicLinkRoute
{
    public function __construct(
        public string $tenantId,
        public Mode $mode,
        public string $resourceId,
        public DateTimeImmutable $expiresAt,
    ) {}
}
