<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use Illuminate\Support\Carbon;

/**
 * A merchant as `/v1` may show it (ADR 0012 1.): the consuming app's
 * reference, its display name, and the last state read back from the
 * provider. No provider name, no provider account id — those stay in
 * `merchant_gateway_accounts` (7th prohibition) — and no KYC data, which
 * ventPay passes on and does not keep.
 */
final readonly class Merchant
{
    /**
     * @param  list<RequirementCode>  $currentlyDue
     * @param  list<RequirementCode>  $pastDue
     * @param  list<RequirementCode>  $eventuallyDue
     * @param  list<RequirementCode>  $pendingVerification
     */
    public function __construct(
        public string $id,
        public string $externalRef,
        public string $displayName,
        public MerchantStatus $status,
        public bool $chargesEnabled,
        public bool $payoutsEnabled,
        public array $currentlyDue,
        public array $pastDue,
        public array $eventuallyDue,
        public array $pendingVerification,
        public ?DisabledReason $disabledReason,
        public ?Carbon $currentDeadline,
        public string $country,
        public string $currency,
        public Carbon $createdAt,
        public Carbon $updatedAt,
    ) {}
}
