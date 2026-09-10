<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('idempotens: kétszer futtatva is kész', function () {
    $this->artisan('ventpay:provision-db')->assertSuccessful();
    $this->artisan('ventpay:provision-db')->assertSuccessful();

    /** @var object{rolbypassrls: bool, rolsuper: bool, rolcreatedb: bool, rolcreaterole: bool}|null $role */
    $role = DB::connection('pgsql_owner')->selectOne(
        'select rolbypassrls, rolsuper, rolcreatedb, rolcreaterole from pg_roles where rolname = ?',
        [config('ventpay.tenancy.app_role')]
    );

    expect($role)->not->toBeNull()
        ->and($role->rolbypassrls)->toBeFalse()
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolcreatedb)->toBeFalse()
        ->and($role->rolcreaterole)->toBeFalse();
});

it('megtagadja a gyanús role nevet', function (string $name) {
    config()->set('ventpay.tenancy.app_role', $name);

    $this->artisan('ventpay:provision-db')->assertFailed();
})->with([
    'sql injection' => 'app; drop table tenants; --',
    'quoted' => "app'",
    'uppercase' => 'VentpayApp',
    'empty' => '',
]);

it('nem PostgreSQL kapcsolaton megtagad', function () {
    config()->set('database.connections.probe_sqlite', [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]);

    $this->artisan('ventpay:provision-db', ['--connection' => 'probe_sqlite'])->assertFailed();
});

it('élesben nem fogad el üres alkalmazás-jelszót', function () {
    config()->set('database.connections.pgsql.password', '');
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('ventpay:provision-db')->assertFailed();
});
