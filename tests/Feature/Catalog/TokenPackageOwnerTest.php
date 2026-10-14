<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * A tulajdonos oldala (M6.4b PR 2): a TRUNCATE-et ő sem kerülheti meg, a
 * bérlő kaszkádos törlése viszont a publikált csomagon is átmegy — egy
 * offboarding vagy törlési kérés nem akadhat el a katalógus fagyasztásán.
 * Commitol, mert a TRUNCATE egy másik kapcsolat nyitott tranzakcióján örökké
 * várna.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->owner = DB::connection('pgsql_owner');
    $this->tenant = Tenant::create(['slug' => 'tp-'.Str::random(6), 'name' => 'TP Kft.', 'timezone' => 'Europe/Budapest']);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $packages = app(TokenPackages::class);
    $package = $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, new Currency('HUF', 0)));
    $packages->publish($package->id);

    $this->packageId = $package->id;
});

afterEach(function () {
    $this->clearCommittedData();
});

it('a token-csomag tábláit a tulajdonos sem ürítheti ki', function (string $table) {
    try {
        $this->owner->statement("truncate table {$table} cascade");
        $this->fail("{$table}: a TRUNCATE átment.");
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501');
    }
})->with(['token_packages', 'token_package_prices']);

it('a bérlő kaszkádos törlése a publikált csomagot és az árát is viszi', function () {
    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('token_packages')->where('id', $this->packageId)->exists())->toBeFalse()
        ->and($this->owner->table('token_package_prices')->where('token_package_id', $this->packageId)->exists())->toBeFalse();
});
