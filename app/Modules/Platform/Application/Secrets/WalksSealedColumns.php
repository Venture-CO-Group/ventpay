<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Secrets;

use App\Modules\Platform\Domain\Secrets\SealedColumn;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;

/**
 * Reads the sealed columns tenant by tenant, on an owner-side connection.
 *
 * Row level security is FORCEd on every tenant table, so it binds the schema
 * owner too (HUMAN-QUEUE #80; the production owner is not a superuser): with no
 * tenant bound a read sees an empty table — and "0 rows" would look like a clean
 * key ring. So the walk binds each tenant on the connection itself, reads that
 * tenant's rows (with an explicit `tenant_id` condition as well: every query on
 * a tenant table is scoped, whatever the policy does), and unbinds in the end.
 */
final class WalksSealedColumns
{
    public function __construct(private readonly DatabaseManager $database) {}

    /**
     * @param  Closure(ConnectionInterface, string): void  $each  the connection with the tenant bound, and the tenant id
     */
    public function eachTenant(string $connection, Closure $each): void
    {
        $owner = $this->database->connection($connection);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenantId]);
                $each($owner, (string) $tenantId);
            }
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }
    }

    /**
     * One batch of a tenant's rows in a column, by id after `$after` (empty: from the start), only those that hold a sealed text.
     *
     * @return Collection<int, \stdClass>
     */
    public function rows(ConnectionInterface $owner, SealedColumn $column, string $tenantId, string $after, int $batch): Collection
    {
        return $owner->table($column->table)
            ->select(array_values(array_unique(['id', 'tenant_id', $column->column, ...$column->columns, ...($column->kidColumn === null ? [] : [$column->kidColumn])])))
            ->where('tenant_id', $tenantId)
            ->whereNotNull($column->column)
            ->when($after !== '', fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit($batch)
            ->get();
    }
}
