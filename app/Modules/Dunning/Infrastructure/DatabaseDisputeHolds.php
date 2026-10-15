<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Infrastructure;

use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * HUMAN-QUEUE #105, owner decision 2026-10-15 — see the contract.
 */
final readonly class DatabaseDisputeHolds implements DisputeHolds
{
    public function __construct(
        private DatabaseManager $database,
        private Subscriptions $subscriptions,
        private Authorization $authorization,
        private Reasons $reasons,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Tenants $tenantRecords,
    ) {}

    public function hold(string $subscriptionId, string $disputeId, ?string $billingDocumentId): void
    {
        $now = Date::now();

        $this->table()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'subscription_id' => $subscriptionId,
            'dispute_id' => $disputeId,
            'billing_document_id' => $billingDocumentId,
            'held_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function restore(string $subscriptionId, string $reason): void
    {
        $this->authorization->require('finance', 'subscription.restore_after_lost_dispute');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Restoring a subscription after a lost dispute needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($subscriptionId, $reason): void {
            $holds = $this->table()
                ->where('subscription_id', $subscriptionId)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->get(['id', 'dispute_id']);

            if ($holds->isEmpty()) {
                throw new InvalidArgumentException("Subscription {$subscriptionId} is not held by a lost dispute.");
            }

            // The move first: if the subscription cannot go back to active
            // (it was cancelled meanwhile), nothing is recorded as restored.
            $this->subscriptions->transition($subscriptionId, SubscriptionState::Active, 'dispute_lost_restored');

            $reasonRef = $this->reasons->store('subscription', $subscriptionId, 'subscription.restored_after_lost_dispute', $reason);
            $now = Date::now();

            $this->table()->whereIn('id', $holds->pluck('id')->all())->update([
                'ended_at' => $now, 'end_reason' => 'restored', 'end_reason_ref' => $reasonRef, 'updated_at' => $now,
            ]);

            // The reference only, as every reason in the trail (#95 c, #108).
            $this->audit->record(
                action: 'subscription.restored_after_lost_dispute',
                resourceType: 'subscription',
                resourceId: $subscriptionId,
                actor: $this->actors->actor(),
                changes: ['disputes' => $holds->pluck('dispute_id')->all(), 'reason_ref' => $reasonRef],
            );
        });
    }

    public function isHeld(string $subscriptionId): bool
    {
        return $this->table()->where('subscription_id', $subscriptionId)->whereNull('ended_at')->exists();
    }

    public function heldSubscriptionsForDocument(string $billingDocumentId): array
    {
        return $this->table()
            ->where('billing_document_id', $billingDocumentId)
            ->whereNull('ended_at')
            ->distinct()
            ->orderBy('subscription_id')
            ->pluck('subscription_id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }

    public function expire(Carbon $now): int
    {
        $open = $this->table()->whereNull('ended_at')->orderBy('held_at')->orderBy('id')->get(['id', 'subscription_id', 'dispute_id', 'held_at']);

        if ($open->isEmpty()) {
            // The ordinary pass: one query, nothing else asked.
            return 0;
        }

        $cancelAfter = (int) Config::get('ventpay.dunning.cancel_after_days', 30);
        $zone = $this->tenantRecords->timezone();
        $today = $now->copy()->setTimezone($zone)->startOfDay();
        $cancelled = 0;

        foreach ($open as $row) {
            $days = Carbon::parse((string) $row->held_at)->setTimezone($zone)->startOfDay()->diffInDays($today);

            try {
                // Under the hold's lock and the subscription's, and decided
                // again there (A14 security review): `restore()` takes the same
                // hold row first, so a restore committing between the read
                // above and this step is seen here — an active subscription a
                // person just restored must not be cancelled on a stale read.
                $outcome = $this->database->connection()->transaction(function () use ($row, $days, $cancelAfter): ?string {
                    $held = $this->table()->where('id', $row->id)->whereNull('ended_at')->lockForUpdate()->exists();

                    if (! $held) {
                        return null;
                    }

                    $subscriptionId = (string) $row->subscription_id;

                    if ($this->subscriptions->lockAndFind($subscriptionId)->state !== SubscriptionState::Unpaid) {
                        // Moved on by something else — paid back through the
                        // ordinary path, cancelled by the customer. Nothing
                        // for this clock to do any more.
                        $this->end((string) $row->id, 'moved_on');

                        return 'moved_on';
                    }

                    if ($days < $cancelAfter) {
                        return null;
                    }

                    $this->subscriptions->transition($subscriptionId, SubscriptionState::Canceled, 'dispute_lost_expired:'.$row->dispute_id);
                    $this->end((string) $row->id, 'canceled');

                    return 'canceled';
                });

                if ($outcome === 'canceled') {
                    $cancelled++;
                }
            } catch (Throwable $e) {
                // One subscription's trouble is not every subscription's.
                Log::error('A lost-dispute hold could not be expired.', [
                    'hold_id' => (string) $row->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $cancelled;
    }

    private function end(string $id, string $reason): void
    {
        $now = Date::now();

        $this->table()->where('id', $id)->whereNull('ended_at')->update([
            'ended_at' => $now, 'end_reason' => $reason, 'updated_at' => $now,
        ]);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('dunning_dispute_holds');
    }
}
