<?php

declare(strict_types=1);

use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The async list exports hold names and e-mail addresses in a file on the local
 * disk (TODO ventVault), and a queued or failed row holds the filters somebody
 * typed. The next export job of the SAME tenant used to be the only thing that
 * swept them, so a tenant that stopped exporting kept its last file for ever.
 * The kernel prune is the sweep that does not depend on anybody exporting.
 *
 * Like the other prune tests, the fixtures go in through the owner connection:
 * the command runs in its own session and cannot see this test's transaction.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->owner = DB::connection('pgsql_owner');
    $this->owner->statement("select set_config('ventpay.livemode', 'false', false)");

    $this->tenants = [];

    $this->tenant = function (): Tenant {
        $tenant = Tenant::on('pgsql_owner')->create(['slug' => 'expprune-'.Str::random(6), 'name' => 'P', 'timezone' => 'Europe/Budapest']);
        $this->tenants[] = $tenant;

        return $tenant;
    };

    $this->export = function (Tenant $tenant, string $status, ?int $expiresInHours, int $createdHoursAgo = 1, bool $file = true): array {
        $this->owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);
        $id = (string) Str::uuid();
        $path = $status === 'ready' ? "exports/{$tenant->id}/{$id}.csv" : null;

        $this->owner->table('admin_exports')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'livemode' => false, 'admin_subject' => 'sso-anna',
            'list' => 'customers', 'format' => 'csv', 'params' => json_encode(['q' => 'Kovács János']), 'locale' => 'hu',
            'status' => $status, 'row_count' => $status === 'ready' ? 2 : null, 'path' => $path,
            'expires_at' => $expiresInHours === null ? null : now()->addHours($expiresInHours),
            'created_at' => now()->subHours($createdHoursAgo), 'updated_at' => now()->subHours($createdHoursAgo),
        ]);

        if ($path !== null && $file) {
            Storage::disk('local')->put($path, "name,email\nKovács János,janos@example.test\n");
        }

        return [$id, $path];
    };

    $this->exists = function (Tenant $tenant, string $id): bool {
        $this->owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);

        return $this->owner->table('admin_exports')->where('id', $id)->exists();
    };
});

afterEach(function () {
    foreach ($this->tenants as $tenant) {
        $this->owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);
        $this->owner->table('admin_exports')->where('tenant_id', $tenant->id)->delete();
        $this->owner->table('outbox_events')->where('tenant_id', $tenant->id)->delete();
        $this->owner->table('tenants')->where('id', $tenant->id)->delete();
    }
});

it('a kernel-prune törli a lejárt exportot és a fájlját, bérlőnként — az élőt nem', function () {
    $alpha = ($this->tenant)();
    $beta = ($this->tenant)();

    [$alphaOld, $alphaOldPath] = ($this->export)($alpha, 'ready', -2);
    [$alphaLive, $alphaLivePath] = ($this->export)($alpha, 'ready', 5);
    [$betaOld, $betaOldPath] = ($this->export)($beta, 'ready', -1);

    Artisan::call('ventpay:prune-kernel');

    expect(($this->exists)($alpha, $alphaOld))->toBeFalse()
        ->and(($this->exists)($beta, $betaOld))->toBeFalse()
        ->and(($this->exists)($alpha, $alphaLive))->toBeTrue()
        ->and(Storage::disk('local')->exists($alphaOldPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($betaOldPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($alphaLivePath))->toBeTrue();
});

it('a lejárat utáni elakadt „queued” és „failed” sor is megy (a szűrőjében szabad szöveg lehet), a friss nem', function () {
    config()->set('ventpay.lists.export.file_hours', 24);
    $tenant = ($this->tenant)();

    [$staleQueued] = ($this->export)($tenant, 'queued', null, 30);
    [$staleFailed] = ($this->export)($tenant, 'failed', null, 48);
    [$freshQueued] = ($this->export)($tenant, 'queued', null, 2);
    [$freshFailed] = ($this->export)($tenant, 'failed', null, 23);

    Artisan::call('ventpay:prune-kernel');

    expect(($this->exists)($tenant, $staleQueued))->toBeFalse()
        ->and(($this->exists)($tenant, $staleFailed))->toBeFalse()
        ->and(($this->exists)($tenant, $freshQueued))->toBeTrue()
        ->and(($this->exists)($tenant, $freshFailed))->toBeTrue();
});

it('a hiányzó fájl nem állítja meg a sepregetést: a sor akkor is megy', function () {
    $tenant = ($this->tenant)();

    [$missing] = ($this->export)($tenant, 'ready', -3, 5, file: false);
    [$other, $otherPath] = ($this->export)($tenant, 'ready', -3);

    expect(Artisan::call('ventpay:prune-kernel'))->toBe(0)
        ->and(($this->exists)($tenant, $missing))->toBeFalse()
        ->and(($this->exists)($tenant, $other))->toBeFalse()
        ->and(Storage::disk('local')->exists($otherPath))->toBeFalse();
});

it('a dry-run nem töröl sem sort, sem fájlt', function () {
    $tenant = ($this->tenant)();
    [$id, $path] = ($this->export)($tenant, 'ready', -3);

    Artisan::call('ventpay:prune-kernel', ['--dry-run' => true]);

    expect(($this->exists)($tenant, $id))->toBeTrue()
        ->and(Storage::disk('local')->exists($path))->toBeTrue();
});
