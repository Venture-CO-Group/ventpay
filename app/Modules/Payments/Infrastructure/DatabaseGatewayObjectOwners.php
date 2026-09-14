<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\GatewayObjectOwner;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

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
    ) {}

    public function claim(string $reference, GatewayObjectKind $kind): void
    {
        if ($reference === '') {
            return;
        }

        try {
            // Through a transaction so a repeat rolls back to a savepoint
            // rather than aborting the caller's transaction — this is written
            // inside the one that settles a payment.
            $this->database->connection()->transaction(fn () => $this->table()->insert([
                'provider' => $this->provider(),
                'object_reference' => $reference,
                'object_kind' => $kind->value,
                'tenant_id' => $this->tenants->id(),
                'created_at' => Date::now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already claimed. By this tenant, necessarily: a provider does not
            // hand the same reference to two accounts, and if it somehow did,
            // the first claim is the one that has payments behind it.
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

    private function table(): Builder
    {
        return $this->database->connection()->table('gateway_object_owners');
    }

    private function provider(): string
    {
        return (string) Config::get('ventpay.payments.driver');
    }
}
