<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerRef;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DatabaseCustomers implements Customers
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function create(string $name, ?string $email = null, ?string $externalRef = null): CustomerRef
    {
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

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
