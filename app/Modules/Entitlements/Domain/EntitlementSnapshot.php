<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Domain;

use Illuminate\Support\Carbon;
use JsonSerializable;

/**
 * What the consuming app is told, and what it caches (specifikáció 15.3).
 *
 * The etag is part of the answer rather than a header the transport adds,
 * because it is also how a CHANGE is recognised: two snapshots with the same
 * etag are the same entitlement, and publishing a change event for them would
 * be noise that teaches consumers to ignore the signal.
 */
final readonly class EntitlementSnapshot implements JsonSerializable
{
    /**
     * @param  array<string, int|null>  $features
     */
    public function __construct(
        public string $customerId,
        public ?string $plan,
        public string $status,
        public EntitlementAccess $access,
        public array $features,
        public ?Carbon $validUntil,
        public string $etag,
        /**
         * The plan's id (uuid), additive — never serialised on the wire
         * (B1, wizard packet 1 review): `/v1` promises a plan KEY, and this
         * is what `EntitlementController` checks the caller's
         * `plan_allow_list` (which holds ids) against, without a second
         * catalogue lookup.
         */
        public ?string $planId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'plan' => $this->plan,
            'status' => $this->status,
            'features' => (object) $this->features,
            'access' => $this->access->value,
            'valid_until' => $this->validUntil?->toIso8601String(),
            'etag' => $this->etag,
        ];
    }
}
