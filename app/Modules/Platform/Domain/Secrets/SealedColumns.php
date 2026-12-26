<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

/**
 * Every column that holds sealed secrets, registered by its owning module's
 * provider (ADR 0014 9.), so `ventpay:secrets:rewrap` and
 * `ventpay:secrets:kek-status` see all of them. The
 * SealedColumnsAreRegisteredTest contract fails on a `sealed` or `*_sealed`
 * column nobody registered: a column outside the registry is one the old key
 * can never safely leave behind.
 *
 * Empty until M7.8b brings the first tables.
 */
final class SealedColumns
{
    /** @var array<string, SealedColumn> */
    private array $columns = [];

    public function register(SealedColumn $column): void
    {
        $this->columns[$column->name()] = $column;
    }

    /** @return list<SealedColumn> */
    public function all(): array
    {
        return array_values($this->columns);
    }
}
