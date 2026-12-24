<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The data check of HUMAN-QUEUE #172 (v1.34.1).
 *
 * Before v1.34.1 `/change` accepted any quantity onto a flat price, and a
 * flat phase with N seats is billed N times the flat fee — by the billing
 * run's subscription line and by the proration alike. Every writer refuses it
 * now, but rows written before that still say what they said, and keep the
 * billing they have until the owner decides. This lists them: every
 * subscription with a live phase, or a pending schedule, that carries a
 * quantity above one on a flat or metered price — read against the price the
 * subscription is billed in (currency, interval, interval count).
 *
 * Read-only, and ids and counts only: no customer, no name, no amount. What to
 * do with a row found (a credit, a corrected quantity) is an owner decision.
 */
final class VentpayListSeatQuantityMismatchesCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:list-seat-quantity-mismatches
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: both worlds)}';

    protected $description = 'List subscriptions carrying a quantity above one on a flat or metered price (HUMAN-QUEUE #172). Read-only.';

    private const SEATLESS = ['flat', 'metered'];

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $rows = [];
        $subscriptions = [];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->modesToDrain() as $mode) {
                try {
                    $found = $context->runFor($tenant->id, fn () => $this->phases()->get()->concat($this->schedules()->get()), $mode);
                } catch (Throwable $e) {
                    // One tenant's trouble does not hide every other's list.
                    $this->error($this->inMode($tenant->slug, $mode).': could not be read ('.$e::class.').');

                    continue;
                }

                foreach ($found as $row) {
                    $rows[] = [
                        $this->inMode($tenant->slug, $mode),
                        (string) $row->subscription_id,
                        (string) $row->source,
                        (string) $row->record_id,
                        (string) $row->plan_version_id,
                        (string) $row->model,
                        (string) (int) $row->quantity,
                    ];
                    $subscriptions[$tenant->id.'/'.$row->subscription_id] = true;
                }
            }
        }

        if ($rows === []) {
            $this->info('No subscription carries a quantity above one on a flat or metered price.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'subscription', 'source', 'record', 'plan_version', 'pricing_model', 'quantity'], $rows);
        $this->warn(sprintf(
            '%d subscription(s), %d row(s): a quantity above one on a flat or metered price (HUMAN-QUEUE #172).',
            count($subscriptions),
            count($rows),
        ));

        return self::SUCCESS;
    }

    /** The live phase of each subscription. */
    private function phases(): Builder
    {
        return $this->onSeatlessPrice(DB::table('subscription_phases as r'))
            ->whereNull('r.ended_at')
            ->select(['r.subscription_id', DB::raw("'phase' as source"), 'r.id as record_id', 'r.plan_version_id', 'p.model', 'r.quantity']);
    }

    /** A change still waiting for its boundary would open such a phase. */
    private function schedules(): Builder
    {
        return $this->onSeatlessPrice(DB::table('subscription_schedules as r'))
            ->whereNull('r.applied_at')
            ->whereNull('r.revoked_at')
            ->select(['r.subscription_id', DB::raw("'schedule' as source"), 'r.id as record_id', 'r.plan_version_id', 'p.model', 'r.quantity']);
    }

    private function onSeatlessPrice(Builder $query): Builder
    {
        return $query
            ->join('subscriptions as s', 's.id', '=', 'r.subscription_id')
            ->join('prices as p', function ($join): void {
                $join->on('p.plan_version_id', '=', 'r.plan_version_id')
                    ->on('p.currency', '=', 's.currency')
                    ->on('p.billing_interval', '=', 's.billing_interval')
                    ->on('p.interval_count', '=', 's.interval_count');
            })
            ->whereIn('p.model', self::SEATLESS)
            ->where('r.quantity', '>', 1)
            ->orderBy('r.subscription_id');
    }
}
