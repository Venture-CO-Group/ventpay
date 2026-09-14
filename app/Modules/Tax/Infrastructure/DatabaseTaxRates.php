<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\StoredTaxRate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * The rate table (specifikáció 11.4).
 *
 * Not tenant-scoped: what a member state charges on a day is the same fact for
 * everybody. Append-only: a rate change closes the old row and opens a new one,
 * so a document that cites a row can still be reconstructed after the change —
 * which is the entire reason the specification stores an id rather than a
 * percentage.
 */
final readonly class DatabaseTaxRates implements TaxRates
{
    public function __construct(private DatabaseManager $database) {}

    public function inForce(string $country, string $kind, string $onDate): ?StoredTaxRate
    {
        $row = $this->table()
            ->where('country', strtoupper($country))
            ->where('kind', $kind)
            ->where('valid_from', '<=', $onDate)
            ->where(fn (Builder $query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $onDate))
            // The latest one that covers the day. Overlapping rows should not
            // exist — a partial unique index refuses a second open-ended one —
            // but the ordering makes the answer deterministic rather than
            // dependent on what the table hands back first.
            ->orderByDesc('valid_from')
            ->first();

        if ($row === null) {
            return null;
        }

        return new StoredTaxRate(
            id: (string) $row->id,
            country: (string) $row->country,
            kind: (string) $row->kind,
            rateBps: (int) $row->rate_bps,
            validFrom: Str::before((string) $row->valid_from, ' '),
            validTo: $row->valid_to === null ? null : Str::before((string) $row->valid_to, ' '),
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('tax_rates');
    }
}
