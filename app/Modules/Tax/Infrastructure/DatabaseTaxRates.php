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
 * everybody. Read-only to the application — the owner role loads and corrects
 * rows, the application never writes one — and the intended discipline is that
 * a rate change closes the old row and opens a new one, so a document citing a
 * row can still be reconstructed after the change. That is what the
 * specification's "store the id, not the percentage" rests on.
 */
final readonly class DatabaseTaxRates implements TaxRates
{
    public function __construct(private DatabaseManager $database) {}

    /** The categories a rate belongs to; anything else asked for is a code inside one. */
    private const KINDS = ['standard', 'reduced', 'zero', 'exempt'];

    public function inForce(string $country, string $kind, string $onDate): ?StoredTaxRate
    {
        $row = $this->table()
            ->where('country', $country)
            // A kind reads its uncoded row — what every reference written before
            // v1.36.0 means; a code (`reduced_18`) reads exactly its own row. No
            // fallback either way: with Hungary's two reduced rates in force,
            // `reduced` guessing between 5% and 18% would be a rate nobody chose.
            ->when(
                in_array($kind, self::KINDS, true),
                fn (Builder $query) => $query->where('kind', $kind)->whereNull('code'),
                fn (Builder $query) => $query->where('code', $kind),
            )
            ->where('valid_from', '<=', $onDate)
            ->where(fn (Builder $query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $onDate))
            // The one that covers the day. Overlapping rows cannot exist: an
            // exclusion constraint over the validity range refuses them, in
            // every shape — two open-ended rows with different starts, a closed
            // row inside an open one, two closed ones sharing a single day. The
            // ordering is belt and braces, so that if the constraint were ever
            // weakened the answer would still not depend on the scan order.
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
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
            code: $row->code === null ? null : (string) $row->code,
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('tax_rates');
    }
}
