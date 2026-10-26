<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantTermsStore;
use App\Modules\Platform\Domain\Tenancy\TenantTerms;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseTenantTermsStore implements TenantTermsStore
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function current(): ?TenantTerms
    {
        /** @var object{url: string, version: string, acceptance_text: ?string}|null $row */
        $row = $this->database->connection()->table('tenant_terms')
            ->where('tenant_id', $this->tenants->id())
            ->first(['url', 'version', 'acceptance_text']);

        return $row === null ? null : new TenantTerms((string) $row->url, (string) $row->version, $row->acceptance_text);
    }

    public function set(TenantTerms $terms): void
    {
        $now = Date::now();

        $this->database->connection()->table('tenant_terms')->upsert(
            [[
                'tenant_id' => $this->tenants->id(),
                'url' => $terms->url,
                'version' => $terms->version,
                'acceptance_text' => $terms->acceptanceText,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['tenant_id'],
            ['url', 'version', 'acceptance_text', 'updated_at'],
        );
    }

    public function clear(): void
    {
        $this->database->connection()->table('tenant_terms')->where('tenant_id', $this->tenants->id())->delete();
    }
}
