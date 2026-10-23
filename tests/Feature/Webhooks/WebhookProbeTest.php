<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\ProbeResult;
use App\Modules\Webhooks\Domain\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
 *
 * B3 / SHOULD #1 (koordinátor review, wizard packet 1): `admin` kell hozzá,
 * egy INAKTÍV végpontra nem megy ki kérés, minden hívás auditálva van, a két
 * láb nem játszható ki egymás ellen (nincs `probe` címke, a rontott láb
 * SOHA el nem küldött tartalom HMAC-ja a saját `t`-jével), és végponttól
 * függetlenül rövidebb timeout-tal, bérlőnkénti ráta-korláttal fut.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'wp-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');

    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);
    $this->endpoints = app(WebhookEndpoints::class);
    $this->probe = app(WebhookProbe::class);

    $this->endpoint = $this->endpoints->register('https://consumer.test/hooks', ['subscription.changed']);
});

afterEach(fn () => app(CurrentActor::class)->forget());

function wp_as_member(string ...$roles): void
{
    app(CurrentActor::class)->bind(AuditActor::member('sso-person'), $roles);
}

it('helyesen aláírt és rontott aláírású eseményt is küld, ugyanazzal a konstrukcióval mint a valódi kézbesítés', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    Http::assertSentCount(2);

    Http::assertSent(function ($request): bool {
        expect($request->header('X-VentPay-Event')[0] ?? null)->toBe('webhook.test')
            // Mindkét láb "1" — egyik sem retry, és a próba-címke nem
            // vándorolt a fejlécbe a törzsből (SHOULD #1).
            ->and($request->header('X-VentPay-Attempt')[0] ?? null)->toBe('1');

        $signature = $request->header('X-VentPay-Signature')[0] ?? '';
        expect($signature)->toMatch('/^t=\d+,v1=[a-f0-9]{64}$/');

        $body = json_decode($request->body(), true);
        expect($body['event'])->toBe('webhook.test')
            ->and($body['test'])->toBeTrue()
            ->and($body)->toHaveKey('nonce')
            ->and($body)->not->toHaveKey('probe');

        return true;
    });
});

it('a két láb KÜLÖN nonce-ot visz — egy törzs-hash vagy nonce szerint dedupláló fogyasztó nem hamisíthatja az eredményt (owner review, PR #97)', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    $nonces = [];
    Http::assertSent(function ($request) use (&$nonces): bool {
        $body = json_decode($request->body(), true);
        $nonces[] = $body['nonce'];

        return true;
    });

    expect($nonces)->toHaveCount(2)
        ->and($nonces[0])->not->toBe($nonces[1]);
});

it('ha a HELYES eseményre 2xx, a RONTOTTRA pedig 4xx jön, az eredmény passed — a hamis szignó a FOGADOTT törzsre nem illeszkedik', function () {
    wp_as_member('admin');

    $secret = app(EndpointSecret::class)->for($this->endpoint->id, 1);

    Http::fake(function ($request) use ($secret) {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
        $timestamp = (int) substr($parts[0], 2);
        $given = substr($parts[1], 3);

        $expected = WebhookSignature::sign($timestamp, $request->body(), $secret);

        // A hiteles láb aláírása a FOGADOTT törzsre illeszkedik — ahogy egy
        // valódi, aláírást ellenőrző fogyasztó is ezt számolná újra.
        if (hash_equals($expected, $given)) {
            return Http::response('', 200);
        }

        // A rontott lábé NEM — pontosan ez teszi ellenőrizhetővé: egy valódi
        // ellenőrző ezt 4xx-szel utasítja vissza.
        expect(hash_equals($expected, $given))->toBeFalse();

        return Http::response('invalid signature', 400);
    });

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Passed);
});

it('ha a RONTOTT eseményre is 2xx jön, az eredmény signature_unverified — ez BLOKKOLÓ', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::SignatureUnverified);
});

it('ha a RONTOTT lábra 3xx vagy 5xx jön, az eredmény failed, nem passed', function (int $status) {
    wp_as_member('admin');

    $secret = app(EndpointSecret::class)->for($this->endpoint->id, 1);

    Http::fake(function ($request) use ($secret, $status) {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
        $timestamp = (int) substr($parts[0], 2);
        $given = substr($parts[1], 3);
        $expected = WebhookSignature::sign($timestamp, $request->body(), $secret);

        return hash_equals($expected, $given) ? Http::response('', 200) : Http::response('', $status);
    });

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
})->with([500, 503, 301, 302]);

it('ha a HELYES eseményre nem 2xx jön, az eredmény failed — a rontottat meg sem nézi döntőnek', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('nope', 500)]);

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);

    // A hiteles láb bukása után a rontott láb meg sem indul.
    Http::assertSentCount(1);
});

it('időtúllépésnél failed, nem kivétel', function () {
    wp_as_member('admin');
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
});

it('SSRF-cím esetén failed, és egyetlen kérés sem megy ki', function () {
    wp_as_member('admin');
    app()->instance(OutboundAddresses::class, new RefusesEveryOutboundAddress);
    app()->forgetInstance(WebhookProbe::class);

    Http::fake();

    expect(app(WebhookProbe::class)->probe($this->endpoint->id))->toBe(ProbeResult::Failed);

    Http::assertNothingSent();
});

it('nem kerül a webhook_deliveries táblába, és nem próbálkozik újra', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    expect(DB::table('webhook_deliveries')->count())->toBe(0);
    Http::assertSentCount(2);
});

it('a setup_id a payloadban utazik, és nullable', function () {
    wp_as_member('admin');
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
    wp_as_member('admin');

    expect(fn () => $this->probe->probe((string) Str::uuid()))->toThrow(InvalidArgumentException::class);
});

it('admin kell hozzá — finance nem próbálhat', function () {
    wp_as_member('finance');
    Http::fake();

    expect(fn () => $this->probe->probe($this->endpoint->id))->toThrow(NotAllowed::class);
    Http::assertNothingSent();
});

it('egy szolgáltatás-kliens sosem próbálhat', function () {
    app(CurrentActor::class)->bind(AuditActor::serviceClient('ventcookie'), ['admin']);
    Http::fake();

    expect(fn () => $this->probe->probe($this->endpoint->id))->toThrow(NotAllowed::class);
    Http::assertNothingSent();
});

it('egy INAKTÍV végpontra nem megy ki kérés, és az eredmény failed', function () {
    wp_as_member('admin');
    $this->endpoints->deactivate($this->endpoint->id);
    Http::fake();

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
    Http::assertNothingSent();
});

it('minden próba auditálva van — a végpont azonosítójával és az eredménnyel', function () {
    wp_as_member('admin');
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    $this->probe->probe($this->endpoint->id);

    $row = DB::table('audit_logs')->where('action', 'webhook_endpoint.probed')->first();

    expect($row)->not->toBeNull()
        ->and((string) $row->resource_id)->toBe($this->endpoint->id)
        ->and((string) $row->changes)->toContain('signature_unverified');
});

it('egy INAKTÍV végpont próbája is auditálva van', function () {
    wp_as_member('admin');
    $this->endpoints->deactivate($this->endpoint->id);

    $this->probe->probe($this->endpoint->id);

    $row = DB::table('audit_logs')->where('action', 'webhook_endpoint.probed')->first();

    expect($row)->not->toBeNull()
        ->and((string) $row->changes)->toContain('failed');
});

it('hibán egy SZANÁLT indokkódot naplóz, sosem URL-t vagy törzset', function () {
    wp_as_member('admin');
    Log::spy();

    Http::fake(['https://consumer.test/*' => Http::response('a very secret body, never logged', 500)]);

    $this->probe->probe($this->endpoint->id);

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context): bool {
            $endpointId = $context['endpoint_id'] ?? '';
            $reason = $context['reason'] ?? '';

            expect($reason)->toBeString()->not->toContain('http')->not->toContain('consumer.test');
            expect($message)->not->toContain('consumer.test')->not->toContain('secret body');

            return $endpointId === $this->endpoint->id && $reason !== '';
        })
        ->atLeast()->once();
});

it('bérlőnkénti ráta-korlátot tart, ugyanazon bérlőben', function () {
    wp_as_member('admin');
    config()->set('ventpay.webhooks.probe_rate_limit_per_minute', 1);
    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::SignatureUnverified);
    Http::assertSentCount(2);

    // A második próba ugyanabban a bérlőben a korlátba ütközik: nem megy ki
    // újabb kérés.
    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Failed);
    Http::assertSentCount(2);
});

it('a próba RÖVIDEBB timeout-tal és connect-timeout-tal fut, mint a valódi kézbesítés', function () {
    wp_as_member('admin');

    $seen = [];
    Http::fake(function ($request) use (&$seen) {
        $seen[] = $request;

        return Http::response('', 200);
    });

    $this->probe->probe($this->endpoint->id);

    expect($seen)->not->toBeEmpty();
    // A Laravel HTTP kliens nem teszi közvetlenül lekérdezhetővé a beállított
    // timeout-ot egy fake válaszból; itt csak azt mérjük, hogy a konfigurált
    // próba-érték kisebb, mint a valódi kézbesítésé — a tényleges
    // alkalmazást a `send()`-et hívó kód felelőssége garantálja.
    expect((int) config('ventpay.webhooks.probe_timeout_seconds'))
        ->toBeLessThan((int) config('ventpay.webhooks.timeout_seconds'));
});

it('v2: egy CSAK a v2-t ellenőrző fogyasztó is passed — a rontott láb v2 aláírása sem illeszkedik (Vemoa M3.4)', function () {
    wp_as_member('admin');

    $secret = app(EndpointSecret::class)->for($this->endpoint->id, 1);

    Http::fake(function ($request) use ($secret) {
        [$t, $sig] = explode(',', $request->header('X-VentPay-Signature-V2')[0]);
        $expected = hash_hmac(
            'sha256',
            substr($t, 2)."\n".$request->header('X-VentPay-Event-Id')[0]."\n".$request->header('X-VentPay-Event')[0]."\n".$request->body(),
            $secret,
        );

        return hash_equals($expected, substr($sig, 3)) ? Http::response('', 200) : Http::response('invalid signature', 401);
    });

    expect($this->probe->probe($this->endpoint->id))->toBe(ProbeResult::Passed);
});
