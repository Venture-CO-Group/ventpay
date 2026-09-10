<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Tenancy\PostgresTenantContext;
use App\Providers\ModuleServiceProvider;
use RuntimeException;

/**
 * Platform module — Money value object, idempotency, audit, outbox, TenantContext and RLS plumbing.
 */
final class PlatformServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            TenantContext::class => PostgresTenantContext::class,
        ];
    }

    public function boot(): void
    {
        parent::boot();

        $this->refuseDatabaseSessions();
    }

    /**
     * Laravel's database session handler writes the client IP into every row,
     * and ventPay stores country codes only (CLAUDE.md 4.12). The sessions
     * table left with the users migration, so the driver could not work
     * anyway — this replaces it with a refusal that says why.
     *
     * It fires when the driver is resolved, not at boot: a console command has
     * no session, and a misconfigured .env should not stop `artisan` from
     * telling the developer what is wrong.
     */
    private function refuseDatabaseSessions(): void
    {
        $this->app->make('session')->extend('database', function (): never {
            throw new RuntimeException(
                'SESSION_DRIVER=database is not supported: it stores a raw client IP '
                .'(CLAUDE.md 4.12) and ventPay has no sessions table. Use redis.'
            );
        });
    }
}
