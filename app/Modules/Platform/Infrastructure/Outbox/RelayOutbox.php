<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Publishes what the outbox holds, in recorded order, once per event.
 *
 * Three properties this has to keep, and each of them is a mechanism rather
 * than an intention:
 *
 * - Once per event. Each row is claimed with a conditional UPDATE before it is
 *   dispatched, so two relays running at the same time cannot both take it.
 * - Nothing is lost. A listener that throws leaves the row unpublished with the
 *   attempt counted and the next attempt scheduled, and after the schedule runs
 *   out the row is dead-lettered for an operator rather than retried forever.
 * - One bad event stops nothing else. Every failure path is contained, because
 *   an exception escaping this loop would stop delivery for every tenant —
 *   silently, on a schedule.
 *
 * Each event is dispatched inside its own tenant: a relay runs across tenants,
 * and a listener must never read the previous one's data.
 */
final class RelayOutbox
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Dispatcher $events,
        private readonly TenantContext $tenants,
        private readonly OperatorAlerts $alerts,
    ) {}

    public function handle(?int $batch = null): int
    {
        $batch ??= (int) Config::get('ventpay.outbox.batch');
        $published = 0;

        // Tenant by tenant, because row level security means this process sees
        // one tenant's rows at a time — and that is the right answer. A relay
        // that could read every tenant at once would be a relay with
        // BYPASSRLS, which is the boundary gone.
        //
        // And world by world (ADR 0004): both, always. An event is the record
        // of something that already happened; switching live payments off
        // must not strand the live events written before it.
        foreach ($this->tenantIds() as $tenantId) {
            foreach (Mode::cases() as $mode) {
                try {
                    $published += $this->tenants->runFor(
                        $tenantId,
                        fn (): int => $this->drain($batch, $mode),
                        $mode,
                    );
                } catch (Throwable $e) {
                    // One tenant's trouble is not every tenant's outage.
                    Log::error('The outbox relay failed for a tenant.', [
                        'tenant_id' => $tenantId,
                        'mode' => $mode->value,
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        return $published;
    }

    /**
     * @return list<string>
     */
    private function tenantIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->connection()
            ->table('tenants')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return $ids;
    }

    private function drain(int $batch, Mode $mode): int
    {
        $published = 0;

        foreach ($this->due($batch) as $row) {
            $id = (string) $row->id;

            // Claim before dispatching: the conditional UPDATE is what makes
            // "once per event" true when two relays overlap.
            if (! $this->claim($id)) {
                continue;
            }

            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload, true) ?: [];

            try {
                $this->events->dispatch(new OutboxEvent(
                    name: (string) $row->name,
                    payload: $payload,
                    id: $id,
                    tenantId: (string) $row->tenant_id,
                    // The row's own moment, not this one. A relay catching up
                    // after an outage publishes Friday's events on Monday, and
                    // a consumer that dates anything by "now" would use the
                    // wrong day — for the ledger, the wrong exchange rate.
                    occurredAt: (string) $row->created_at,
                    mode: $mode,
                ));

                $published++;
            } catch (Throwable $e) {
                $this->scheduleRetry($id, (string) $row->name, (int) $row->attempts, $e);
            }
        }

        return $published;
    }

    /**
     * @return Collection<int, stdClass>
     */
    private function due(int $batch): Collection
    {
        return $this->table()
            ->whereNull('published_at')
            ->whereNull('dead_lettered_at')
            ->where(function (Builder $query): void {
                $query->whereNull('available_at')->orWhere('available_at', '<=', Date::now());
            })
            ->orderBy('sequence')
            ->limit($batch)
            ->get();
    }

    /**
     * Marking published up front, then reverting on failure, is what lets two
     * relays share a queue: whoever wins the UPDATE owns the event.
     */
    private function claim(string $id): bool
    {
        return $this->table()
            ->where('id', $id)
            ->whereNull('published_at')
            ->update(['published_at' => Date::now(), 'updated_at' => Date::now()]) === 1;
    }

    private function scheduleRetry(string $id, string $name, int $attempts, Throwable $e): void
    {
        try {
            /** @var list<int> $schedule */
            $schedule = Config::get('ventpay.outbox.retry_minutes');

            $attempt = $attempts + 1;
            $delay = $schedule[$attempts] ?? null;

            $this->table()->where('id', $id)->update([
                'published_at' => null,
                'attempts' => $attempt,
                'available_at' => $delay === null ? null : Date::now()->addMinutes($delay),
                // The class and the code, never the message: a QueryException
                // message carries the whole statement with its bindings, and
                // this row lives in a tenant's table.
                'last_error_type' => $e::class,
                'last_error_code' => (string) $e->getCode(),
                // Out of attempts: an operator replays it from the admin, and
                // nothing retries it every minute for a month.
                'dead_lettered_at' => $delay === null ? Date::now() : null,
                'updated_at' => Date::now(),
            ]);

            Log::warning('An outbox event could not be delivered.', [
                'outbox_event_id' => $id,
                'attempt' => $attempt,
                'exception' => $e::class,
                'dead_lettered' => $delay === null,
            ]);

            // Out of attempts: a person is told (HUMAN-QUEUE #94 c) — the
            // event's name and row, nothing of its payload. The way back is
            // `ventpay:replay-outbox`. The alerts never throw.
            if ($delay === null) {
                $this->alerts->raise(new OperatorAlert(
                    OperatorAlert::OUTBOX_DEAD_LETTER,
                    $name,
                    $id,
                    $this->tenants->has() ? $this->tenants->id() : null,
                    $this->tenants->has() ? $this->tenants->mode()->value : null,
                ));
            }
        } catch (Throwable $failure) {
            // If recording the failure fails too, the loop still has to finish:
            // an exception escaping here used to stop delivery for every tenant.
            Log::error('The outbox relay could not record a delivery failure.', [
                'outbox_event_id' => $id,
                'exception' => $failure::class,
            ]);
        }
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('outbox_events');
    }
}
