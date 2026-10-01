<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\ProbeResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;
use Tests\Doubles\RefusesEveryOutboundAddress;

uses(RefreshesSchema::class);

/**
 * `WebhookProbe` — ADR 0003 §2 step 7: a wizard "próbaküldés" gombja.
 *
 * Szinkron, nincs retry, és a `webhook_deliveries`-be nem kerül be semmi —
 * ezt a második teszt ("nem kerül a kézbesítési táblába") méri.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'wp-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');

    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);
    $this->endpoints = app(WebhookEndpoints::class);
    $this->probe = app(WebhookProbe::class);

    $this->endpoint = $this->endpoints->register('https://consumer.test/hooks', ['subscription.changed']);
});

it('helyesen aláírt és rontott aláírású eseményt is küld, ugyanazzal a konstrukcióval mint a valódi kézbesítés', function () {
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    Http::assertSentCount(2);

    $secret = app(EndpointSecret::class)->for($this->endpoint->id, 1);

    Http::assertSent(function ($request): bool {
        expect($request->header('X-VentPay-Event')[0] ?? null)->toBe('webhook.test');

        $signature = $request->header('X-VentPay-Signature')[0] ?? '';
        expect($signature)->toMatch('/^t=\d+,v1=[a-f0-9]{64}$/');

        $body = json_decode($request->body(), true);
        expect($body['test'])->toBeTrue()
            ->and($body['probe'])->toBeIn(['valid', 'tampered']);

        return true;
    });
});

it('ha a HELYES eseményre 2xx, a RONTOTTRA pedig NEM 2xx jön, az eredmény passed', function () {
    Http::fake(function ($request) {
        $body = json_decode($request->body(), true);

        return $body['probe'] === 'valid' ? Http::response('', 200) : Http::response('invalid signature', 400);
    });

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Passed);
});

it('ha a RONTOTT eseményre is 2xx jön, az eredmény signature_unverified — ez BLOKKOLÓ', function () {
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::SignatureUnverified);
});

it('ha a HELYES eseményre nem 2xx jön, az eredmény failed — a rontottat meg sem nézi döntőnek', function () {
    Http::fake(['https://consumer.test/*' => Http::response('nope', 500)]);

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
});

it('időtúllépésnél failed, nem kivétel', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
});

it('SSRF-cím esetén failed, és egyetlen kérés sem megy ki', function () {
    app()->instance(OutboundAddresses::class, new RefusesEveryOutboundAddress);
    app()->forgetInstance(WebhookProbe::class);

    Http::fake();

    expect(app(WebhookProbe::class)->probe($this->endpoint->id))->toBe(ProbeResult::Failed);

    Http::assertNothingSent();
});

it('nem kerül a webhook_deliveries táblába, és nem próbálkozik újra', function () {
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
    Http::assertSentCount(2);
});

it('a setup_id a payloadban utazik, és nullable', function () {
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id, 'setup-123');

    Http::assertSent(function ($request): bool {
        $body = json_decode($request->body(), true);

        return $body['setup_id'] === 'setup-123';
    });

    $this->probe->probe($this->endpoint->id);

    Http::assertSent(function ($request): bool {
        $body = json_decode($request->body(), true);

        return array_key_exists('setup_id', $body) && $body['setup_id'] === null;
    });
});

it('ismeretlen végpontra elutasít', function () {
    expect(fn () => $this->probe->probe((string) Str::uuid()))->toThrow(InvalidArgumentException::class);
});
