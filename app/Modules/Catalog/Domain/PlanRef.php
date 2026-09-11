<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

final readonly class PlanRef
{
    public function __construct(
        public string $id,
        public string $productId,
        public string $key,
        public string $name,
    ) {}
}
