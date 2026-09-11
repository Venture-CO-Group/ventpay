<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final class DatabaseTenants implements Tenants
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $context,
    ) {}

    public function timezone(): string
    {
        $timezone = $this->database->connection()
            ->table('tenants')
            ->where('id', $this->context->id())
            ->value('timezone');

        if ($timezone === null) {
            throw new RuntimeException('This tenant has no timezone, so no billing boundary can be computed.');
        }

        return (string) $timezone;
    }
}
