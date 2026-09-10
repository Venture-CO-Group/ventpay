<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;

/**
 * Holds the current tenant and mirrors it onto the database session, where the
 * row level security policies read it.
 */
final class PostgresTenantContext implements TenantContext
{
    private ?string $tenantId = null;

    public function __construct(private readonly DatabaseManager $database) {}

    public function has(): bool
    {
        return $this->tenantId !== null;
    }

    public function id(): string
    {
        if ($this->tenantId === null) {
            throw new TenantContextMissing('No tenant is bound.');
        }

        return $this->tenantId;
    }

    public function bind(string $tenantId): void
    {
        $this->tenantId = $tenantId;
        $this->apply($tenantId);
    }

    public function forget(): void
    {
        $this->tenantId = null;
        $this->apply('');
    }

    public function runFor(string $tenantId, Closure $callback): mixed
    {
        $previous = $this->tenantId;

        $this->bind($tenantId);

        try {
            return $callback();
        } finally {
            $previous === null ? $this->forget() : $this->bind($previous);
        }
    }

    /**
     * set_config with is_local = false: the value lives for the connection, not
     * the transaction, so it survives the statements that follow.
     */
    private function apply(string $value): void
    {
        $connection = $this->database->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        $connection->statement('select set_config(?, ?, false)', [$variable, $value]);
    }
}
