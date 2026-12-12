<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\PublicLink;

use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\PublicLink\PublicLinkRoute;
use App\Modules\Platform\Domain\Tenancy\Mode;
use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

final readonly class DatabasePublicLinkRoutes implements PublicLinkRoutes
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function register(string $kind, OpaqueToken $token, string $resourceId, DateTimeInterface $expiresAt): void
    {
        $this->table()->insert([
            'token_hash' => $token->hash(),
            'kind' => $kind,
            'tenant_id' => $this->tenants->id(),
            'livemode' => $this->tenants->mode()->isLive(),
            'resource_id' => $resourceId,
            'expires_at' => Carbon::instance($expiresAt),
            'created_at' => Carbon::now(),
        ]);
    }

    public function resolve(string $kind, string $token): ?PublicLinkRoute
    {
        $parsed = OpaqueToken::parse($token);

        if ($parsed === null) {
            return null;
        }

        $row = $this->table()->where('token_hash', $parsed->hash())->where('kind', $kind)
            ->first(['tenant_id', 'livemode', 'resource_id', 'expires_at']);

        return $row === null ? null : new PublicLinkRoute(
            tenantId: (string) $row->tenant_id,
            mode: (bool) $row->livemode ? Mode::Live : Mode::Test,
            resourceId: (string) $row->resource_id,
            expiresAt: Carbon::parse((string) $row->expires_at)->toDateTimeImmutable(),
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('public_link_routes');
    }
}
