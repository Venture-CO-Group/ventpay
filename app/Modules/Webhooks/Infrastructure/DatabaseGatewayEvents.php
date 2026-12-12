<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\GatewayEventLine;
use App\Modules\Webhooks\Domain\GatewayEventPage;
use App\Modules\Webhooks\Domain\KeysetCursor;
use App\Modules\Webhooks\Domain\PayloadRedaction;
use App\Modules\Webhooks\Domain\StoredEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The two tables of specifikáció 12.5, written in the order the rule states.
 *
 * Neither is tenant-scoped and neither is reached through a tenant session —
 * see the migration for why. Every method here is therefore explicit about
 * which rows it touches; there is no policy behind it to catch a missing
 * where-clause.
 */
final readonly class DatabaseGatewayEvents implements GatewayEvents
{
    private const SCAN_CHUNK = 200;

    private const SCAN_CHUNKS = 10;

    /** On any event's screen: what describes the payer (a charge carries these). */
    private const PERSONAL_ANYWHERE = ['billing_details', 'shipping', 'receipt_email', 'phone', 'email', 'address'];

    /** On a customer event's screen: the person themselves, free text and metadata included. */
    private const PERSONAL_ON_CUSTOMER = [...self::PERSONAL_ANYWHERE, 'name', 'description', 'metadata'];

    public function __construct(
        private DatabaseManager $database,
        private GatewayObjectOwners $owners,
    ) {}

    public function record(string $provider, GatewayEvent $event, string $payload, bool $livemode): ?StoredEvent
    {
        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            // The raw row and its work state in one transaction: an event
            // stored with nothing to process it is an event that silently
            // never happens.
            //
            // Through a transaction so the unique violation rolls back to a
            // savepoint instead of poisoning whatever transaction we are
            // inside — in Postgres a failed statement aborts the whole one,
            // and the read that follows would fail with "current transaction
            // is aborted" rather than answer.
            $this->database->connection()->transaction(function () use ($id, $provider, $event, $payload, $now, $livemode): void {
                $this->events()->insert([
                    'id' => $id,
                    'provider' => $provider,
                    'external_event_id' => $event->id,
                    'type' => $event->type,
                    'payload' => PayloadRedaction::apply($payload),
                    'payload_digest' => PayloadRedaction::digest($payload),
                    // Empty normalised to null: the column means "we know
                    // what this is about", and '' is not a reference — it
                    // would only ever match other events that name nothing.
                    'object_reference' => $event->objectReference === '' ? null : $event->objectReference,
                    'related_reference' => $event->relatedReference === '' ? null : $event->relatedReference,
                    'provider_created_at' => $event->occurredAt,
                    'livemode' => $livemode,
                    'received_at' => $now,
                    'created_at' => $now,
                ]);

                $this->work()->insert([
                    'gateway_event_id' => $id,
                    'state' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The provider has sent this event before. That is not an error —
            // Stripe retries until it gets a 200, and a retry that arrives
            // while the first one is still being processed is the ordinary
            // case, not the exotic one.
            return null;
        }

        return $this->find($id);
    }

    public function find(string $id): ?StoredEvent
    {
        /** @var object{
         *     id: string, provider: string, external_event_id: string, type: string,
         *     payload: string, object_reference: ?string, related_reference: ?string, provider_created_at: ?string,
         *     state: string, attempts: int|string, object_version_at: ?string
         * }|null $row */
        $row = $this->events()
            ->join('gateway_event_processing', 'gateway_event_processing.gateway_event_id', '=', 'gateway_events.id')
            ->where('gateway_events.id', $id)
            ->select([
                'gateway_events.id',
                'gateway_events.provider',
                'gateway_events.external_event_id',
                'gateway_events.type',
                'gateway_events.payload',
                'gateway_events.object_reference',
                'gateway_events.related_reference',
                'gateway_events.provider_created_at',
                'gateway_events.livemode',
                'gateway_event_processing.state',
                'gateway_event_processing.attempts',
                'gateway_event_processing.object_version_at',
            ])
            ->first();

        if ($row === null) {
            return null;
        }

        return new StoredEvent(
            id: $row->id,
            provider: $row->provider,
            externalEventId: $row->external_event_id,
            type: $row->type,
            payload: $row->payload,
            objectReference: $row->object_reference,
            relatedReference: $row->related_reference,
            providerCreatedAt: $row->provider_created_at,
            state: $row->state,
            attempts: (int) $row->attempts,
            objectVersionAt: $row->object_version_at,
            livemode: (bool) $row->livemode,
        );
    }

    public function newerProcessedExists(
        string $id,
        string $provider,
        string $objectReference,
        ?string $providerCreatedAt
    ): bool {
        if ($providerCreatedAt === null) {
            // No moment to compare against. Treating that as "superseded"
            // would drop the event; treating it as "go ahead" makes the
            // query-back decide, which is the safer of the two — it reads the
            // provider's current state either way.
            return false;
        }

        return $this->events()
            ->join('gateway_event_processing', 'gateway_event_processing.gateway_event_id', '=', 'gateway_events.id')
            ->where('gateway_events.provider', $provider)
            ->where('gateway_events.object_reference', $objectReference)
            // Not this one. A replay of an event that already ran would
            // otherwise find its own row and decline to do anything.
            ->where('gateway_events.id', '<>', $id)
            ->where('gateway_event_processing.state', 'processed')
            // Strictly newer. The provider's clock has one-second resolution,
            // and two events about the same object inside one second are
            // ordinary — a `processing` and a `succeeded` on an instant
            // payment share a timestamp. With `>=` the second one was declared
            // superseded, the query-back never went out, and the payment sat
            // in `processing` with the invoice open until something else
            // happened to look. Asking again costs one GET and the answer is
            // the same either way; not asking loses the settlement.
            ->where('gateway_event_processing.object_version_at', '>', $providerCreatedAt)
            ->exists();
    }

    public function markProcessed(string $id, ?string $tenantId, ?string $objectVersionAt): void
    {
        $now = Date::now();

        $this->work()->where('gateway_event_id', $id)->update([
            'state' => 'processed',
            'resolved_tenant_id' => $tenantId,
            'object_version_at' => $objectVersionAt,
            'processed_at' => $now,
            // Cleared, because a retry that succeeds must not leave the last
            // failure standing as if it were the outcome.
            'failed_at' => null,
            'last_error' => null,
            'updated_at' => $now,
        ]);
    }

    public function markIgnored(string $id): void
    {
        $now = Date::now();

        $this->work()->where('gateway_event_id', $id)->update([
            'state' => 'ignored',
            'processed_at' => $now,
            'failed_at' => null,
            'last_error' => null,
            'updated_at' => $now,
        ]);
    }

    public function markFailed(string $id, string $error): void
    {
        $now = Date::now();

        $this->work()->where('gateway_event_id', $id)->update([
            'state' => 'failed',
            'failed_at' => $now,
            // Truncated to the column, because an exception message is not a
            // bounded thing and a 500 here would lose the record of the 500
            // that got us here.
            'last_error' => Str::limit($error, 480),
            'attempts' => $this->database->connection()->raw('attempts + 1'),
            'updated_at' => $now,
        ]);
    }

    public function reopen(?string $id = null): array
    {
        $query = $this->work()->where('state', 'failed');

        if ($id !== null) {
            $query->where('gateway_event_id', $id);
        }

        /** @var list<string> $ids */
        $ids = $query->pluck('gateway_event_id')->all();

        if ($ids === []) {
            return [];
        }

        $this->work()->whereIn('gateway_event_id', $ids)->update([
            'state' => 'pending',
            'processed_at' => null,
            'failed_at' => null,
            // `last_error` and `attempts` stay. The reason it fell out is
            // what a second look starts from, and a replay that fails the same
            // way should read as the second time, not the first.
            'updated_at' => Date::now(),
        ]);

        return $ids;
    }

    public function heldLive(): array
    {
        /** @var list<string> $ids */
        $ids = $this->events()
            ->join('gateway_event_processing', 'gateway_event_processing.gateway_event_id', '=', 'gateway_events.id')
            ->where('gateway_events.livemode', true)
            ->where('gateway_event_processing.state', 'pending')
            // HELD, not merely pending (A14 reviews): never tried, and older
            // than any ordinary queue wait — one queued the normal way or
            // waiting out a retry's backoff is not this command's to send again.
            ->where('gateway_event_processing.attempts', 0)
            ->where('gateway_events.created_at', '<', Date::now()->subHour())
            // A Connect event waits for CONNECT_LIVE as well; while it is off,
            // requeueing it every hour would only return it to pending.
            ->when(
                Config::get('ventpay.live.connect') !== true,
                fn ($query) => $query->where('gateway_events.provider', 'not like', '%-connect'),
            )
            ->orderBy('gateway_events.created_at')
            ->pluck('gateway_events.id')
            ->all();

        return $ids;
    }

    public function pageForTenant(string $tenantId, bool $livemode, ?string $state = null, ?string $cursor = null, int $limit = 25): GatewayEventPage
    {
        $limit = max(1, min($limit, 100));
        $position = KeysetCursor::decode($cursor);

        /** @var list<array{line: GatewayEventLine, at: string, id: string}> $kept */
        $kept = [];
        $lastScanned = null;
        $exhausted = false;

        // The table has no tenant column, so ownership is decided per chunk
        // against the object-owner register and the scan is bounded: a tenant
        // with few events among many others gets a short page and a cursor,
        // never an unbounded query.
        for ($chunk = 0; $chunk < self::SCAN_CHUNKS && count($kept) <= $limit; $chunk++) {
            $query = $this->events()
                ->join('gateway_event_processing', 'gateway_event_processing.gateway_event_id', '=', 'gateway_events.id')
                ->where('gateway_events.livemode', $livemode)
                ->select([
                    'gateway_events.id', 'gateway_events.provider', 'gateway_events.type', 'gateway_events.payload',
                    'gateway_events.object_reference', 'gateway_events.related_reference',
                    'gateway_events.livemode', 'gateway_events.received_at', 'gateway_events.created_at',
                    'gateway_event_processing.state', 'gateway_event_processing.attempts',
                    'gateway_event_processing.resolved_tenant_id',
                ])
                ->orderByDesc('gateway_events.received_at')
                ->orderByDesc('gateway_events.id')
                ->limit(self::SCAN_CHUNK);

            $this->narrow($query, $state);

            if ($position !== null) {
                $query->whereRaw('(gateway_events.received_at, gateway_events.id) < (?::timestamptz, ?::uuid)', [$position->at, $position->id]);
            }

            $rows = $query->get()->all();

            if ($rows === []) {
                $exhausted = true;

                break;
            }

            $owned = $this->ownersOf($rows);

            foreach ($rows as $row) {
                $lastScanned = ['at' => (string) $row->received_at, 'id' => (string) $row->id];

                if ($this->belongsTo($row, $tenantId, $owned)) {
                    $kept[] = ['line' => $this->line($row), ...$lastScanned];
                }

                if (count($kept) > $limit) {
                    break;
                }
            }

            $position = KeysetCursor::at($lastScanned['at'], $lastScanned['id']);

            if (count($rows) < self::SCAN_CHUNK) {
                $exhausted = true;

                break;
            }
        }

        if (count($kept) > $limit) {
            $kept = array_slice($kept, 0, $limit);
            $last = $kept[$limit - 1];

            return new GatewayEventPage(array_column($kept, 'line'), KeysetCursor::at($last['at'], $last['id'])->encode());
        }

        return new GatewayEventPage(
            array_column($kept, 'line'),
            $exhausted || $lastScanned === null ? null : KeysetCursor::at($lastScanned['at'], $lastScanned['id'])->encode(),
        );
    }

    private function narrow(Builder $query, ?string $state): void
    {
        if ($state === 'held') {
            $query->where('gateway_events.livemode', true)
                ->where('gateway_event_processing.state', 'pending')
                ->where('gateway_event_processing.attempts', 0)
                ->where('gateway_events.created_at', '<', Date::now()->subHour());

            return;
        }

        if (in_array($state, ['pending', 'processed', 'ignored', 'failed'], true)) {
            $query->where('gateway_event_processing.state', $state);
        }
    }

    /**
     * @param  list<object>  $rows
     * @return array<string, array<string, string>> provider => reference => owning tenant
     */
    private function ownersOf(array $rows): array
    {
        $wanted = [];

        foreach ($rows as $row) {
            foreach ([$row->object_reference, $row->related_reference] as $reference) {
                if (is_string($reference) && $reference !== '') {
                    $wanted[(string) $row->provider][] = $reference;
                }
            }
        }

        $owned = [];

        foreach ($wanted as $provider => $references) {
            foreach ($this->owners->findMany($provider, $references) as $reference => $owner) {
                $owned[$provider][(string) $reference] = $owner->tenantId;
            }
        }

        return $owned;
    }

    /** @param  array<string, array<string, string>>  $owned */
    private function belongsTo(object $row, string $tenantId, array $owned): bool
    {
        $provider = (string) $row->provider;
        $claims = [];

        if ($row->resolved_tenant_id !== null) {
            $claims[] = (string) $row->resolved_tenant_id;
        }

        $object = is_string($row->object_reference) ? ($owned[$provider][$row->object_reference] ?? null) : null;

        if ($object !== null) {
            $claims[] = $object;
        }

        // An object nobody has claimed (a dispute, say) is vouched for by the
        // payment it is related to — the same rule the router applies.
        if ($claims === [] && is_string($row->related_reference) && isset($owned[$provider][$row->related_reference])) {
            $claims[] = $owned[$provider][$row->related_reference];
        }

        // Every claim must name this tenant: two sources that disagree are an
        // event nobody gets to read.
        return $claims !== [] && array_unique($claims) === [$tenantId];
    }

    private function line(object $row): GatewayEventLine
    {
        $state = (string) $row->state;
        $attempts = (int) $row->attempts;
        $live = (bool) $row->livemode;

        $payload = PayloadRedaction::apply((string) $row->payload);
        $decoded = json_decode($payload, true);

        // The stored body is redacted for what nobody may keep. What a person
        // on a SCREEN may see is narrower still. Any event may carry the
        // payer's billing details, shipping address or receipt e-mail (a
        // charge does); a customer event is ABOUT a person, so there the
        // name, free-text description and metadata go too — plain fields no
        // shape rule reads as personal (security re-review).
        if (is_array($decoded)) {
            $decoded = $this->withoutPersonalFields(
                $decoded,
                str_starts_with((string) $row->type, 'customer.') ? self::PERSONAL_ON_CUSTOMER : self::PERSONAL_ANYWHERE,
            );
        }

        return new GatewayEventLine(
            id: (string) $row->id,
            provider: (string) $row->provider,
            type: (string) $row->type,
            objectReference: $row->object_reference === null ? null : (string) $row->object_reference,
            state: $state,
            attempts: $attempts,
            livemode: $live,
            heldLive: $live && $state === 'pending' && $attempts === 0
                && Date::parse((string) $row->created_at)->lt(Date::now()->subHour()),
            receivedAt: Date::parse((string) $row->received_at)->toIso8601String(),
            payload: is_array($decoded)
                ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : $payload,
        );
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    private function withoutPersonalFields(array $value, array $keys): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), $keys, true)) {
                $value[$key] = PayloadRedaction::MARK;
            } elseif (is_array($item)) {
                $value[$key] = $this->withoutPersonalFields($item, $keys);
            }
        }

        return $value;
    }

    private function events(): Builder
    {
        return $this->database->connection()->table('gateway_events');
    }

    private function work(): Builder
    {
        return $this->database->connection()->table('gateway_event_processing');
    }
}
