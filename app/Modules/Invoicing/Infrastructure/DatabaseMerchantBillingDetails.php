<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The guest's invoice details per merchant — PERSONAL DATA: written and read
 * here, audited as a fact (which merchant and guest), never as content.
 */
final readonly class DatabaseMerchantBillingDetails implements MerchantBillingDetails
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function remember(string $merchantId, string $customerId, MerchantBuyer $buyer): void
    {
        $this->database->connection()->transaction(function () use ($merchantId, $customerId, $buyer): void {
            $now = Date::now();
            $columns = [
                'name' => $buyer->name, 'country' => strtoupper($buyer->country), 'postal_code' => $buyer->postalCode,
                'city' => $buyer->city, 'street' => $buyer->street, 'tax_number' => $buyer->taxNumber,
                'eu_vat_number' => $buyer->euVatNumber, 'email' => $buyer->email, 'updated_at' => $now,
            ];

            $this->table()->upsert(
                [$columns + [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'merchant_id' => $merchantId,
                    'customer_id' => $customerId,
                    'created_at' => $now,
                ]],
                ['tenant_id', 'livemode', 'merchant_id', 'customer_id'],
                array_keys($columns),
            );

            // The fact, never the content.
            $this->audit->record(
                action: 'merchant_fiscal_buyer.remembered',
                resourceType: 'merchant',
                resourceId: $merchantId,
                actor: $this->actors->actor(),
                changes: ['customer_id' => $customerId],
            );
        });
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('merchant_fiscal_buyers');
    }

    public function unfinishedDocumentsFor(string $customerId): int
    {
        return $this->database->connection()->table('merchant_fiscal_documents')
            ->where('customer_id', $customerId)->whereIn('state', ['pending', 'failed'])->count();
    }

    public function forget(string $customerId): void
    {
        $this->database->connection()->transaction(function () use ($customerId): void {
            $deleted = $this->table()->where('customer_id', $customerId)->delete();

            if ($deleted > 0) {
                // The fact, never the content.
                $this->audit->record(
                    action: 'merchant_fiscal_buyer.forgotten',
                    resourceType: 'customer',
                    resourceId: $customerId,
                    actor: $this->actors->actor(),
                    changes: ['rows_deleted' => $deleted],
                );
            }
        });
    }
}
