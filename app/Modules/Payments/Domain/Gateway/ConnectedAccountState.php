<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\Merchant\DisabledReason;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use Illuminate\Support\Carbon;

/**
 * A merchant account as the provider reports it on read-back, already in
 * ventPay's words: requirement codes and the disabled reason are mapped by
 * the adapter (ADR 0012 3.4). The provider's own reference stays inside
 * Payments — `/v1` never shows it.
 */
final readonly class ConnectedAccountState
{
    /**
     * @param  list<RequirementCode>  $currentlyDue
     * @param  list<RequirementCode>  $pastDue
     * @param  list<RequirementCode>  $eventuallyDue
     * @param  list<RequirementCode>  $pendingVerification
     */
    public function __construct(
        public string $reference,
        public bool $chargesEnabled,
        public bool $payoutsEnabled,
        /** The merchant has opened onboarding at least once. */
        public bool $started,
        /** The merchant handed in what onboarding asked for. */
        public bool $submitted,
        public bool $rejected,
        public bool $disconnected,
        public array $currentlyDue,
        public array $pastDue,
        public array $eventuallyDue,
        public array $pendingVerification,
        public ?DisabledReason $disabledReason,
        public ?Carbon $currentDeadline,
    ) {}
}
