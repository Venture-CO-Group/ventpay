<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Outbox\OutboxAlarmRaised;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DatabaseOutbox implements Outbox
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Trace $trace,
    ) {}

    public function record(OutboxEvent $event): void
    {
        $this->insert($event, null);
    }

    public function recordOnce(OutboxEvent $event, string $dedupeKey): bool
    {
        try {
            // Nested, so the unique violation takes back only this insert. A
            // violation poisons the whole transaction in Postgres, and this
            // one shares its transaction with the state change it describes —
            // losing that would undo the very thing the event announces.
            $this->database->connection()->transaction(fn () => $this->insert($event, $dedupeKey));
        } catch (UniqueConstraintViolationException) {
            // Already announced. The index is what decides that, not a read
            // before the write: two workers finishing the same interrupted
            // settlement is exactly when this matters.
            return false;
        }

        return true;
    }

    private function insert(OutboxEvent $event, ?string $dedupeKey): void
    {
        // The producer's id when it gives one, a fresh one otherwise. Almost
        // every producer gives none; one that does has a reason the id must be
        // predictable — `VoidEvent` is the first: a ledger backfill has to be
        // able to name the event the relay posted, after the row is pruned.
        $id = $event->id ?? (string) Str::uuid();

        $this->database->connection()->table('outbox_events')->insert([
            'id' => $id,
            'dedupe_key' => $dedupeKey,
            'tenant_id' => $this->tenants->id(),
            'name' => $event->name,
            // Substitute rather than fail: this insert shares the transaction
            // with the state change, so a stray latin-1 byte from a provider
            // webhook would otherwise roll back the whole operation.
            'payload' => (string) json_encode($event->payload, JSON_INVALID_UTF8_SUBSTITUTE),
            'trace_id' => $this->trace->id(),
            'created_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);

        $this->alarm($event, $id);
    }

    /**
     * Some events are not news, they are a question somebody has to answer.
     *
     * Until an outbox consumer exists, a row in this table reaches nobody — so
     * the names on the alarm list also go to the log, where the alerting that
     * already exists can see them. Here and not at each raise: they are raised
     * from four methods across two packets, and the fifth one would forget.
     *
     * After the insert, and the reason is the insert itself: it is what
     * decides whether this is a *new* event. A repeat delivery reaches
     * recordOnce(), the unique index throws, and alarm() is never reached — so
     * the same fact does not raise the alarm twice. Called first, every
     * deduplicated repeat would alarm.
     *
     * The cost is that a transaction which then rolls back leaves a log line
     * about something that did not happen. That is the right way round to be
     * wrong: a spurious alarm is discarded by whoever reads it, and a missing
     * one is noticed by nobody.
     */
    private function alarm(OutboxEvent $event, string $id): void
    {
        /** @var list<string> $alarms */
        $alarms = Config::get('ventpay.outbox.alarms', []);

        if (! in_array($event->name, $alarms, true)) {
            return;
        }

        Log::error('An outbox alarm was raised.', [
            'event' => $event->name,
            // The row's own id, so an alarm leads straight to the event rather
            // than to a search through one trace.
            'outbox_event_id' => $id,
            'tenant_id' => $this->tenants->id(),
            'trace_id' => $this->trace->id(),
        ]);

        // And to whoever listens (the admin bell). The log line is the
        // contract that exists; this is an addition, so a listener that fails
        // must not undo the state change the event describes — each one
        // guards itself.
        Event::dispatch(new OutboxAlarmRaised($event->name, $id));
    }
}
