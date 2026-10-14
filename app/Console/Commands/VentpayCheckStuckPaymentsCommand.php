<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Payments left in `requires_confirmation` (HUMAN-QUEUE #86).
 *
 * A charge is claimed — moved into `requires_confirmation` — before the
 * provider is asked. A worker that dies in between leaves it there, and
 * dunning reads that state as "somebody is confirming it right now" (as it
 * should: that is exactly what a live confirmation looks like), so nothing
 * ever moves it again. Past a threshold that is no longer a confirmation in
 * progress: it is raised, once per payment, as an alarm.
 *
 * Only the alarm. What a person does about it — ask the provider under the
 * claim's own key, or give the claim back — moves money, and waits for its
 * own decision (BACKLOG).
 */
final class VentpayCheckStuckPaymentsCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:check-stuck-payments
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: both worlds)}';

    protected $description = 'Raise an alarm for payments stuck in requires_confirmation past the threshold.';

    public function handle(TenantDirectory $tenants, TenantContext $context, Outbox $outbox): int
    {
        $only = $this->option('tenant');
        $minutes = max(1, (int) Config::get('ventpay.payments.stuck_confirmation_minutes', 30));
        $cutoff = Carbon::now()->subMinutes($minutes);
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            // Both worlds, whatever the switch says: a payment stuck before
            // live payments were switched off is still stuck.
            foreach ($this->modesToDrain() as $mode) {
                try {
                    $raised = $context->runFor($tenant->id, function () use ($cutoff, $outbox, $minutes): int {
                        $raised = 0;
                        $stuck = DB::table('payments')
                            ->where('state', 'requires_confirmation')
                            ->where('updated_at', '<', $cutoff)
                            ->orderBy('updated_at')
                            ->get(['id', 'billing_document_id', 'updated_at']);

                        foreach ($stuck as $payment) {
                            // Once per claim: the claim's own moment is part
                            // of the key, so a payment stuck again later — a
                            // new claim — raises again.
                            $new = $outbox->recordOnce(new OutboxEvent('payment.stuck_unconfirmed', [
                                'payment_id' => (string) $payment->id,
                                'billing_document_id' => (string) $payment->billing_document_id,
                                'claimed_at' => Carbon::parse((string) $payment->updated_at)->toIso8601String(),
                                'threshold_minutes' => $minutes,
                            ]), 'stuck_unconfirmed:'.$payment->id.':'.Carbon::parse((string) $payment->updated_at)->getTimestamp());

                            $raised += $new ? 1 : 0;
                        }

                        return $raised;
                    }, $mode);

                    if ($raised > 0) {
                        $this->warn($this->inMode($tenant->slug, $mode).": {$raised} payment(s) stuck in requires_confirmation for over {$minutes} minutes.");
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $this->error($this->inMode($tenant->slug, $mode).': the check failed ('.$e::class.').');
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
