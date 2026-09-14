<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

final readonly class GatewayObjectOwner
{
    public function __construct(
        public string $tenantId,
        public GatewayObjectKind $kind,
    ) {}
}
