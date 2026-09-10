<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * RefreshDatabase, with the schema work sent to the owner connection.
 *
 * The default connection is the application role, which deliberately cannot
 * drop or create tables — that is the point of having two roles. Tests read and
 * write through the application role, so row level security applies to them
 * exactly as it does in production.
 */
trait RefreshesSchema
{
    use RefreshDatabase {
        refreshTestDatabase as refreshSchemaAsOwner;
    }

    private static bool $applicationRoleReady = false;

    /**
     * The application role is provisioning, not schema: it has to exist before
     * anything connects with it, exactly as `make init` arranges.
     */
    protected function refreshTestDatabase(): void
    {
        if (! self::$applicationRoleReady) {
            $this->artisan('ventpay:provision-db')->assertSuccessful();

            self::$applicationRoleReady = true;
        }

        $this->refreshSchemaAsOwner();
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing()
    {
        return [
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => false,
            '--database' => 'pgsql_owner',
        ];
    }
}
