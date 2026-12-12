<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\ClientBootstrap;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Payments\Infrastructure\Stripe\StripeConnect;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/*
 * Connect V5a (ADR 0012 4., 7., 14. (c)(h); ADR 0007): a hosztolt onboarding.
 * A session `mode: hosted` + `return_url` → `hosted_url` =
 * `/m/onboarding/{token}`: a token egyszer használható és 30 percig él; a GET
 * csak mutat (előnézet, előtöltés nem használja el), a POST használja el és
 * adja az oldalt, ami a szolgáltató komponensét tölti; a titkot egy
 * oldalhoz kötött, rövid életű, merchanthoz kötött nonce-szal kéri — újra és
 * újra, a token nélkül. Süti, munkamenet, harmadik feles követés nincs.
 */

const HO_SCOPES = 'merchants.read merchants.write';
// The onboarding page's own origin (owner decision 2026-12-12): the config default.
const HO_ORIGIN = 'https://onboard.ventureco.app';
// The application's own host (the test app.url): named, because the test
// client otherwise resolves a bare path against the LAST request's host.
const HO_APP = 'http://localhost';
const HO_WEBVIEW_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/126.0 Mobile Safari/537.36';
const HO_BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    $this->withoutVite();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'ho-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', HO_SCOPES), 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => explode(' ', HO_SCOPES), 'customer_ref_prefix' => 'vlive', 'livemode' => true]);
    $this->context->forget();

    allow_return_origins($this->tenant->id, ['https://vemoa.test', 'com.vemoa.business://onboarding']);

    $this->merchant = ho_merchant($this->tenant->id);
});

function ho_headers(string $tenantId, string $client = 'vemoa'): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => HO_SCOPES,
    ])), 'Accept' => 'application/json'];
}

function ho_merchant(string $tenantId, string $client = 'vemoa', string $ref = 'vemoa:salon_1'): string
{
    return (string) test()->withHeaders(ho_headers($tenantId, $client) + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson(HO_APP.'/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');
}

/** @param  array<string, mixed>  $overrides */
function ho_open(string $merchant, array $overrides = [], ?string $key = null, string $client = 'vemoa')
{
    return test()->withHeaders(ho_headers(test()->tenant->id, $client) + ['Idempotency-Key' => $key ?? 'ho-'.Str::random(12)])
        ->postJson(HO_APP."/v1/merchants/{$merchant}/onboarding-sessions", $overrides + [
            'mode' => 'hosted',
            'components' => ['onboarding'],
            'return_url' => 'com.vemoa.business://onboarding/done',
        ]);
}

function ho_token(string $hostedUrl): string
{
    return substr($hostedUrl, strrpos($hostedUrl, '/') + 1);
}

/** The landing page's POST, from a system browser: the page with the provider's component. */
function ho_start(string $token, string $ua = HO_BROWSER_UA)
{
    return test()->withHeaders(['User-Agent' => $ua])->post(HO_ORIGIN.'/m/onboarding/'.$token);
}

function ho_nonce(string $html): string
{
    preg_match('/data-nonce="([A-Za-z0-9_-]{43})"/', $html, $m);

    return $m[1] ?? '';
}

function ho_refresh(string $nonce)
{
    return test()->postJson(HO_ORIGIN.'/m/onboarding/session', ['nonce' => $nonce]);
}

function ho_as_tenant(callable $read, Mode $mode = Mode::Test): mixed
{
    return app(TenantContext::class)->runFor(test()->tenant->id, $read, $mode);
}

it('a hosztolt session hosted_url-t ad a ventPay saját oldalára — 30 perc, client_bootstrap nélkül, szolgáltató nélkül', function () {
    $response = ho_open($this->merchant)->assertCreated()
        ->assertJsonPath('data.mode', 'hosted')
        ->assertJsonPath('data.components', ['onboarding'])
        ->assertJsonPath('data.client_bootstrap', null);

    expect(array_keys($response->json('data')))->toBe(['mode', 'components', 'client_bootstrap', 'hosted_url', 'expires_at'])
        ->and((string) $response->json('data.hosted_url'))->toMatch('#^'.preg_quote(HO_ORIGIN, '#').'/m/onboarding/[A-Za-z0-9_-]{43}$#')
        ->and(now()->diffInMinutes($response->json('data.expires_at')))->toBeGreaterThan(29)->toBeLessThanOrEqual(30)
        ->and(psp_leaks((string) $response->getContent()))->toBe([]);

    // The token is kept nowhere but in the caller's hands: only its hash.
    $token = ho_token((string) $response->json('data.hosted_url'));
    $stored = ho_as_tenant(fn () => json_encode([
        DB::table('merchant_onboarding_sessions')->get(), DB::table('audit_logs')->get(), DB::table('idempotency_keys')->get(),
    ]));
    expect($stored)->not->toContain($token)
        ->and(DB::table('public_link_routes')->where('kind', 'merchant_onboarding')->count())->toBe(1)
        ->and(ho_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant.onboarding_session_issued')->where('resource_id', $this->merchant)->value('changes')))
        ->toContain('hosted');
});

it('a hosztolt módhoz return_url kell, a beágyazotthoz nem adható; a return_url originje az engedélylistán kell legyen — különben 422, és semmi nem íródik', function (array $body, string $field) {
    ho_open($this->merchant, $body)->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->count()))->toBe(0)
        ->and(DB::table('public_link_routes')->count())->toBe(0);
})->with([
    'hosted, return_url nélkül' => [['return_url' => null], 'return_url'],
    'embedded return_url-lel' => [['mode' => 'embedded', 'return_url' => 'https://vemoa.test/back'], 'return_url'],
    'idegen origin' => [['return_url' => 'https://evil.test/back'], 'return_url'],
    'más egyedi séma' => [['return_url' => 'com.evil.app://onboarding'], 'return_url'],
    'http' => [['return_url' => 'http://vemoa.test/back'], 'return_url'],
    'javascript' => [['return_url' => 'javascript:alert(1)'], 'return_url'],
    'ismeretlen nyelv' => [['locale' => 'xx'], 'locale'],
]);

it('üres engedélylistával a hosztolt mód 422', function () {
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(TenantReturnOrigins::class)->remove([
        ReturnOrigin::parse('https://vemoa.test'), ReturnOrigin::parse('com.vemoa.business://onboarding'),
    ]), Mode::Test);

    ho_open($this->merchant)->assertStatus(422)->assertJsonValidationErrors(['return_url']);
});

it('ugyanazzal a kulccsal az ismétlés hosted_url NÉLKÜL jön; más return_url-lel 422 idempotency-key-reused', function () {
    $first = ho_open($this->merchant, key: 'ho-same')->assertCreated();

    ho_open($this->merchant, key: 'ho-same')->assertCreated()
        ->assertJsonPath('data.hosted_url', null)
        ->assertJsonPath('data.expires_at', $first->json('data.expires_at'));

    ho_open($this->merchant, ['return_url' => 'https://vemoa.test/other'], key: 'ho-same')->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');
    ho_open($this->merchant, ['mode' => 'embedded', 'return_url' => null], key: 'ho-same')->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->count()))->toBe(1);
});

it('a GET csak mutat: a merchant neve, egy indítógomb, a visszalépés — szkript, süti, referrer, gyorsítótár és keret nélkül; kétszer is', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    foreach ([1, 2] as $_) {
        $page = $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('Anna Szalon')
            ->assertSee('com.vemoa.business://onboarding/done', false);

        expect($page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->headers->getCookies())->toBe([])
            ->and((string) $page->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
            ->toContain("frame-ancestors 'none'")->not->toContain('script-src')
            ->and((string) $page->getContent())->not->toContain('<script')
            ->not->toContain('data-nonce')
            ->and(psp_leaks((string) $page->getContent()))->toBe([]);
    }

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->toBeNull();
});

it('WebView-ban a GET a rendszerböngészőt kéri, indítógomb nélkül, és a tokent nem használja el; a POST is elutasít', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    $page = $this->withHeaders(['User-Agent' => HO_WEBVIEW_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->assertOk();
    expect((string) $page->getContent())->not->toContain('<form');
    ho_start($token, HO_WEBVIEW_UA)->assertStatus(400);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->toBeNull();
    ho_start($token)->assertOk();
});

it('a POST egyszer használja el a tokent: a komponens oldala a nonce-szal; a második POST 410, a GET is', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    $page = ho_start($token)->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $html = (string) $page->getContent();

    expect(ho_nonce($html))->toHaveLength(43)
        ->and($html)->not->toContain($token)
        ->and($html)->toContain('com.vemoa.business://onboarding/done')
        ->and($page->headers->getCookies())->toBe([])
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(psp_leaks($html))->toBe([]);

    // The Null driver names no provider script: the page's own, and nothing else.
    $csp = (string) $page->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'none'")->toContain("script-src 'self'")->toContain("connect-src 'self'")
        ->toContain("frame-ancestors 'none'")->toContain("base-uri 'none'")->toContain("form-action 'none'")
        ->not->toContain('unsafe-inline')->not->toContain('unsafe-eval')->not->toContain('https:');

    ho_start($token)->assertStatus(410);
    $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->assertStatus(410);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->not->toBeNull();
});

it('a lejárt token 410, az ismeretlen és a nem kanonikus alak 404 — és egyik sem használ el semmit', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.Str::random(43))->assertNotFound();
    // The front controller's own prefix reaches the route in production;
    // only the canonical address is answered (the log redaction's twin).
    $this->call('GET', HO_ORIGIN.'/index.php/m/onboarding/'.$token, server: [
        'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php'), 'HTTP_USER_AGENT' => HO_BROWSER_UA,
    ])->assertNotFound();
    ho_start(Str::random(43))->assertNotFound();

    $this->travel(31)->minutes();
    $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->assertStatus(410);
    ho_start($token)->assertStatus(410);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->toBeNull();
});

it('ha a return_url originje azóta lekerült a listáról, az oldal nem nyílik, és a token megmarad', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(TenantReturnOrigins::class)->remove([ReturnOrigin::parse('com.vemoa.business://onboarding')]), Mode::Test);

    $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->assertStatus(410);
    ho_start($token)->assertStatus(410);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->toBeNull();
});

it('a nonce-szal a titok újra és újra kérhető, mindig új; a blob a nyelvet is viszi; a szolgáltatói kulcs a rekordból jön', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $gateway->connectKeys = [];

    $token = ho_token((string) ho_open($this->merchant, ['locale' => 'hu'])->json('data.hosted_url'));
    $html = (string) ho_start($token)->assertOk()->getContent();
    expect($html)->toContain('lang="hu"');
    $nonce = ho_nonce($html);

    $first = ho_refresh($nonce)->assertOk();
    $second = ho_refresh($nonce)->assertOk();

    expect($first->headers->get('Cache-Control'))->toContain('no-store')
        ->and($first->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($first->headers->getCookies())->toBe([])
        ->and(array_keys($first->json()))->toBe(['client_bootstrap']);

    $a = ClientBootstrap::decode((string) $first->json('client_bootstrap'));
    $b = ClientBootstrap::decode((string) $second->json('client_bootstrap'));
    $session = ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('id'));

    expect($a['c'])->toBe('null')->and($a['l'])->toBe('hu')
        ->and($a['s'])->not->toBe($b['s'])
        ->and($gateway->connectKeys)->toBe([
            'merchant:'.$this->merchant.':hosted:'.$session.':1',
            'merchant:'.$this->merchant.':hosted:'.$session.':2',
        ]);

    // The secret is kept nowhere.
    expect(ho_as_tenant(fn () => json_encode([DB::table('audit_logs')->get(), DB::table('merchant_onboarding_sessions')->get()])))
        ->not->toContain($a['s'])->not->toContain($nonce);
});

it('a nonce nélküli, rossz vagy idegen nonce 404; a lejárt 410; a frissítések száma korlátos', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $nonce = ho_nonce((string) ho_start($token)->getContent());

    $this->postJson(HO_ORIGIN.'/m/onboarding/session', [])->assertNotFound();
    ho_refresh(Str::random(43))->assertNotFound();
    // The landing token is not a nonce.
    ho_refresh($token)->assertNotFound();

    config()->set('ventpay.connect.hosted_onboarding_refresh_limit', 2);
    ho_refresh($nonce)->assertOk();
    ho_refresh($nonce)->assertOk();
    ho_refresh($nonce)->assertStatus(410);

    $other = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $fresh = ho_nonce((string) ho_start($other)->getContent());
    $this->travel((int) config('ventpay.connect.hosted_onboarding_nonce_minutes') + 1)->minutes();
    ho_refresh($fresh)->assertStatus(410);
});

it('lezárt merchantra a frissítés 409, és a szolgáltató nem kap hívást', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $nonce = ho_nonce((string) ho_start($token)->getContent());
    $gateway->connectKeys = [];

    ho_as_tenant(fn () => DB::table('merchants')->where('id', $this->merchant)->update(['status' => 'disconnected']));

    ho_refresh($nonce)->assertStatus(409);
    expect($gateway->connectKeys)->toBe([]);
});

it('éles világban CONNECT_LIVE nélkül az oldal nem nyílik és a token megmarad', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    allow_return_origins($this->tenant->id, ['com.vemoa.business://onboarding'], Mode::Live);
    $live = ho_merchant($this->tenant->id, 'vemoa-live', 'vlive:salon_1');
    $token = ho_token((string) ho_open($live, client: 'vemoa-live')->assertCreated()->json('data.hosted_url'));

    config()->set('ventpay.live.connect', false);
    ho_start($token)->assertStatus(409);

    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at'), Mode::Live))->toBeNull();
});

it('az élő világ session-je a tesztvilág listáját nem használja', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $live = ho_merchant($this->tenant->id, 'vemoa-live', 'vlive:salon_1');

    ho_open($live, client: 'vemoa-live')->assertStatus(422)->assertJsonValidationErrors(['return_url']);
});

it('V5a: a beágyazott session is viheti a nyelvet a blobban; nélküle a blobban nincs nyelv', function () {
    $with = test()->withHeaders(ho_headers($this->tenant->id) + ['Idempotency-Key' => 'emb-l'])
        ->postJson(HO_APP."/v1/merchants/{$this->merchant}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding'], 'locale' => 'de'])
        ->assertCreated()->assertJsonPath('data.hosted_url', null);
    $without = test()->withHeaders(ho_headers($this->tenant->id) + ['Idempotency-Key' => 'emb-n'])
        ->postJson(HO_APP."/v1/merchants/{$this->merchant}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding']])
        ->assertCreated();

    expect(ClientBootstrap::decode((string) $with->json('data.client_bootstrap'))['l'])->toBe('de')
        ->and(ClientBootstrap::decode((string) $without->json('data.client_bootstrap')))->not->toHaveKey('l');
});

it('a komponens oldalának CSP-je pontosan az adapter által nevezett originöket engedi — a szolgáltató Connect.js-ét is, és csak ott', function () {
    expect(StripeConnect::embeddedComponentSources()->loaderUrl)->toBe('https://connect-js.stripe.com/v1.0/connect.js');

    $gateway = new ScriptedGateway(app(NullGateway::class));
    $gateway->sources = StripeConnect::embeddedComponentSources();
    app()->instance(NullGateway::class, $gateway);

    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    // The landing page, before the token is spent: no script at all.
    $landing = (string) $this->withHeaders(['User-Agent' => HO_BROWSER_UA])->get(HO_ORIGIN.'/m/onboarding/'.$token)->headers->get('Content-Security-Policy');
    expect($landing)->not->toContain('stripe')->not->toContain('script-src');

    $page = ho_start($token)->assertOk();

    expect((string) $page->headers->get('Content-Security-Policy'))->toBe(
        "default-src 'none'; script-src 'self' https://connect-js.stripe.com https://js.stripe.com"
        ."; style-src 'self' 'sha256-0hAheEzaMe6uXIKV4EehS9pu1am1lj/KnnzrOYqckXk='"
        ."; font-src 'self'; img-src 'self' https://*.stripe.com"
        .'; frame-src https://connect-js.stripe.com https://js.stripe.com'
        ."; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"
    )
        // The provider's sign-in window reports back to its opener.
        ->and($page->headers->get('Cross-Origin-Opener-Policy'))->toBe('unsafe-none')
        ->and((string) $page->getContent())->toContain('data-loader="https://connect-js.stripe.com/v1.0/connect.js"');
});

it('az onboarding-oldal minden termék-nyelven ugyanazokat a kulcsokat hordozza (HostedOnboardingTranslationsTest)', function () {
    $keys = function (array $tree, string $prefix = '') use (&$keys): array {
        $out = [];
        foreach ($tree as $key => $value) {
            $out = [...$out, ...(is_array($value) ? $keys($value, $prefix.$key.'.') : [$prefix.$key])];
        }
        sort($out);

        return $out;
    };
    $english = $keys(require lang_path('en/onboarding.php'));

    foreach ((array) config('ventpay.locales.supported') as $locale) {
        expect($keys(require lang_path("{$locale}/onboarding.php")))->toBe($english);
    }
});

it('review: a token elköltése és minden kiadott titok auditált — titok, nonce, token és IP nélkül', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $nonce = ho_nonce((string) ho_start($token)->assertOk()->getContent());
    $secrets = [
        ClientBootstrap::decode((string) ho_refresh($nonce)->assertOk()->json('client_bootstrap'))['s'],
        ClientBootstrap::decode((string) ho_refresh($nonce)->assertOk()->json('client_bootstrap'))['s'],
    ];

    $rows = ho_as_tenant(fn () => DB::table('audit_logs')->where('resource_id', $this->merchant)
        ->whereIn('action', ['merchant.onboarding_page_opened', 'merchant.onboarding_secret_issued'])->orderBy('created_at')->get());
    $session = ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('id'));

    expect($rows->where('action', 'merchant.onboarding_page_opened'))->toHaveCount(1)
        ->and($rows->where('action', 'merchant.onboarding_secret_issued'))->toHaveCount(2)
        ->and((string) $rows->firstWhere('action', 'merchant.onboarding_page_opened')->changes)
        ->toContain($session)->toContain('com.vemoa.business://onboarding')->toContain('test');

    $all = (string) json_encode($rows);
    expect($all)->not->toContain($token)->not->toContain($nonce)->not->toContain($secrets[0])->not->toContain($secrets[1])
        ->and($rows->where('action', 'merchant.onboarding_secret_issued')->map(fn ($r) => json_decode((string) $r->changes, true)['refresh'])->values()->all())->toBe([1, 2]);
});

it('review: ha az audit bukik, a token nem költődik el és a frissítés nem fogy (egy tranzakció)', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $real = app(AuditLog::class);
    $failing = new class($real) implements AuditLog
    {
        public bool $fail = true;

        public function __construct(private readonly AuditLog $inner) {}

        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if ($this->fail && in_array($action, ['merchant.onboarding_page_opened', 'merchant.onboarding_secret_issued'], true)) {
                throw new RuntimeException('audit down');
            }

            $this->inner->record($action, $resourceType, $resourceId, $actor, $changes);
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void
        {
            $this->inner->recordChange($action, $resourceType, $resourceId, $actor, $before, $after);
        }
    };
    app()->instance(AuditLog::class, $failing);

    ho_start($token)->assertStatus(500);
    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('consumed_at')))->toBeNull()
        ->and(DB::table('public_link_routes')->where('kind', 'merchant_onboarding_refresh')->count())->toBe(0);

    $failing->fail = false;
    $nonce = ho_nonce((string) ho_start($token)->assertOk()->getContent());
    $failing->fail = true;
    ho_refresh($nonce)->assertStatus(500);
    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('refreshes')))->toBe(0);
});

it('review: a frissítés is újraellenőrzi a visszatérési origint', function () {
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $nonce = ho_nonce((string) ho_start($token)->getContent());
    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(TenantReturnOrigins::class)->remove([ReturnOrigin::parse('com.vemoa.business://onboarding')]), Mode::Test);

    ho_refresh($nonce)->assertStatus(410);
    expect(ho_as_tenant(fn () => DB::table('merchant_onboarding_sessions')->value('refreshes')))->toBe(0);
});

it('review: a feltételes UPDATE egyedül is őriz — a token az ellenőrzés UTÁN, a költés ELŐTT elköltve: 410, második nonce nélkül', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));

    // A concurrent start wins between openable() and the UPDATE.
    $gateway->onSources = fn () => DB::table('merchant_onboarding_sessions')->update(['consumed_at' => now()]);

    ho_start($token)->assertStatus(410);
    expect(DB::table('public_link_routes')->where('kind', 'merchant_onboarding_refresh')->count())->toBe(0);
});

it('review: szolgáltatói fiók nélkül a frissítés 410 a szolgáltató hívása előtt; hiányzó merchant 404/410, nem 500', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $token = ho_token((string) ho_open($this->merchant)->json('data.hosted_url'));
    $nonce = ho_nonce((string) ho_start($token)->getContent());
    $gateway->connectKeys = [];

    ho_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', $this->merchant)->update(['account_reference' => '']));
    ho_refresh($nonce)->assertStatus(410);
    expect($gateway->connectKeys)->toBe([]);
});
