<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use Illuminate\Support\Carbon;

/**
 * One row of the customer list: who, and since when.
 */
final readonly class CustomerSummary
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $email,
        public Carbon $createdAt,
    ) {}
}
