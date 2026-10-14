<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\BindSessionTenant;
use App\Modules\Billing\Application\BillTenantNow;
use App\Modules\Dunning\Application\ApplyDisputeLost;
use App\Modules\Invoicing\Application\CorrectFiscalDocument;
use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Platform\Application\Mail\SendVentMailMessage;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Webhooks\Application\DeliverWebhook;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U2b (ADR 0004 §7): a parancsok módja. A SWEEP (számlázás, dunning) minden
 * kiszolgált világon végigmegy — teszt mindig, éles csak PAYMENTS_LIVE
 * mellett —, a kézbesítés mindkettőn; egy nevesített rekordon dolgozó
 * operátori parancs egy világban, és éles mellett meg kell mondani, melyikben.
 */
beforeEach(function () {
    Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
});

it('kikapcsolt PAYMENTS_LIVE mellett a sweep csak a teszt világot járja', function () {
    config()->set('ventpay.live.payments', false);

    $this->artisan('ventpay:run-dunning')
        ->expectsOutputToContain('alpha: 0 attempt(s)')
        ->doesntExpectOutputToContain('alpha (live)')
        ->assertSuccessful();
});

it('bekapcsolt PAYMENTS_LIVE mellett a sweep mindkét világot járja', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:run-dunning')
        ->expectsOutputToContain('alpha: 0 attempt(s)')
        ->expectsOutputToContain('alpha (live): 0 attempt(s)')
        ->assertSuccessful();
});

it('a --mode egy világra szűkít', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:run-dunning', ['--mode' => 'live'])
        ->expectsOutputToContain('alpha (live): 0 attempt(s)')
        ->doesntExpectOutputToContain('alpha: 0 attempt(s)')
        ->assertSuccessful();
});

it('a kézbesítés kikapcsolt PAYMENTS_LIVE mellett is mindkét világot üríti', function () {
    // Ami már megíródott, annak a kézbesítése nem állhat meg a kapcsolón.
    config()->set('ventpay.live.payments', false);
    $modes = [];

    app()->instance(WebhookSender::class, new class($modes) implements WebhookSender
    {
        public function __construct(private array &$modes) {}

        public function fanOut(string $eventName, array $payload, string $eventId): int
        {
            return 0;
        }

        public function deliverDue(?int $batch = null): int
        {
            $this->modes[] = app(TenantContext::class)->mode();

            return 0;
        }
    });

    $this->artisan('ventpay:deliver-webhooks')->assertSuccessful();

    expect($modes)->toBe([Mode::Test, Mode::Live]);
});

it('ismeretlen --mode hangos hiba', function () {
    expect(fn () => $this->artisan('ventpay:run-dunning', ['--mode' => 'élő'])->run())
        ->toThrow(InvalidArgumentException::class, "--mode must be 'test' or 'live'");
});

it('operátori parancs éles mellett --mode nélkül nem indul', function () {
    config()->set('ventpay.live.payments', true);
    $tenant = Tenant::query()->where('slug', 'alpha')->value('id');

    expect(fn () => $this->artisan('ventpay:reverse-vat', ['tenant' => $tenant])->run())
        ->toThrow(InvalidArgumentException::class, '--mode=test or --mode=live');
});

it('operátori parancs kikapcsolt PAYMENTS_LIVE mellett éles módban nem ír', function () {
    config()->set('ventpay.live.payments', false);
    $tenant = Tenant::query()->where('slug', 'alpha')->value('id');

    expect(fn () => $this->artisan('ventpay:reverse-vat', ['tenant' => $tenant, '--mode' => 'live'])->run())
        ->toThrow(LiveModeUnavailable::class);
});

it('operátori parancs kikapcsolt PAYMENTS_LIVE mellett alapból a teszt világban dolgozik', function () {
    config()->set('ventpay.live.payments', false);
    $tenant = Tenant::query()->where('slug', 'alpha')->value('id');

    $this->artisan('ventpay:reverse-vat', ['tenant' => $tenant])->assertSuccessful();
});

it('a főkönyv-export alapból az éles világot írja, a teszt világot jelölt fájlba', function () {
    $dir = storage_path('framework/testing/ledger-export-'.Str::random(8));

    try {
        $this->artisan('ventpay:export-ledger', ['--month' => '2026-09', '--dir' => $dir])->assertSuccessful();
        $this->artisan('ventpay:export-ledger', ['--month' => '2026-09', '--dir' => $dir, '--mode' => 'test'])->assertSuccessful();

        expect(file_exists("{$dir}/ventpay-ledger-2026-09.csv"))->toBeTrue()
            ->and(file_exists("{$dir}/ventpay-ledger-test-2026-09.csv"))->toBeTrue();
    } finally {
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }
});

it('a jobok a módot magukkal viszik: mód nélkül nem példányosíthatók', function () {
    foreach ([
        SendVentMailMessage::class,
        ApplyDisputeLost::class,
        IssueFiscalDocument::class,
        CorrectFiscalDocument::class,
        DeliverWebhook::class,
        BillTenantNow::class,
    ] as $job) {
        $mode = collect((new ReflectionMethod($job, '__construct'))->getParameters())
            ->first(fn (ReflectionParameter $p): bool => $p->getName() === 'mode');

        expect($mode)->not->toBeNull("{$job}: nincs mode paraméter")
            ->and($mode->isOptional())->toBeFalse("{$job}: a mode opcionális")
            ->and((string) $mode->getType())->toBe(Mode::class);
    }
});

it('az outbox relay mindkét világot üríti, és az eseményen ott a mód', function () {
    $tenant = (string) Tenant::query()->where('slug', 'alpha')->value('id');
    $context = app(TenantContext::class);
    $seen = [];

    Event::listen(function (OutboxEvent $event) use (&$seen): void {
        $seen[] = [$event->name, $event->mode];
    });

    foreach (Mode::cases() as $mode) {
        $context->runFor($tenant, fn () => app(Outbox::class)->record(
            new OutboxEvent('probe.'.$mode->value, ['x' => 1]),
        ), $mode);
    }

    config()->set('ventpay.live.payments', false);
    app(RelayOutbox::class)->handle();

    expect($seen)->toEqualCanonicalizing([['probe.test', Mode::Test], ['probe.live', Mode::Live]]);
});

it('a sweep kikapcsolt PAYMENTS_LIVE mellett --mode=live-ra sem ír az éles világba (review)', function () {
    config()->set('ventpay.live.payments', false);

    expect(fn () => $this->artisan('ventpay:run-dunning', ['--mode' => 'live'])->run())
        ->toThrow(LiveModeUnavailable::class);
});

it('az admin a tárolt éles módban kikapcsolt PAYMENTS_LIVE mellett olvashat, de nem írhat (review)', function () {
    config()->set('ventpay.live.payments', false);
    $tenant = (string) Tenant::query()->where('slug', 'alpha')->value('id');
    $middleware = app(BindSessionTenant::class);
    $seen = null;

    $request = fn (string $method): Request => tap(Request::create('/admin/probe', $method), function ($r) use ($tenant): void {
        $session = app('session')->driver('array');
        $session->put(AdminScope::SESSION_KEY, $tenant);
        $session->put(AdminScope::MODE_SESSION_KEY, 'live');
        $r->setLaravelSession($session);
        app()->instance('request', $r);
        session()->put(AdminScope::SESSION_KEY, $tenant);
        session()->put(AdminScope::MODE_SESSION_KEY, 'live');
    });

    $middleware->handle($request('GET'), function () use (&$seen) {
        $seen = app(TenantContext::class)->mode();

        return response('ok');
    });

    expect($seen)->toBe(Mode::Live)
        ->and(fn () => $middleware->handle($request('POST'), fn () => response('ok')))->toThrow(LiveModeUnavailable::class);
});
