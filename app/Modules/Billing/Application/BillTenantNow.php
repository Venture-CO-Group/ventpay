<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;

/**
 * One billing pass for one tenant, now rather than at the next hour
 * (HUMAN-QUEUE #119 (a)): a subscription activated by a checkout is billed
 * for its first period in advance straight away.
 *
 * At most one WAITING per tenant: fifty checkouts in a launch hour queue one
 * pass, not fifty — a pass bills every subscription that is due, so the one
 * waiting covers every activation before it starts. Unique until processing,
 * not until done, so an activation during a running pass still gets a pass
 * after it. Two passes at once are safe by construction (the run is keyed by
 * the hour, documents and payments by unique indexes); this is about not
 * doing the same work fifty times.
 */
final class BillTenantNow implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Long enough for a queue backlog, short enough not to wedge a tenant. */
    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $tenantId,
        // The world the checkout happened in (ADR 0004).
        public readonly Mode $mode,
    ) {}

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->mode->value;
    }

    public function handle(): void
    {
        Artisan::call('ventpay:bill', ['--tenant' => $this->tenantId, '--mode' => $this->mode->value]);
    }
}
