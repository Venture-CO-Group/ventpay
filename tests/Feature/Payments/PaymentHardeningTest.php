<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Élesítési ütemterv A5a: a fizetési lánc csendes szélei hangosak lesznek.
 * #60 (b) a bukott ütemezett job riaszt; #86 a megerősítés nélkül ragadt
 * fizetés riaszt; #93 (a) a visszajött visszatérítés listázható.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'harden', 'name' => 'Harden Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
});

function hardening_payment(string $state, Carbon $updatedAt, array $overrides = []): string
{
    $id = (string) Str::uuid();
    DB::table('payments')->insert($overrides + [
        'id' => $id, 'tenant_id' => test()->tenant->id, 'billing_document_id' => test()->documentId,
        'customer_id' => test()->customerId, 'state' => $state, 'amount_minor' => 31_000, 'currency' => 'HUF',
        'created_at' => $updatedAt, 'updated_at' => $updatedAt,
    ]);

    return $id;
}

it('a bukott ütemezett job egyszer kerül a hibanaplóba — a nem nulla kilépési kód is, amit az ütemező kivétellé tesz (#60 b)', function () {
    Log::spy();
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'ventpay:reconcile');

    Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('exit 1')));

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'A scheduled job failed.'
        && $context['task'] === 'ventpay:reconcile' && $context['exception'] === RuntimeException::class)->once();
});

it('a sikeres ütemezett job nem riaszt', function () {
    Log::spy();
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'ventpay:reconcile');
    $task->exitCode = 0;

    Event::dispatch(new ScheduledTaskFinished($task, 0.5));

    Log::shouldNotHaveReceived('error');
});

it('a küszöbnél régebben megerősítésre váró fizetés riaszt, egyszer — a friss nem (#86)', function () {
    $stuck = hardening_payment('requires_confirmation', now()->subHours(2));
    hardening_payment('requires_confirmation', now()->subMinutes(5), ['billing_document_id' => $this->createBillingDocument($this->tenant->id, 'HUF')]);
    $this->context->forget();

    $this->artisan('ventpay:check-stuck-payments')->expectsOutputToContain('1 payment(s) stuck')->assertSuccessful();
    $this->artisan('ventpay:check-stuck-payments')->doesntExpectOutputToContain('stuck in')->assertSuccessful();

    $events = $this->context->runFor($this->tenant->id, fn () => DB::table('outbox_events')->where('name', 'payment.stuck_unconfirmed')->get(['payload']), Mode::Test);

    expect($events)->toHaveCount(1)
        ->and(json_decode((string) $events[0]->payload, true)['payment_id'])->toBe($stuck);
});

it('a riasztás a riasztási listán van — a naplóba is kimegy', function () {
    expect(config('ventpay.outbox.alarms'))->toContain('payment.stuck_unconfirmed');
});

it('a visszajött visszatérítések listája megnevezi a tartozást (#93 a)', function () {
    $payment = hardening_payment('succeeded', now()->subDays(3));
    DB::table('refunds')->insert([
        'id' => $refund = (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $payment,
        'amount_minor' => 12_000, 'currency' => 'HUF', 'state' => 'failed', 'reason_code' => 'requested_by_customer',
        'refunded_at' => now()->subDays(2), 'reversed_at' => now()->subDay(), 'created_at' => now()->subDays(2), 'updated_at' => now(),
    ]);
    $this->context->forget();

    $this->artisan('ventpay:list-reversed-refunds')
        ->expectsOutputToContain($refund)
        ->expectsOutputToContain('1 reversed refund(s)')
        ->assertSuccessful();
});

it('visszajött visszatérítés nélkül azt mondja, hogy nincs', function () {
    $this->context->forget();

    $this->artisan('ventpay:list-reversed-refunds')->expectsOutputToContain('No reversed refunds.')->assertSuccessful();
});
