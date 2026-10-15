<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\SourcedEntries;
use App\Modules\Ledger\Domain\SourcedEntry;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class DatabaseSourcedEntries implements SourcedEntries
{
    public function __construct(
        private DatabaseManager $database,
        private Currencies $currencies,
    ) {}

    public function forSourceEvent(string $sourceEventId): ?SourcedEntry
    {
        if (! Str::isUuid($sourceEventId)) {
            return null;
        }

        // Row level security scopes the table to the bound tenant. Named
        // columns: no description (free text), no actor.
        $row = $this->database->connection()->table('journal_entries')
            ->select(['occurred_at', 'currency', 'total_minor', 'fx_rate_id', 'fx_quote_date'])
            ->where('source_event_id', $sourceEventId)
            ->first();

        if ($row === null) {
            return null;
        }

        return new SourcedEntry(
            total: Money::of((int) $row->total_minor, $this->currencies->get((string) $row->currency)),
            occurredAt: Carbon::parse((string) $row->occurred_at),
            fxRateId: $row->fx_rate_id === null ? null : (string) $row->fx_rate_id,
            fxQuoteDate: $row->fx_quote_date === null ? null : (string) $row->fx_quote_date,
        );
    }
}
