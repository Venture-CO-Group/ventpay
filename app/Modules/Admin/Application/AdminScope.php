<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantSummary;
use Closure;
use Illuminate\Support\Facades\Config;

/**
 * Which tenant an admin screen is about — one of them, or all of them.
 *
 * THE OWNER ASKED FOR BOTH VIEWS, SAFELY (2026-09-21). "Safely" is the whole
 * design of this class, because the obvious way to build a platform-wide view
 * is the dangerous one: give the admin a database role that bypasses row
 * level security, and read every tenant's rows in one query. That is one
 * mistake away from showing one customer another customer's figures, and the
 * mistake would be a `where` clause somebody forgot.
 *
 * SO THERE IS NO BYPASS. The platform view binds each tenant IN TURN and adds
 * the answers up. Row level security stays on, forced, for every single read —
 * the same protection the API has — and the aggregate is arithmetic done
 * afterwards rather than a wider query. A bug here shows one tenant's numbers
 * twice or misses a tenant; it cannot show a tenant's rows to somebody
 * scoped to another.
 *
 * The cost is honest and worth naming: one pass per tenant instead of one
 * query. At the scale this system is built for that is cheap, and the day it
 * is not, the answer is a materialised summary — not a wider read.
 *
 * WHO MAY SEE IT is decided at the route, not here: the platform view is
 * `owner` and nothing less. This class only knows how to gather.
 */
final readonly class AdminScope
{
    public function __construct(
        private TenantContext $tenants,
        private TenantDirectory $directory,
    ) {}

    public const SESSION_KEY = 'ventpay.admin.tenant';

    /** The world this session looks at (ADR 0004 §7); U2c adds the switch. */
    public const MODE_SESSION_KEY = 'ventpay.admin.mode';

    /**
     * Run the reader once per tenant, and hand back what each one said.
     *
     * @template T
     *
     * @param  Closure(string): T  $read  receives the tenant id, runs bound to it
     * @return array<string, T> tenant id → that tenant's answer
     */
    public function acrossTenants(Closure $read): array
    {
        $answers = [];

        foreach ($this->directory->all() as $tenant) {
            // `runFor` binds the tenant on the database session and unbinds it
            // afterwards, so the policy applies to every statement inside —
            // including any a future reader adds without thinking about it.
            $answers[$tenant->id] = $this->tenants->runFor(
                $tenant->id,
                fn (): mixed => $read($tenant->id),
                $this->sessionMode(),
            );
        }

        return $answers;
    }

    /**
     * The tenants somebody may choose between.
     *
     * THE ONE REQUEST-PATH USE OF `TenantDirectory`, and the contract test
     * that forbids the rest names this class by hand. The reason it is
     * allowed here and nowhere else: a multi-tenant admin interface cannot
     * work without letting an administrator pick a tenant, and picking needs
     * a list. What it does NOT grant is the figures — an aggregate across
     * tenants is the `owner` route, separately.
     *
     * EVERY TENANT, FOR EVERY ADMINISTRATOR — owner decision, 2026-09-22.
     * There is no per-administrator tenant boundary: whoever gets through the
     * door may select any tenant and read its figures. The `owner` role on
     * the platform route guards the AGGREGATE, not the data.
     *
     * The day that changes, this method is the one place to narrow — every
     * screen reads its list from here, so none of them would have to be
     * touched. `workspace_members` is the tenant-scoped table that would
     * carry the assignment.
     *
     * AND ONE MORE THING TO NARROW WITH IT: the audit screen pages by the
     * audit trail's `sequence`, which is ONE sequence across all tenants.
     * Today that is harmless — whoever sees one tenant sees them all — but
     * the gaps between neighbouring cursors show how much the other tenants
     * wrote in between. Narrow this list, and that becomes a side channel
     * between tenants; the audit cursor would then need a per-tenant order.
     * The token wallet's movement cursor pages by `token_transactions.sequence`,
     * also global — the same applies to it.
     *
     * @return list<TenantSummary>
     */
    public function selectableTenants(): array
    {
        return $this->directory->all();
    }

    /**
     * The tenant this session is looking at — if it may still look at it.
     *
     * RE-CHECKED ON EVERY READ, not only when the selector stores it: a tenant
     * can be deleted or suspended while a session is open, and the session
     * would carry the id on. Row level security would then answer with
     * nothing, and the screen would render a confident "no customers" or "no
     * revenue" with a tenant id beside it.
     *
     * ONE PLACE, because every screen needs it. It lived inline in the
     * dashboard and the subscription list, and the next nine screens would
     * have been nine more copies of a rule a mutation test once caught
     * missing.
     */
    public function sessionTenant(): ?string
    {
        $tenantId = session(self::SESSION_KEY);

        if (! is_string($tenantId)) {
            return null;
        }

        foreach ($this->selectableTenants() as $tenant) {
            if ($tenant->id === $tenantId) {
                return $tenantId;
            }
        }

        return null;
    }

    /**
     * Run the reader for one tenant.
     *
     * @template T
     *
     * @param  Closure(string): T  $read
     * @return T
     */
    public function forTenant(string $tenantId, Closure $read): mixed
    {
        return $this->tenants->runFor($tenantId, fn (): mixed => $read($tenantId), $this->sessionMode());
    }

    /**
     * Test or live, as this session chose — and live by default once real
     * money may move, test before (ADR 0004 §7). A stored value that is not
     * a mode reads as the default rather than as an error: it came from a
     * session, not from a caller who could be told.
     */
    public function sessionMode(): Mode
    {
        $stored = session(self::MODE_SESSION_KEY);

        return (is_string($stored) ? Mode::tryFrom($stored) : null)
            ?? Mode::fromLivemode(Config::get('ventpay.live.payments') === true);
    }
}
