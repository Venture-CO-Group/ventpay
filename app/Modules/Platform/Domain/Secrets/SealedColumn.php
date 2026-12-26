<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use Closure;
use InvalidArgumentException;

/**
 * One column that holds sealed secrets, as its owning module registers it
 * (SealedColumns): where it is, and how a row of it maps to the binding its
 * secret was sealed under.
 *
 * Only the Platform commands read this, to move (`ventpay:secrets:rewrap`) and
 * to count (`ventpay:secrets:kek-status`) the rows. The table must carry a
 * `tenant_id` and an `id` primary key, as every tenant table does.
 */
final class SealedColumn
{
    private const IDENTIFIER = '/\A[a-z_][a-z0-9_]*\z/';

    /**
     * @param  Closure(object): SecretBinding  $binding  a row (id, tenant_id, the column, $columns) to its binding
     * @param  list<string>  $columns  the other columns the binding needs
     * @param  string|null  $kidColumn  a column that mirrors the envelope's kid, kept in step by a rewrap
     */
    public function __construct(
        public readonly string $table,
        public readonly string $column,
        private readonly Closure $binding,
        public readonly array $columns = [],
        public readonly ?string $kidColumn = null,
    ) {
        foreach ([$table, $column, ...$columns, ...($kidColumn === null ? [] : [$kidColumn])] as $identifier) {
            if (preg_match(self::IDENTIFIER, $identifier) !== 1) {
                throw new InvalidArgumentException("'{$identifier}' is not a SQL identifier.");
            }
        }
    }

    /** `table.column` — how the commands and the registry name it. */
    public function name(): string
    {
        return $this->table.'.'.$this->column;
    }

    public function bindingFor(object $row): SecretBinding
    {
        return ($this->binding)($row);
    }
}
