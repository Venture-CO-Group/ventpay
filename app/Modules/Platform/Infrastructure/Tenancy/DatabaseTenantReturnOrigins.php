<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseTenantReturnOrigins implements TenantReturnOrigins
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function all(): array
    {
        $origins = [];

        foreach ($this->table()->orderBy('origin')->pluck('origin') as $value) {
            $origin = ReturnOrigin::parse((string) $value);

            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }

    public function allows(string $url): bool
    {
        $origin = ReturnOrigin::ofUrl($url);

        return $origin !== null && $this->table()->where('origin', $origin->value())->exists();
    }

    public function add(array $origins): void
    {
        if ($origins === []) {
            return;
        }

        $now = Date::now();

        $this->table()->insertOrIgnore(array_map(fn (ReturnOrigin $origin): array => [
            'tenant_id' => $this->tenants->id(),
            'livemode' => $this->tenants->mode()->isLive(),
            'origin' => $origin->value(),
            'created_at' => $now,
        ], $origins));
    }

    public function remove(array $origins): void
    {
        if ($origins === []) {
            return;
        }

        $this->table()->whereIn('origin', array_map(fn (ReturnOrigin $o): string => $o->value(), $origins))->delete();
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('tenant_return_urls')
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->isLive());
    }
}
