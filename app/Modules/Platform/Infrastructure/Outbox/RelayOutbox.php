<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Publishes what the outbox holds, in recorded order, once per event.
 *
 * Idempotence is a column, not a hope: published_at is set after a successful
 * dispatch, and the query only ever looks at rows where it is null. A listener
 * that throws leaves the row unpublished with the attempt counted, so the
 * event waits rather than disappearing.
 *
 * Each event is dispatched inside its own tenant, because a relay runs across
 * tenants and a listener must never read the previous one's data.
 */
final class RelayOutbox
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Dispatcher $events,
        private readonly TenantContext $tenants,
    ) {}

    public function handle(int $batch = 100): int
    {
        $published = 0;

        // Tenant by tenant, because row level security means this process sees
        // one tenant's rows at a time — and that is the right answer. A relay
        // that could read every tenant at once would be a relay with
        // BYPASSRLS, which is the boundary gone.
        //
        // A tenant with an empty outbox costs one indexed lookup. When that
        // stops being cheap enough, the answer is a registry of tenants with
        // pending events, not a privileged connection.
        foreach ($this->tenantIds() as $tenantId) {
            $published += $this->tenants->runFor(
                $tenantId,
                fn (): int => $this->drain($tenantId, $batch)
            );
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

    private function drain(string $tenantId, int $batch): int
    {
        $published = 0;

        foreach ($this->pending($batch) as $row) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload, true) ?: [];

            $event = new OutboxEvent(
                name: (string) $row->name,
                payload: $payload,
                id: (string) $row->id,
                tenantId: $tenantId,
            );

            $id = (string) $row->id;

            try {
                $this->events->dispatch($event);

                $this->table()->where('id', $id)->update([
                    'published_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]);

                $published++;
            } catch (Throwable $e) {
                $this->recordFailure($id, $e);
            }
        }

        return $published;
    }

    /**
     * @return Collection<int, stdClass>
     */
    private function pending(int $batch): Collection
    {
        return $this->table()
            ->whereNull('published_at')
            ->orderBy('sequence')
            ->limit($batch)
            ->get();
    }

    private function recordFailure(string $id, Throwable $e): void
    {
        $this->table()->where('id', $id)->update([
            'attempts' => $this->database->connection()->raw('attempts + 1'),
            // The message only: a stack trace in a tenant-scoped table is a
            // place for one tenant's data to end up in another's row.
            'last_error' => Str::limit($e->getMessage(), 200),
            'updated_at' => Date::now(),
        ]);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('outbox_events');
    }
}
