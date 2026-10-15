<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use Illuminate\Support\Carbon;

final readonly class InvoicerAccountView
{
    public function __construct(
        public string $id,
        public string $provider,
        public string $displayName,
        /** At most one per tenant per world — the `invoicer_accounts_one_active_per_world` index says so. */
        public bool $active,
        /** The world this account belongs to (ADR 0004 §11). */
        public bool $livemode = false,
        /** The last time the provider answered a connection test. */
        public ?Carbon $verifiedAt = null,
        /** The last connection test, whatever came of it, and its `ConnectionOutcome` code (UI v2 U8). */
        public ?Carbon $lastCheckedAt = null,
        public ?string $lastCheckOutcome = null,
    ) {}
}
