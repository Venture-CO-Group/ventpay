<?php

declare(strict_types=1);

use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\GatewayObjectOwner;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U2b review: a világ a feldolgozáson át is megmarad. Az éles titokkal
 * igazolt esemény visszakérdezése az ÉLES világban fut (ott, az éles kulccsal
 * és az éles sorokon), és a főkönyv nem könyvel olyan eseményt, aminek a
 * világa eltér a kötöttől.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
});

it('az esemény visszakérdezése az aláíró titok világában fut', function (bool $livemode, Mode $expected) {
    // Éles eseményt csak bekapcsolt kapcsoló mellett dolgoz fel (#136 b);
    // kikapcsolva várakozik — azt a StripeWebhookTest méri.
    config()->set('ventpay.live.payments', $livemode);
    $seen = null;
    $owners = Mockery::mock(GatewayObjectOwners::class);
    $owners->shouldReceive('find')->andReturn(new GatewayObjectOwner($this->tenant->id, GatewayObjectKind::PaymentIntent));
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('syncFromProvider')->once()->andReturnUsing(function () use (&$seen): void {
        $seen = app(TenantContext::class)->mode();
    });
    app()->instance(GatewayObjectOwners::class, $owners);
    app()->instance(Payments::class, $payments);

    $stored = app(GatewayEvents::class)->record(
        'stripe',
        new GatewayEvent('evt_world_'.($livemode ? 'live' : 'test'), 'payment_intent.succeeded', 'pi_world', '2026-10-14T12:00:00+00:00'),
        '{"id":"evt_world"}',
        $livemode,
    );

    app(GatewayEventProcessor::class)->process((string) $stored?->id);

    expect($seen)->toBe($expected);
})->with([
    'teszt titok' => [false, Mode::Test],
    'éles titok' => [true, Mode::Live],
]);

it('a főkönyv nem könyvel a kötött világtól eltérő eseményt', function () {
    $event = new OutboxEvent('billing_document.finalized', [], (string) Str::uuid(), $this->tenant->id, now()->toIso8601String(), Mode::Live);

    expect(fn () => app(TenantContext::class)->runFor($this->tenant->id, fn () => app(PostLedgerEntries::class)->handle($event), Mode::Test))
        ->toThrow(RuntimeException::class, 'without a matching mode');
});

it('a főkönyv nem könyvel világ nélküli eseményt kötés nélkül', function () {
    $event = new OutboxEvent('billing_document.finalized', [], (string) Str::uuid(), $this->tenant->id, now()->toIso8601String());

    expect(fn () => app(PostLedgerEntries::class)->handle($event))
        ->toThrow(RuntimeException::class, 'without a matching mode');
});
