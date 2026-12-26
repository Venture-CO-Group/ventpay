<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Secrets;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use Illuminate\Database\ConnectionInterface;

/**
 * ADR 0014 9.: how many sealed secrets sit on which kid, per registered column,
 * across every tenant and both worlds. The answer to "may the old key leave the
 * ring?" is yes only at zero rows in every column — and the rows are counted
 * tenant by tenant, with each tenant bound (see WalksSealedColumns: an unbound
 * count under FORCE RLS is an empty table, which would read as "yes").
 */
final class KekStatus
{
    /** The count for envelopes that are not well-formed v2 text. */
    public const INVALID = '(invalid)';

    private const BATCH = 1000;

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SealedColumns $columns,
        private readonly WalksSealedColumns $walk,
    ) {}

    /** @return array<string, array<string, int>> `table.column` => kid (or INVALID) => rows */
    public function counts(string $connection): array
    {
        $result = [];

        foreach ($this->columns->all() as $column) {
            $counts = [];

            $this->walk->eachTenant($connection, function (ConnectionInterface $owner, string $tenantId) use ($column, &$counts): void {
                $after = '';

                do {
                    $rows = $this->walk->rows($owner, $column, $tenantId, $after, self::BATCH);

                    foreach ($rows as $row) {
                        $after = (string) $row->id;
                        $kid = $this->sealer->keyIdOf((string) $row->{$column->column}) ?? self::INVALID;
                        $counts[$kid] = ($counts[$kid] ?? 0) + 1;
                    }
                } while ($rows->count() === self::BATCH);
            });

            ksort($counts, SORT_STRING);
            $result[$column->name()] = $counts;
        }

        return $result;
    }
}
