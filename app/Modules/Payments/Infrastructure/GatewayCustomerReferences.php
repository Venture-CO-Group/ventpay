<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\HostedCheckoutGateway;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Our customer, as the provider knows them (HUMAN-QUEUE #119).
 *
 * The missing link of the charge path: a provider charges a card that hangs
 * from ITS customer, and until this class our own customer id went where the
 * provider's belonged — every charge would have been refused with "no such
 * customer". A gateway without customers (`hosted_checkout` not declared)
 * still gets our id, which is what it had before and what it can use.
 *
 * One provider customer per customer, per provider, per MODE: the test-mode
 * customer does not exist for the live key of the same account, and quoting
 * it after the switch would be a refused renewal.
 */
final readonly class GatewayCustomerReferences
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Customers $customers,
        private GatewayObjectOwners $owners,
        private AuditLog $audit,
        private CurrentActor $actors,
        private GatewayProviders $providers,
    ) {}

    /**
     * The reference to quote to this gateway for this customer, created at
     * the provider on first use.
     */
    public function for(string $customerId, PaymentGateway $gateway): string
    {
        if (! $gateway->capabilities()->supports('hosted_checkout') || ! $gateway instanceof HostedCheckoutGateway) {
            return $customerId;
        }

        // The account gate first: which mode we are in is read from the
        // account on record, and without one there is nobody to create a
        // customer at.
        $gateway->assertUsable();
        // The gateway's own provider, not the tenant's active one: a renewal
        // on a card saved at another gateway quotes THAT gateway's customer
        // (owner decision, 2026-11-01).
        $provider = GatewayFactory::nameOf($gateway) ?? $this->providers->active();
        $livemode = $this->livemode($provider);
        $existing = $this->find($customerId, $livemode, $provider);

        if ($existing !== null) {
            return $existing;
        }

        // From the customer and the mode, never random (spec 12.4): a retry
        // after a lost answer gets the customer the first call made.
        $reference = $gateway->createCustomer(new GatewayCustomerRequest(
            customerId: $customerId,
            email: $this->customers->billingEmail($customerId),
            idempotencyKey: 'customer:'.$customerId.':'.($livemode ? 'live' : 'test'),
        ));

        // A savepoint, because the caller may be inside a transaction of its
        // own; and "or ignore", because two first charges of one customer may
        // race here — the provider's idempotency hands both the same id. The
        // claim in the same transaction: a row without its claim is a card
        // saved on the provider's page that finds no tenant, for ever.
        $stored = $this->database->connection()->transaction(function () use ($customerId, $livemode, $reference, $provider): ?string {
            $this->table()->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'provider' => $provider,
                'livemode' => $livemode,
                'gateway_reference' => $reference,
                'created_at' => Date::now(),
            ]);

            $stored = $this->find($customerId, $livemode, $provider);

            if ($stored === $reference) {
                $this->owners->claim($reference, GatewayObjectKind::Customer, $provider);
            }

            return $stored;
        });

        if ($stored === null) {
            // Not stored and nothing else is: the provider's id is already
            // ours for ANOTHER customer. Quoting it would charge that one.
            throw new RuntimeException("The provider returned {$reference}, which is already another customer's.");
        }

        if ($stored !== $reference) {
            // Somebody else's create won with a different id — possible only
            // past the provider's idempotency window. The stored one stays the
            // truth; ours is an empty customer at the provider.
            return $stored;
        }

        $this->audit->record(
            action: 'gateway_customer.created',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            changes: ['provider' => $provider, 'livemode' => $livemode],
        );

        return $reference;
    }

    /**
     * Which of this tenant's customers a provider reference names, in the
     * current provider and mode. Null for a reference that is not ours.
     */
    public function customerOf(string $reference, ?string $provider = null): ?string
    {
        $provider ??= $this->providers->active();
        $id = $this->table()
            ->where('provider', $provider)
            ->where('livemode', $this->livemode($provider))
            ->where('gateway_reference', $reference)
            ->value('customer_id');

        return $id === null ? null : (string) $id;
    }

    private function find(string $customerId, bool $livemode, string $provider): ?string
    {
        $reference = $this->table()
            ->where('customer_id', $customerId)
            ->where('provider', $provider)
            ->where('livemode', $livemode)
            ->value('gateway_reference');

        return $reference === null ? null : (string) $reference;
    }

    private function livemode(string $provider): bool
    {
        // The bound world's account (ADR 0004 §11) — one per provider per world.
        $live = $this->tenants->mode()->isLive();

        $exists = $this->database->connection()->table('gateway_accounts')
            ->where('provider', $provider)
            ->where('livemode', $live)
            ->exists();

        if (! $exists) {
            throw new RuntimeException("Tenant {$this->tenants->id()} has no {$provider} account on record for this world.");
        }

        return $live;
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('gateway_customers');
    }
}
