<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure;

use App\Modules\Customers\Domain\BillingAddressRef;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerRef;
use App\Modules\Customers\Domain\ExternalRef;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Customers\Domain\TaxIdentityRef;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DatabaseCustomers implements Customers
{
    /** What a forgotten customer is called: a placeholder, never a guess. */
    public const FORGOTTEN_NAME = '[forgotten]';

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly ServiceClients $serviceClients,
        private readonly Outbox $outbox,
    ) {}

    public function create(string $name, ?string $email = null, ?string $externalRef = null): CustomerRef
    {
        // Before anything is written: a rejected reference must leave no row
        // behind for the caller to retry over.
        ExternalRef::assertValid($externalRef);
        $this->assertPrefixAllowed($externalRef);

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('customers')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'external_ref' => $externalRef,
            'name' => $name,
            'email' => $email,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'customer.created',
            resourceType: 'customer',
            resourceId: $id,
            actor: $this->actors->actor(),
            // The name and the address belong on the customer row, not in an
            // eight-year audit trail; the reference is enough to find them.
            changes: ['external_ref' => $externalRef],
        );

        // For the search index (M7.1) and whoever listens next: the id only.
        $this->outbox->record(new OutboxEvent('customer.created', ['customer_id' => $id]));

        return new CustomerRef($id, $name, $externalRef);
    }

    public function find(string $customerId): CustomerRef
    {
        $row = $this->table('customers')->where('id', $customerId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No customer {$customerId} in this tenant.");
        }

        return new CustomerRef((string) $row->id, (string) $row->name, $row->external_ref);
    }

    public function findByExternalRef(string $externalRef): ?CustomerRef
    {
        $row = $this->table('customers')->where('external_ref', $externalRef)->first();

        // Null rather than an exception: an unknown reference is an ordinary
        // answer to a lookup, and the caller decides what it means — for the
        // entitlement endpoint it is a 404, which a consuming app reads as
        // "check your configuration" rather than "this customer lost access".
        if ($row === null) {
            return null;
        }

        // A prefixed service client asking about another app's reference
        // gets the SAME null (SHOULD #5, wizard packet 1 review): the read
        // side of the prefix guard `assertPrefixAllowed()` already enforces
        // on writes — `$externalRef` is the exact value just matched, so no
        // second parse of the row's own column is needed.
        if (! $this->externalRefVisibleToCaller($externalRef)) {
            return null;
        }

        return new CustomerRef((string) $row->id, (string) $row->name, $row->external_ref);
    }

    public function qualifyExternalRef(string $reference): string
    {
        if (str_contains($reference, ':')) {
            return $reference;
        }

        $scope = $this->callerScope();

        return is_string($scope) ? $scope.':'.$reference : $reference;
    }

    public function visibleToCaller(string $customerId): bool
    {
        $scope = $this->callerScope();

        if ($scope === true) {
            return true;
        }

        if ($scope === false) {
            return false;
        }

        $externalRef = $this->externalRefOf($customerId);

        return $externalRef !== null && str_starts_with($externalRef, $scope.':');
    }

    public function externalRefOf(string $customerId): ?string
    {
        $ref = $this->table('customers')->where('id', $customerId)->value('external_ref');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    public function setBillingAddress(
        string $customerId,
        string $country,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $line1 = null,
        ?string $line2 = null,
    ): string {
        // The check and the write in one transaction, under the row's share
        // lock: checked outside it, a forget committing in between would be
        // undone by the very write it should have refused.
        return $this->guarded($customerId, fn (): string => $this->setBillingAddressUnguarded($customerId, $country, $postalCode, $city, $line1, $line2));
    }

    public function setTaxIdentity(string $customerId, string $kind, string $value, string $country): string
    {
        return $this->guarded($customerId, fn (): string => $this->setTaxIdentityUnguarded($customerId, $kind, $value, $country));
    }

    public function attachTaxIdentity(string $customerId, string $taxIdentityId): void
    {
        $this->guarded($customerId, function () use ($customerId, $taxIdentityId): void {
            // The identity must be this customer's own: a profile pointing at
            // another customer's number would invoice the wrong company.
            $owned = $this->table('tax_identities')
                ->where('id', $taxIdentityId)
                ->where('customer_id', $customerId)
                ->exists();

            if (! $owned) {
                throw new InvalidArgumentException("Tax identity {$taxIdentityId} is not customer {$customerId}'s.");
            }

            $updated = $this->table('customer_billing_profiles')->where('customer_id', $customerId)->update([
                'tax_identity_id' => $taxIdentityId,
                'updated_at' => Date::now(),
            ]);

            if ($updated > 0) {
                $this->audit->record(
                    action: 'customer.tax_identity_attached',
                    resourceType: 'customer',
                    resourceId: $customerId,
                    actor: $this->actors->actor(),
                    changes: ['tax_identity_id' => $taxIdentityId],
                );
            }
        });
    }

    public function setBillingProfile(
        string $customerId,
        string $currency,
        ?string $billingAddressId = null,
        ?string $taxIdentityId = null,
        ?string $invoiceEmail = null,
    ): string {
        return $this->guarded($customerId, fn (): string => $this->setBillingProfileUnguarded($customerId, $currency, $billingAddressId, $taxIdentityId, $invoiceEmail));
    }

    public function assertWritable(string $customerId): void
    {
        $row = $this->table('customers')->where('id', $customerId)->sharedLock()->first(['forgotten_at']);

        if ($row === null) {
            throw new InvalidArgumentException("No customer {$customerId} in this tenant.");
        }

        if ($row->forgotten_at !== null) {
            // Emptied on the person's request. Writing something new onto the
            // same row would undo the erasure a field at a time.
            throw new InvalidArgumentException("Customer {$customerId} was forgotten; nothing new may be written about them.");
        }
    }

    public function lock(string $customerId): void
    {
        if ($this->table('customers')->where('id', $customerId)->lockForUpdate()->first(['id']) === null) {
            throw new InvalidArgumentException("No customer {$customerId} in this tenant.");
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guarded(string $customerId, callable $write): mixed
    {
        return $this->database->connection()->transaction(function () use ($customerId, $write): mixed {
            $this->assertWritable($customerId);

            return $write();
        });
    }

    private function setBillingAddressUnguarded(
        string $customerId,
        string $country,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $line1 = null,
        ?string $line2 = null,
    ): string {
        $this->find($customerId);

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            // Two letters, because that is what the tax rules read. A free
            // text country would have to be matched later, by somebody
            // guessing.
            throw new InvalidArgumentException("'{$country}' is not an ISO 3166-1 alpha-2 country code.");
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('addresses')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'customer_id' => $customerId,
            'country' => $country,
            'postal_code' => $postalCode,
            'city' => $city,
            'line1' => $line1,
            'line2' => $line2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'customer.address_added',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            // The country, because the tax decision turns on it. Not the
            // street: an eight-year audit trail is not an address book.
            changes: ['address_id' => $id, 'country' => $country],
        );

        return $id;
    }

    private function setTaxIdentityUnguarded(string $customerId, string $kind, string $value, string $country): string
    {
        $this->find($customerId);

        $now = Date::now();

        $existing = (string) $this->table('tax_identities')
            ->where('customer_id', $customerId)
            ->where('kind', $kind)
            ->value('id');

        if ($existing !== '') {
            // Only the value. updateOrInsert would have written the insert
            // branch's id and created_at on every edit: the identity a
            // document carries would change under it, the billing profile's
            // foreign key would break, and "when we recorded this" — which
            // the VIES decision reads — would reset to now.
            $this->table('tax_identities')->where('id', $existing)->update([
                'value' => $value,
                'country' => $country,
                // A new number has not been checked, whatever the old one was.
                'validated_at' => null,
                'updated_at' => $now,
            ]);

            $id = $existing;
        } else {
            $id = (string) Str::uuid();

            $this->table('tax_identities')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'kind' => $kind,
                'value' => $value,
                'country' => $country,
                // Never validated yet, which is not the same as invalid — the
                // tax decision has to tell those apart.
                'validated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->audit->record(
            action: 'customer.tax_identity_set',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            changes: ['kind' => $kind, 'country' => $country],
        );

        return $id;
    }

    private function setBillingProfileUnguarded(
        string $customerId,
        string $currency,
        ?string $billingAddressId = null,
        ?string $taxIdentityId = null,
        ?string $invoiceEmail = null,
    ): string {
        $this->find($customerId);

        $now = Date::now();

        $existing = (string) $this->table('customer_billing_profiles')
            ->where('customer_id', $customerId)
            ->value('id');

        if ($existing !== '') {
            $this->table('customer_billing_profiles')->where('id', $existing)->update([
                'currency' => $currency,
                'billing_address_id' => $billingAddressId,
                'tax_identity_id' => $taxIdentityId,
                'invoice_email' => $invoiceEmail,
                'updated_at' => $now,
            ]);

            $id = $existing;
        } else {
            $id = (string) Str::uuid();

            $this->table('customer_billing_profiles')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'currency' => $currency,
                'billing_address_id' => $billingAddressId,
                'tax_identity_id' => $taxIdentityId,
                'invoice_email' => $invoiceEmail,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->audit->record(
            action: 'customer.billing_profile_set',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            changes: ['currency' => $currency],
        );

        return $id;
    }

    public function billingCountry(string $customerId): ?string
    {
        $profile = $this->table('customer_billing_profiles')
            ->where('customer_id', $customerId)
            ->first();

        if ($profile === null || $profile->billing_address_id === null) {
            return null;
        }

        $country = $this->table('addresses')->where('id', $profile->billing_address_id)->value('country');

        return $country === null ? null : (string) $country;
    }

    public function billingAddress(string $customerId): ?BillingAddressRef
    {
        $profile = $this->table('customer_billing_profiles')
            ->where('customer_id', $customerId)
            ->first();

        if ($profile === null || $profile->billing_address_id === null) {
            return null;
        }

        $address = $this->table('addresses')->where('id', $profile->billing_address_id)->first();

        if ($address === null) {
            return null;
        }

        return new BillingAddressRef(
            country: (string) $address->country,
            postalCode: $address->postal_code === null ? null : (string) $address->postal_code,
            city: $address->city === null ? null : (string) $address->city,
            line1: $address->line1 === null ? null : (string) $address->line1,
            line2: $address->line2 === null ? null : (string) $address->line2,
        );
    }

    public function billingEmail(string $customerId): ?string
    {
        $invoiceEmail = $this->table('customer_billing_profiles')
            ->where('customer_id', $customerId)
            ->value('invoice_email');

        if (is_string($invoiceEmail) && $invoiceEmail !== '') {
            return $invoiceEmail;
        }

        $email = $this->table('customers')->where('id', $customerId)->value('email');

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function forget(string $customerId): void
    {
        $this->database->connection()->transaction(function () use ($customerId): void {
            $row = $this->table('customers')->where('id', $customerId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No customer {$customerId} in this tenant.");
            }

            if ($row->forgotten_at !== null) {
                return;
            }

            $now = Date::now();

            // The profile first: its foreign keys to the address and the tax
            // identity would null themselves on delete anyway, but the invoice
            // e-mail is its own column and would outlive everything else.
            $this->table('customer_billing_profiles')->where('customer_id', $customerId)->update([
                'invoice_email' => null,
                'billing_address_id' => null,
                'tax_identity_id' => null,
                'updated_at' => $now,
            ]);

            $addresses = $this->table('addresses')->where('customer_id', $customerId)->delete();
            $identities = $this->table('tax_identities')->where('customer_id', $customerId)->delete();

            $this->table('customers')->where('id', $customerId)->update([
                'name' => self::FORGOTTEN_NAME,
                'email' => null,
                'external_ref' => null,
                'forgotten_at' => $now,
                'updated_at' => $now,
            ]);

            // What was done, never what was there.
            $this->audit->record(
                action: 'customer.forgotten',
                resourceType: 'customer',
                resourceId: $customerId,
                actor: $this->actors->actor(),
                changes: ['addresses_deleted' => $addresses, 'tax_identities_deleted' => $identities],
            );

            // The search index drops the customer (M7.1); the id, nothing of what was there.
            $this->outbox->record(new OutboxEvent('customer.forgotten', ['customer_id' => $customerId]));
        });
    }

    public function isForgotten(string $customerId): bool
    {
        return $this->table('customers')->where('id', $customerId)->whereNotNull('forgotten_at')->exists();
    }

    public function billingTaxIdentity(string $customerId): ?TaxIdentityRef
    {
        $profile = $this->table('customer_billing_profiles')
            ->where('customer_id', $customerId)
            ->first();

        if ($profile === null || $profile->tax_identity_id === null) {
            return null;
        }

        $identity = $this->table('tax_identities')->where('id', $profile->tax_identity_id)->first();

        if ($identity === null) {
            return null;
        }

        return new TaxIdentityRef(
            kind: (string) $identity->kind,
            value: (string) $identity->value,
            country: (string) $identity->country,
            validatedAt: $identity->validated_at === null ? null : Carbon::parse((string) $identity->validated_at),
        );
    }

    /**
     * ADR 0003 "Előtag-védelem": a service client may only write an
     * `external_ref` under its OWN `customer_ref` prefix — otherwise one
     * family app could create a customer in another's name.
     *
     * Closed on both former gaps (Vemoa M3.4, owner-approved 2026-10-23):
     *
     * - a SERVICE CLIENT with no prefix pinned writes no reference at all.
     *   It used to write anything (backward compatibility); no such client
     *   ever authenticated in production — the development verifier refused
     *   everything there — so closing it costs nobody a working integration.
     * - a PERSON (`member`) may write a reference only under a prefix a live
     *   service client of this tenant holds: an admin may create a customer
     *   on behalf of an app, but not invent a namespace no app owns — a
     *   reference nobody will ever look up, or one a later client inherits.
     *
     * The system — a command, a seeder, a migration backfill — is trusted the
     * same way `Authorization::require()` trusts it. Any other actor type is
     * refused: a new kind of caller is decided here, not let through.
     */
    public function assertExternalRefAllowed(string $externalRef): void
    {
        $this->assertPrefixAllowed($externalRef);
    }

    private function assertPrefixAllowed(?string $externalRef): void
    {
        if ($externalRef === null) {
            return;
        }

        $actor = $this->actors->actor();

        // `ExternalRef::assertValid()` already guaranteed a colon is present.
        $given = substr($externalRef, 0, strpos($externalRef, ':') ?: 0);

        if ($actor->type === 'system') {
            return;
        }

        if ($actor->type === 'member') {
            if (! $this->serviceClients->prefixIsLive($given)) {
                throw ExternalRefPrefixMismatch::forMember();
            }

            return;
        }

        if ($actor->type === 'service_client' && $actor->id !== null) {
            $client = $this->serviceClients->find($actor->id);
            $prefix = $client->customerRefPrefix;

            // A read-only companion of the prefix's owner reads under it and
            // never writes (`PrefixRole::Reader`, 2026-12-26): whatever its
            // scopes say, it pins nothing under the prefix.
            if ($prefix === null || $given !== $prefix || $client->isPrefixReader()) {
                throw ExternalRefPrefixMismatch::forClient($actor->id);
            }

            return;
        }

        throw ExternalRefPrefixMismatch::forClient((string) $actor->id);
    }

    /**
     * Whether `$externalRef` — already known to exist, the exact value a
     * `findByExternalRef()` query just matched — is one the CURRENT caller
     * may be shown (SHOULD #5, wizard packet 1 review): the read-side mirror
     * of `assertPrefixAllowed()`, returning a bool instead of throwing,
     * since an unauthorised READ is hidden rather than refused.
     */
    private function externalRefVisibleToCaller(string $externalRef): bool
    {
        $scope = $this->callerScope();

        if ($scope === true) {
            return true;
        }

        return $scope !== false && str_starts_with($externalRef, $scope.':');
    }

    /**
     * What the CURRENT caller may see: `true` for the whole tenant (the
     * system; a person, whose admin screens are the tenant's own), the
     * prefix for a service client that has one, and `false` — nothing that
     * carries a reference — for a service client without one or any actor
     * type nobody decided about (Vemoa M3.4, 2026-10-23: the unpinned client
     * used to see everything).
     */
    private function callerScope(): string|bool
    {
        $actor = $this->actors->actor();

        if ($actor->type === 'system' || $actor->type === 'member') {
            return true;
        }

        if ($actor->type !== 'service_client' || $actor->id === null) {
            return false;
        }

        return $this->serviceClients->find($actor->id)->customerRefPrefix ?? false;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
