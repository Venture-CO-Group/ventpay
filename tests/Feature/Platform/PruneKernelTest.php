<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The prune runs on the owner connection, in its own session, so it cannot see
 * rows written inside this test's transaction. The fixtures therefore go in
 * through the owner connection as well — and this test cleans up after itself,
 * because those rows are outside the rollback.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->tenant = Tenant::on('pgsql_owner')->create([
        'slug' => 'prune-'.Str::random(6),
        'name' => 'Prune Kft.',
        'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id);
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('outbox_events')->where('tenant_id', $this->tenant->id)->delete();
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
});

it('a régi idempotencia-kulcsot törli, a friss lejártat még nem', function () {
    foreach ([['old', 200], ['recent', 1]] as [$key, $hoursAgo]) {
        $this->owner->table('idempotency_keys')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'idempotency_key' => $key,
            'operation' => 'POST v1/charges',
            'request_hash' => hash('sha256', 'body'),
            'response_status' => 201,
            // A stored response body carries customer data: this is why the
            // table needs an end, not only an expiry.
            'response_body' => '{"customer":"Kovács János"}',
            'completed_at' => now()->subHours($hoursAgo),
            'expires_at' => now()->subHours($hoursAgo),
            'created_at' => now()->subHours($hoursAgo),
            'updated_at' => now()->subHours($hoursAgo),
        ]);
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    expect($this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->pluck('idempotency_key')->all())
        ->toBe(['recent']);
});

it('a kiküldött outbox eseményt törli, a várakozót és a dead lettert nem', function () {
    $events = [
        ['delivered.long.ago', ['published_at' => now()->subDays(60)]],
        ['still.waiting', []],
        ['dead.lettered', ['dead_lettered_at' => now()->subDays(60)]],
    ];

    foreach ($events as [$name, $extra]) {
        $this->owner->table('outbox_events')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'payload' => '{}',
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ], $extra));
    }

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    // Unfinished business is not rubbish: what is still waiting, and what has
    // been dead-lettered for an operator, both stay.
    expect($this->owner->table('outbox_events')->where('tenant_id', $this->tenant->id)->pluck('name')->sort()->values()->all())
        ->toBe(['dead.lettered', 'still.waiting']);
});

it('a --dry-run semmit nem töröl', function () {
    $this->owner->table('idempotency_keys')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'idempotency_key' => 'old',
        'operation' => 'POST v1/charges',
        'request_hash' => hash('sha256', 'body'),
        'expires_at' => now()->subYear(),
        'created_at' => now()->subYear(),
        'updated_at' => now()->subYear(),
    ]);

    $this->artisan('ventpay:prune-kernel', ['--dry-run' => true])->assertSuccessful();

    expect($this->owner->table('idempotency_keys')->where('tenant_id', $this->tenant->id)->count())->toBe(1);
});

it('az alkalmazás role-ja nem törölhet ezekből a táblákból', function () {
    // The prune runs as the owner precisely so the request path never gets
    // DELETE: an audit-adjacent record the request path can remove is not a
    // record.
    foreach (['idempotency_keys', 'outbox_events', 'audit_logs'] as $table) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            [$table, 'delete']
        );

        expect($result->granted)->toBeFalse("A(z) {$table} táblán delete jog van");
    }
});
