<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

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
        // The value arrives from a token claim or a session. Anything but a
        // UUID would reach the policy's ::uuid cast and surface as a 500 with
        // the statement in it.
        if (Str::isUuid($tenantId)) {
            // CANONICAL, because a UUID has more than one spelling and
            // `Str::isUuid` accepts both. Postgres canonicalises for us
            // everywhere the value meets a `uuid` column, so two spellings are
            // one tenant to the policies — but not to anything that treats the
            // id as TEXT. The usage reference digest does exactly that, and an
            // uppercase id therefore produced a second identity for the same
            // batch: measured, two rows, two hundred units billed for one
            // report. One spelling from here down, so no reader downstream has
            // to know this.
            $tenantId = strtolower($tenantId);

            $this->tenantId = $tenantId;
            $this->apply($tenantId);

            return;
        }

        throw new InvalidArgumentException('A tenant id must be a UUID.');
    }

    public function forget(): void
    {
        $this->tenantId = null;

        try {
            $this->apply('');
        } catch (Throwable) {
            // Clearing runs in a finally block. A dropped connection here must
            // not replace the exception that is already on its way out — and
            // the PHP-side lock has closed either way, because the field is
            // null and a reconnected session carries no tenant variable.
        }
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
            // Silently doing nothing would be fail-open: the query builder
            // would still filter, and raw SQL would see everything.
            throw new RuntimeException('ventPay requires PostgreSQL: tenancy is enforced by row level security.');
        }

        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        $connection->statement('select set_config(?, ?, false)', [$variable, $value]);
    }
}
