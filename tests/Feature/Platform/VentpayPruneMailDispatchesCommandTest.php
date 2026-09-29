<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/**
 * M6 ventMail follow-up: `mail_dispatches` carries a recipient address and a
 * template's own variables, so — unlike `failed_jobs` or `gateway_events` —
 * it is personal data by construction. `RebuildsSchemaWithoutTransaction`,
 * not `RefreshDatabase`: the command runs on the owner connection, which
 * cannot see a row an open test transaction has not committed yet.
 */
uses(RebuildsSchemaWithoutTransaction::class);

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);
});

/**
 * @return array<string, mixed>
 */
function mail_dispatch_prune_fixture(string $tenantId, string $status, Carbon $updatedAt): array
{
    return [
        'id' => (string) Str::uuid(),
        'tenant_id' => $tenantId,
        'to' => 'anna@example.test',
        'subject' => 'Action needed on your payment',
        'template' => 'dunning.customer_action_required',
        'data' => '{}',
        'status' => $status,
        'attempts' => 1,
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ];
}

it('az alkalmazás-szerepkörnek nincs DELETE joga a mail_dispatches táblán', function () {
    /** @var object{granted: bool} $result */
    $result = DB::selectOne(
        'select has_table_privilege(current_user, ?, ?) as granted',
        ['mail_dispatches', 'delete']
    );

    expect($result->granted)->toBeFalse();
});

it('a régi elküldött és elmarasztalt sort törli, a frisset és a függőt nem', function () {
    DB::table('mail_dispatches')->insert([
        mail_dispatch_prune_fixture($this->tenant->id, 'sent', now()->subDays(60)),
        mail_dispatch_prune_fixture($this->tenant->id, 'failed', now()->subDays(60)),
        mail_dispatch_prune_fixture($this->tenant->id, 'sent', now()->subDay()),
        // Régi, de FÜGGŐ: egy megválaszolatlan kérdés, aminek a törlése az
        // egyetlen nyomot venné el egy beragadt küldéstől.
        mail_dispatch_prune_fixture($this->tenant->id, 'pending', now()->subDays(60)),
    ]);

    $this->artisan('ventpay:prune-mail-dispatches')->assertSuccessful();

    $remaining = DB::table('mail_dispatches')->pluck('status')->all();
    sort($remaining);

    expect($remaining)->toBe(['pending', 'sent']);
});

it('dry-run módban nem töröl semmit', function () {
    DB::table('mail_dispatches')->insert(mail_dispatch_prune_fixture($this->tenant->id, 'sent', now()->subDays(60)));

    $this->artisan('ventpay:prune-mail-dispatches', ['--dry-run' => true])->assertSuccessful();

    expect(DB::table('mail_dispatches')->count())->toBe(1);
});

it('minden érintett tenant sorát eléri, nem csak az elsőt', function () {
    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Vienna']);

    DB::table('mail_dispatches')->insert(mail_dispatch_prune_fixture($this->tenant->id, 'sent', now()->subDays(60)));

    app(TenantContext::class)->bind($other->id);
    DB::table('mail_dispatches')->insert(mail_dispatch_prune_fixture($other->id, 'sent', now()->subDays(60)));

    $this->artisan('ventpay:prune-mail-dispatches')->assertSuccessful();

    expect(DB::table('mail_dispatches')->count())->toBe(0);
});

it('a törlésről maintenance_runs sort ír', function () {
    DB::table('mail_dispatches')->insert(mail_dispatch_prune_fixture($this->tenant->id, 'sent', now()->subDays(60)));

    $this->artisan('ventpay:prune-mail-dispatches')->assertSuccessful();

    expect(DB::table('maintenance_runs')->where('command', 'ventpay:prune-mail-dispatches')->count())->toBe(1);
});
