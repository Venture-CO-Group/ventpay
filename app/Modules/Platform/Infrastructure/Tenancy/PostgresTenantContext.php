<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tenancy;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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

    private ?Mode $mode = null;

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

    public function mode(): Mode
    {
        if ($this->tenantId === null || $this->mode === null) {
            throw new TenantContextMissing('No tenant is bound.');
        }

        return $this->mode;
    }

    public function bind(string $tenantId, ?Mode $mode = null): void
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
            $this->mode = $mode ?? $this->deploymentMode();
            $this->apply($tenantId, $this->mode);

            return;
        }

        throw new InvalidArgumentException('A tenant id must be a UUID.');
    }

    public function forget(): void
    {
        $this->tenantId = null;
        $this->mode = null;

        try {
            $this->apply('', null);
        } catch (Throwable) {
            // Clearing runs in a finally block. A dropped connection here must
            // not replace the exception that is already on its way out — and
            // the PHP-side lock has closed either way, because the field is
            // null and a reconnected session carries no tenant variable.
        }
    }

    public function runFor(string $tenantId, Closure $callback, ?Mode $mode = null): mixed
    {
        $previous = $this->tenantId;
        $previousMode = $this->mode;

        $this->bind($tenantId, $mode);

        try {
            return $callback();
        } finally {
            $previous === null ? $this->forget() : $this->bind($previous, $previousMode);
        }
    }

    /**
     * The world a deployment works in when nobody named one: live only once
     * real money may move. Read each time — the switch is configuration, and a
     * cached answer would outlive a config reload in a long-running worker.
     */
    private function deploymentMode(): Mode
    {
        return Mode::fromLivemode(Config::get('ventpay.live.payments') === true);
    }

    /**
     * set_config with is_local = false: the value lives for the connection, not
     * the transaction, so it survives the statements that follow.
     */
    private function apply(string $value, ?Mode $mode): void
    {
        $connection = $this->database->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            // Silently doing nothing would be fail-open: the query builder
            // would still filter, and raw SQL would see everything.
            throw new RuntimeException('ventPay requires PostgreSQL: tenancy is enforced by row level security.');
        }

        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        // The tenant and the mode in ONE statement, so the two can never
        // disagree after a failure halfway (U2a review). The mode is for the
        // policy and the column default U2b turns on (ADR 0004); empty when
        // nothing is bound, which those read through
        // `nullif(current_setting('ventpay.livemode', true), '')::boolean` —
        // NULL, matching no row. (A bare `''::boolean` would be an error.)
        $connection->statement('select set_config(?, ?, false), set_config(?, ?, false)', [
            $variable,
            $value,
            (string) Config::get('ventpay.tenancy.mode_variable'),
            $mode === null ? '' : ($mode->isLive() ? 'true' : 'false'),
        ]);
    }
}
