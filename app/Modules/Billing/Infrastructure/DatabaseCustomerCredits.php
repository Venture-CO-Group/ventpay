<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\CustomerCredits;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * HUMAN-QUEUE #93 (b) — see the contract.
 */
final readonly class DatabaseCustomerCredits implements CustomerCredits
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Currencies $currencies,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function open(string $customerId, Money $amount, string $sourceRefundId): void
    {
        if (! $amount->isPositive()) {
            return;
        }

        $now = Date::now();
        $id = (string) Str::uuid();

        $inserted = $this->table()->insertOrIgnore([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'customer_id' => $customerId,
            'currency' => $amount->currency->code,
            'amount_minor' => $amount->amountMinor,
            'remaining_minor' => $amount->amountMinor,
            'source_refund_id' => $sourceRefundId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted > 0) {
            $this->audit->record(
                action: 'customer_credit.opened',
                resourceType: 'customer',
                resourceId: $customerId,
                actor: $this->actors->actor(),
                changes: ['credit_id' => $id, 'amount_minor' => $amount->amountMinor, 'currency' => $amount->currency->code, 'refund_id' => $sourceRefundId],
            );
        }
    }

    public function available(string $customerId, string $currency): Money
    {
        return Money::of(
            (int) $this->table()->where('customer_id', $customerId)->where('currency', $currency)->sum('remaining_minor'),
            $this->currencies->get($currency),
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('customer_credits');
    }
}
