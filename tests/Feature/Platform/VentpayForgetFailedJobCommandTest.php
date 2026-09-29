<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * PR #91 review S2: `queue:forget` calls `queue.failer->forget($id)` on the
 * default (app-role) connection, which has no DELETE on `failed_jobs` —
 * measured directly: `SQLSTATE[42501]: permission denied for table
 * failed_jobs`. `ventpay:forget-failed-job` runs the same delete on the
 * owner connection instead.
 */
beforeEach(function () {
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('failed_jobs')->delete();
});

it('törli a megadott failed job sort az owner kapcsolaton', function () {
    $uuid = (string) Str::uuid();

    $this->owner->table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
    ]);

    $this->artisan('ventpay:forget-failed-job', ['id' => $uuid])->assertSuccessful();

    expect($this->owner->table('failed_jobs')->where('uuid', $uuid)->exists())->toBeFalse();
});

it('egy másik sort érintetlenül hagy', function () {
    $target = (string) Str::uuid();
    $other = (string) Str::uuid();

    $this->owner->table('failed_jobs')->insert([
        ['uuid' => $target, 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()],
        ['uuid' => $other, 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'y', 'failed_at' => now()],
    ]);

    $this->artisan('ventpay:forget-failed-job', ['id' => $target])->assertSuccessful();

    expect($this->owner->table('failed_jobs')->where('uuid', $other)->exists())->toBeTrue();
});

it('egy nem létező id-re hibával zár, nem sikerrel', function () {
    $this->artisan('ventpay:forget-failed-job', ['id' => (string) Str::uuid()])->assertFailed();
});

it('a queue.failer saját forget()-je (amit a queue:forget hívna) a hozzáférés hiánya miatt bukik — ez a parancs ezért nem azt hívja', function () {
    $uuid = (string) Str::uuid();

    $this->owner->table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
    ]);

    expect(fn () => app('queue.failer')->forget($uuid))
        ->toThrow(QueryException::class, 'permission denied');
});
