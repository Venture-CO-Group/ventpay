<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #81 (a), PR #91 review (S4): `failed_jobs` needed a grant
 * before it needed a prune — the application role could not even INSERT a
 * failure (measured: `permission denied for table failed_jobs`), which means
 * `SafeFailedJobProvider`'s whole reason for existing was unreachable in any
 * real environment. `ventpay:prune-failed-jobs` runs on the owner
 * connection and needs no DELETE grant at all.
 */
beforeEach(function () {
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('failed_jobs')->delete();
});

it('az alkalmazás-szerepkör be tud írni és olvasni a failed_jobs táblába', function () {
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'x',
        'failed_at' => now(),
    ]);

    expect(DB::table('failed_jobs')->where('uuid', $uuid)->exists())->toBeTrue();
});

it('az alkalmazás-szerepkörnek nincs DELETE joga a failed_jobs táblán', function () {
    /** @var object{granted: bool} $result */
    $result = DB::selectOne(
        'select has_table_privilege(current_user, ?, ?) as granted',
        ['failed_jobs', 'delete']
    );

    expect($result->granted)->toBeFalse();
});

it('a ventpay:prune-failed-jobs a régi bejegyzést törli, a frisset nem', function () {
    $this->owner->table('failed_jobs')->insert([
        ['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'old', 'failed_at' => now()->subDays(200)],
        ['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'recent', 'failed_at' => now()->subDay()],
    ]);

    $this->artisan('ventpay:prune-failed-jobs')->assertSuccessful();

    $remaining = $this->owner->table('failed_jobs')->pluck('exception')->all();

    expect($remaining)->toBe(['recent']);
});

it('dry-run módban nem töröl semmit', function () {
    $this->owner->table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'old', 'failed_at' => now()->subDays(200),
    ]);

    $this->artisan('ventpay:prune-failed-jobs', ['--dry-run' => true])->assertSuccessful();

    expect($this->owner->table('failed_jobs')->count())->toBe(1);
});
