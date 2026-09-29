<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * PR #91 review S2: `queue:retry` cannot finish on this database —
 * `ventpay:retry-failed-jobs`'s own docblock explains why (no DELETE for the
 * application role on `failed_jobs`, and Laravel's own command has no
 * transaction around the push and the forget). This command pushes on the
 * default queue connection and forgets on the owner connection, in one
 * transaction.
 */
beforeEach(function () {
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->owner->table('failed_jobs')->delete();
});

function retry_failed_job_fixture(array $overrides = []): string
{
    $uuid = (string) Str::uuid();

    DB::connection('pgsql_owner')->table('failed_jobs')->insert(array_merge([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => (string) json_encode(['uuid' => $uuid, 'displayName' => 'Fake', 'attempts' => 3]),
        'exception' => 'x',
        'failed_at' => now(),
    ], $overrides));

    return $uuid;
}

it('a jobot visszateszi a sorba, majd a sort törli az owner kapcsolaton', function () {
    Queue::fake();

    $uuid = retry_failed_job_fixture();

    $this->artisan('ventpay:retry-failed-jobs', ['id' => [$uuid]])->assertSuccessful();

    $pushed = Queue::pushedRaw(fn (string $payload, ?string $queue): bool => $queue === 'default'
        && (json_decode($payload, true)['uuid'] ?? null) === $uuid
        && (json_decode($payload, true)['attempts'] ?? null) === 0
    );

    expect($pushed)->toHaveCount(1)
        ->and($this->owner->table('failed_jobs')->where('uuid', $uuid)->exists())->toBeFalse();
});

it('"all" minden failed jobot visszatesz és elfelejt', function () {
    Queue::fake();

    $first = retry_failed_job_fixture();
    $second = retry_failed_job_fixture();

    $this->artisan('ventpay:retry-failed-jobs', ['id' => ['all']])->assertSuccessful();

    expect($this->owner->table('failed_jobs')->count())->toBe(0);

    foreach ([$first, $second] as $uuid) {
        expect(Queue::pushedRaw(fn (string $payload): bool => (json_decode($payload, true)['uuid'] ?? null) === $uuid))->toHaveCount(1);
    }
});

it('a --queue csak az adott sor jobjait teszi vissza', function () {
    Queue::fake();

    $matching = retry_failed_job_fixture(['queue' => 'gateway-events']);
    $other = retry_failed_job_fixture(['queue' => 'default']);

    $this->artisan('ventpay:retry-failed-jobs', ['--queue' => 'gateway-events'])->assertSuccessful();

    expect($this->owner->table('failed_jobs')->where('uuid', $matching)->exists())->toBeFalse()
        ->and($this->owner->table('failed_jobs')->where('uuid', $other)->exists())->toBeTrue();
});

it('egy nem létező id-t hibaként jelent, de nem bukik el', function () {
    Queue::fake();

    $this->artisan('ventpay:retry-failed-jobs', ['id' => [(string) Str::uuid()]])->assertSuccessful();

    Queue::assertNothingPushed();
});

it('üres táblára "no retryable jobs found"-ot ír, és sikerrel zár', function () {
    Queue::fake();

    $this->artisan('ventpay:retry-failed-jobs', ['id' => ['all']])->assertSuccessful();

    Queue::assertNothingPushed();
});
