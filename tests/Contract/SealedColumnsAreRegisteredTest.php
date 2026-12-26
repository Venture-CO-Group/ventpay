<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Secrets\SealedColumn;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8a (ADR 0014 9.): a column that holds sealed secrets and is not in the
 * SealedColumns registry is a column `ventpay:secrets:rewrap` never moves and
 * `ventpay:secrets:kek-status` never counts — the day the old key leaves the
 * ring, its rows turn into unreadable ones, silently. So every column named
 * `sealed` or `*_sealed` has to be registered by its module's provider.
 * (M7.8b adds the first real ones; today the schema has none.)
 */
/** @return list<string> `table.column` */
function sealed_looking_columns(): array
{
    return DB::connection('pgsql_owner')->table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where(fn ($query) => $query->where('column_name', 'sealed')->orWhere('column_name', 'like', '%\_sealed'))
        ->orderBy('table_name')->orderBy('column_name')
        ->get(['table_name', 'column_name'])
        ->map(fn (object $row): string => "{$row->table_name}.{$row->column_name}")
        ->all();
}

/** @return list<string> */
function unregistered_sealed_columns(): array
{
    $registered = array_map(fn (SealedColumn $column): string => $column->name(), app(SealedColumns::class)->all());

    return array_values(array_diff(sealed_looking_columns(), $registered));
}

it('every column named sealed or *_sealed in the schema is registered in SealedColumns', function () {
    expect(unregistered_sealed_columns())->toBe([]);
});

it('the check sees such a column when there is one (a guard of the guard), and is satisfied once it is registered', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->statement('create table m78_guard_probe (id uuid primary key, tenant_id uuid not null, token_sealed text)');

    try {
        expect(unregistered_sealed_columns())->toBe(['m78_guard_probe.token_sealed']);

        app(SealedColumns::class)->register(new SealedColumn(
            table: 'm78_guard_probe',
            column: 'token_sealed',
            binding: fn (object $row): SecretBinding => new SecretBinding((string) $row->tenant_id, Mode::Test, SecretBinding::GATEWAY, (string) $row->id, 'api_key'),
        ));

        expect(unregistered_sealed_columns())->toBe([]);
    } finally {
        $owner->statement('drop table if exists m78_guard_probe');
    }
});

it('one registry per process, so a module provider registering at boot is seen by the commands', function () {
    expect(app(SealedColumns::class))->toBe(app(SealedColumns::class));
});
