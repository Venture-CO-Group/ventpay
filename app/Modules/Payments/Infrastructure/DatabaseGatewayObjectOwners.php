<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\GatewayObjectOwner;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The only table in ventPay that is read with no tenant bound, on purpose.
 *
 * Every query here names the provider as well as the reference. Without it a
 * reference from one provider could answer for another's, and the tenant it
 * returned would be used to bind a session.
 */
final readonly class DatabaseGatewayObjectOwners implements GatewayObjectOwners
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private GatewayProviders $providers,
    ) {}

    public function claim(string $reference, GatewayObjectKind $kind, ?string $provider = null): void
    {
        if ($reference === '') {
            return;
        }

        $provider ??= $this->providers->active();

        try {
            // Through a transaction so a repeat rolls back to a savepoint
            // rather than aborting the caller's transaction — this is written
            // inside the one that settles a payment.
            $this->database->connection()->transaction(fn () => $this->table()->insert([
                'provider' => $provider,
                'object_reference' => $reference,
                'object_kind' => $kind->value,
                'tenant_id' => $this->tenants->id(),
                'created_at' => Date::now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already claimed. Normally by this tenant — a provider does not
            // hand the same reference to two accounts — but this row now
            // decides whose books a movement lands in, so "normally" is not
            // good enough to pass over in silence.
            //
            // A row claimed by somebody else sends the money to their
            // reconciliation, where it counts as another tenant's and nobody
            // looks; ours then reports the payment as an unknown transaction,
            // which says the provider has no record of it — the exact opposite
            // of what happened. Loud, because no automatic repair is right:
            // the first claim may be the correct one.
            $existing = $this->find($provider, $reference);

            if ($existing !== null && $existing->tenantId !== $this->tenants->id()) {
                Log::error('A gateway reference is claimed by another tenant.', [
                    'provider' => $provider,
                    'reference' => $reference,
                    'claimed_by' => $existing->tenantId,
                    'claimed_for' => $this->tenants->id(),
                ]);

                // A connected account decides whose MERCHANT an event moves,
                // and it is claimed at creation, before anything depends on
                // it: refused outright, so the creating transaction rolls back.
                if ($kind === GatewayObjectKind::ConnectedAccount) {
                    throw new RuntimeException('The connected account is already claimed by another tenant.');
                }
            }
        }
    }

    public function find(string $provider, string $reference): ?GatewayObjectOwner
    {
        /** @var object{tenant_id: string, object_kind: string}|null $row */
        $row = $this->table()
            ->where('provider', $provider)
            ->where('object_reference', $reference)
            ->first();

        if ($row === null) {
            return null;
        }

        // from(), not tryFrom(): the column has a CHECK constraint naming
        // exactly these values, so a row that does not map is a deployment
        // mid-rollback reading a kind a newer version wrote. Loud is right
        // there — the caller is a queued job, so it retries and then lands in
        // the dead letter with a human looking at it. A quiet null would read
        // as "no such reference", which is a different and much worse claim.
        return new GatewayObjectOwner($row->tenant_id, GatewayObjectKind::from($row->object_kind));
    }

    public function findMany(string $provider, array $references): array
    {
        if ($references === []) {
            return [];
        }

        $owners = [];

        // Chunked: a month of a busy platform is tens of thousands of
        // references, and PostgreSQL has a bind-parameter ceiling.
        foreach (array_chunk(array_values(array_unique($references)), 1_000) as $chunk) {
            foreach (
                $this->table()
                    ->where('provider', $provider)
                    ->whereIn('object_reference', $chunk)
                    ->get() as $row
            ) {
                $owners[(string) $row->object_reference] = new GatewayObjectOwner(
                    (string) $row->tenant_id,
                    GatewayObjectKind::from((string) $row->object_kind),
                );
            }
        }

        return $owners;
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('gateway_object_owners');
    }
}
