<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use RuntimeException;

final readonly class DatabaseTenantSettings implements TenantSettings
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function fxFallbackEnabled(): bool
    {
        return (bool) $this->database->connection()->table('tenant_settings')
            ->where('tenant_id', $this->tenants->id())
            ->value('fx_fallback_enabled');
    }

    public function baseCurrency(): string
    {
        $currency = $this->database->connection()->table('tenants')
            ->where('id', $this->tenants->id())
            ->value('default_currency');

        if ($currency === null) {
            throw new RuntimeException('This tenant has no base currency.');
        }

        return (string) $currency;
    }

    public function setFxFallbackEnabled(bool $enabled): void
    {
        $now = Date::now();

        $this->database->connection()->table('tenant_settings')->upsert(
            [[
                'tenant_id' => $this->tenants->id(),
                'fx_fallback_enabled' => $enabled,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['tenant_id'],
            ['fx_fallback_enabled', 'updated_at'],
        );
    }
}
