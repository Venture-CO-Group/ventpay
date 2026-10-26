<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Alerts\SendOperatorAlert;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Üzemeltetői riasztás e-mailben a ventMailen át (tulajdonosi döntés D3,
 * 2026-10-26; HUMAN-QUEUE #26, #99, #60 (b)): az öt riadó és a bukott
 * ütemezett job a `VENTPAY_ALERT_EMAIL` címre megy — üres címmel vagy
 * kikapcsolt ventMaillel csak napló. Ismétlés-szűrés és óránkénti plafon;
 * a levélben nincs személyes adat és nincs titok, csak azonosítók.
 */
beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('ventpay:operator-alert-mail');
    config()->set('ventpay.alerts.email', 'ops@example.test');
    config()->set('ventpay.family.ventmail_enabled', true);
    config()->set('ventpay.mail.driver', 'ventmail');
    config()->set('ventpay.mail.ventmail.url', 'https://mail.example.test/v1');
    config()->set('ventpay.mail.ventmail.api_key', 'vm-test-key');
    config()->set('ventpay.live.payments', true);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
});

function raise_alarm(string $name, Mode $mode = Mode::Live, array $payload = []): void
{
    test()->context->runFor(test()->tenant->id, function () use ($name, $payload): void {
        DB::transaction(fn () => app(Outbox::class)->record(new OutboxEvent($name, $payload + ['payment_id' => 'p-1'])));
    }, $mode);
}

it('az öt riadó egyike e-mailt kér a beállított címre, a ventMail tárolt sablonjával', function () {
    Queue::fake();

    raise_alarm('payment.outcome_unknown');

    Queue::assertPushed(SendOperatorAlert::class, 1);
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => $job->kind === 'outbox_alarm'
        && $job->name === 'payment.outcome_unknown'
        && $job->tenantId === test()->tenant->id
        && $job->mode === 'live'
        && $job->reference !== null);
});

it('a küldés a ventMail /messages végpontjára megy: azonosítók, levezetett idempotencia-kulcs, személyes adat nélkül', function () {
    Http::fake(['mail.example.test/*' => Http::response(['id' => 'msg_1', 'status' => 'queued'], 202)]);

    raise_alarm('dispute.exceeds_payment', payload: ['customer_email' => 'secret-person@example.test', 'customer_name' => 'Titkos Ödön']);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/messages')
            && $request['to'] === 'ops@example.test'
            && $request['template'] === 'ventpay.operator_alert'
            && $request['v:alert_name'] === 'dispute.exceeds_payment'
            && $request['v:alert_kind'] === 'outbox_alarm'
            && $request['v:mode'] === 'live'
            && $request['v:tenant_id'] === test()->tenant->id
            && str_contains($request['subject'], 'dispute.exceeds_payment')
            && str_starts_with($request->header('Idempotency-Key')[0] ?? '', 'alert:')
            && ! str_contains((string) json_encode($body), 'secret-person')
            && ! str_contains((string) json_encode($body), 'Titkos')
            && ! str_contains((string) json_encode($body), 'vm-test-key');
    });
});

it('ugyanaz a riadó az ablakon belül egyszer megy ki — ugyanarra a bérlőre és világra', function () {
    Queue::fake();

    raise_alarm('payment.refund_contradicted');
    raise_alarm('payment.refund_contradicted', payload: ['payment_id' => 'p-2']);
    raise_alarm('payment.money_after_close');

    Queue::assertPushed(SendOperatorAlert::class, 2);
});

it('óránkénti plafon: a plafon feletti riadó csak naplóba kerül', function () {
    Queue::fake();
    Log::spy();
    config()->set('ventpay.alerts.max_per_hour', 2);

    raise_alarm('payment.outcome_unknown');
    raise_alarm('payment.refund_outcome_unknown');
    raise_alarm('payment.refund_contradicted');

    Queue::assertPushed(SendOperatorAlert::class, 2);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'rate limit')
        && $context['alert'] === 'payment.refund_contradicted')->once();
});

it('üres címmel csak napló: nem kér levelet', function () {
    Queue::fake();
    Log::spy();
    config()->set('ventpay.alerts.email', '');

    raise_alarm('payment.outcome_unknown');

    Queue::assertNothingPushed();
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'VENTPAY_ALERT_EMAIL')
        && $context['alert'] === 'payment.outcome_unknown')->once();
});

it('kikapcsolt ventMaillel csak napló (TODO ventMail)', function (string $setting, mixed $value) {
    Queue::fake();
    config()->set($setting, $value);

    raise_alarm('payment.outcome_unknown');

    Queue::assertNothingPushed();
})->with([
    'VENTMAIL_ENABLED=false' => ['ventpay.family.ventmail_enabled', false],
    'null mailer' => ['ventpay.mail.driver', 'null'],
]);

it('a listán kívüli riadó (pl. fx.rate_stale) nem megy e-mailben — a harang és a napló marad', function () {
    Queue::fake();

    raise_alarm('fx.rate_stale');

    Queue::assertNothingPushed();
});

it('a teszt világ riadója alapból nem megy e-mailben', function () {
    Queue::fake();

    raise_alarm('payment.outcome_unknown', Mode::Test);

    Queue::assertNothingPushed();
});

it('a bukott ütemezett job e-mailt kér — a kivétel osztályával, az üzenete nélkül (#60 b)', function () {
    Http::fake(['mail.example.test/*' => Http::response(['id' => 'msg_2'], 202)]);
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'ventpay:reconcile');

    Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('customer anna@example.test broke it')));

    Http::assertSent(fn (Request $request): bool => $request['v:alert_kind'] === 'scheduled_task_failed'
        && $request['v:alert_name'] === 'ventpay:reconcile'
        && $request['v:reference'] === RuntimeException::class
        && ! str_contains((string) json_encode($request->data()), 'anna@'));
});

it('a ventMail hibája nem töri el a riadót kiváltó állapotváltást', function () {
    Http::fake(['mail.example.test/*' => Http::response(['error' => ['code' => 'invalid']], 422)]);

    raise_alarm('payment.outcome_unknown');

    expect($this->context->runFor($this->tenant->id, fn () => DB::table('outbox_events')->where('name', 'payment.outcome_unknown')->count(), Mode::Live))->toBe(1);
});

it('a plafon miatt el nem küldött riadó nem némítja el az ablakot: a következő előfordulás kimehet', function () {
    Queue::fake();
    config()->set('ventpay.alerts.max_per_hour', 1);

    raise_alarm('payment.outcome_unknown');
    raise_alarm('payment.refund_outcome_unknown');
    RateLimiter::clear('ventpay:operator-alert-mail');
    raise_alarm('payment.refund_outcome_unknown', payload: ['payment_id' => 'p-3']);

    Queue::assertPushed(SendOperatorAlert::class, 2);
});

it('a nem ventpay: ütemezett feladat parancssora nem kerül a levélbe', function () {
    Queue::fake();
    $task = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'ventpay:reconcile');
    $task->description = null;
    $task->command = "'/usr/bin/php' 'artisan' something --token=abc";

    Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('x')));

    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => $job->name === 'unnamed scheduled task');
});
