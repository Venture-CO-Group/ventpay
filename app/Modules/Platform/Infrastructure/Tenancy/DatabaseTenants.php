<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\TenantSummary;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final class DatabaseTenants implements TenantDirectory, Tenants
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $context,
    ) {}

    public function all(): array
    {
        return $this->database->connection()
            ->table('tenants')
            // Ordered, so a run that fails half way through resumes over the
            // same ground rather than a reshuffled one.
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): TenantSummary => new TenantSummary(
                id: (string) $row->id,
                slug: (string) $row->slug,
                timezone: (string) $row->timezone,
                offboarded: $row->offboarded_at !== null,
            ))
            ->all();
    }

    public function isOffboarded(): bool
    {
        return $this->database->connection()
            ->table('tenants')
            ->where('id', $this->context->id())
            ->whereNotNull('offboarded_at')
            ->exists();
    }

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

    public function name(): string
    {
        return (string) $this->database->connection()
            ->table('tenants')
            ->where('id', $this->context->id())
            ->value('name');
    }
}
