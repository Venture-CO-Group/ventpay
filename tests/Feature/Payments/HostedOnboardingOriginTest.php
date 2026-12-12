<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Tulajdonosi döntés, 2026-12-12 (ADR 0012 4., 7.): a hosztolt onboarding
 * SAJÁT originen él (alapból `onboard.ventureco.app`), a fő hoszt
 * (`pay.ventureco.app`, az admin originje) szolgáltatói szkriptet soha nem
 * tölt. A fő hoszton a /m/onboarding 404; az onboarding-hoszton minden más
 * 404; az onboarding-hoszt sütit nem állít; a munkamenet-süti hoszthoz kötött.
 */
const HOO_ORIGIN = 'https://onboard.ventureco.app';
const HOO_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    $this->withoutVite();
    $this->tenant = Tenant::create(['slug' => 'hoo-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($this->tenant->id, fn () => active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'vemoa',
    ]), Mode::Test);
    allow_return_origins($this->tenant->id, ['com.vemoa.business://onboarding']);
});

function hoo_headers(string $tenantId): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.read merchants.write',
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'k-'.Str::random(12)];
}

function hoo_hosted_url(string $tenantId): string
{
    $merchant = (string) test()->withHeaders(hoo_headers($tenantId))->postJson('http://localhost/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
        'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
        'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');

    return (string) test()->withHeaders(hoo_headers($tenantId))->postJson("http://localhost/v1/merchants/{$merchant}/onboarding-sessions", [
        'mode' => 'hosted', 'components' => ['onboarding'], 'return_url' => 'com.vemoa.business://onboarding/done',
    ])->assertCreated()->json('data.hosted_url');
}

function hoo_no_cookie(TestResponse $response): TestResponse
{
    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();

    return $response;
}

it('a hosted_url a beállított onboarding-originre mutat, nem az app.url-re', function () {
    config()->set('ventpay.connect.hosted_onboarding_url', 'https://onboard.example.test/');

    expect(hoo_hosted_url($this->tenant->id))->toMatch('#^https://onboard\.example\.test/m/onboarding/[A-Za-z0-9_-]{43}$#');
});

it('a fő hoszton a /m/onboarding minden útvonala 404 — az admin originjén szolgáltatói szkript soha', function () {
    $url = hoo_hosted_url($this->tenant->id);
    $path = (string) parse_url($url, PHP_URL_PATH);

    $this->withHeaders(['User-Agent' => HOO_UA])->get('http://localhost'.$path)->assertNotFound();
    $this->withHeaders(['User-Agent' => HOO_UA])->post('http://localhost'.$path)->assertNotFound();
    $this->postJson('http://localhost/m/onboarding/session', ['nonce' => Str::random(43)])->assertNotFound();
    $this->withHeaders(['User-Agent' => HOO_UA])->get('https://pay.ventureco.app'.$path)->assertNotFound();

    // ...and the onboarding host answers the same link.
    $this->withHeaders(['User-Agent' => HOO_UA])->get($url)->assertOk();
});

it('az onboarding-hoszton minden más útvonal 404 — admin, /v1, /m/pay, /r, webhookok, a gyökér', function (string $method, string $path) {
    hoo_no_cookie($this->call($method, HOO_ORIGIN.$path))->assertNotFound();
})->with([
    ['GET', '/'],
    ['GET', '/admin'],
    ['GET', '/admin/login'],
    ['GET', '/v1/merchants'],
    ['POST', '/v1/merchants'],
    ['GET', '/m/pay/done'],
    ['GET', '/m/pay/'.str_repeat('a', 43)],
    ['GET', '/r/'.str_repeat('a', 43)],
    ['POST', '/webhooks/stripe'],
    ['GET', '/up'],
]);

it('az onboarding-hoszt sütit nem állít: landing, indítás, frissítés, ismeretlen token', function () {
    $url = hoo_hosted_url($this->tenant->id);

    hoo_no_cookie($this->withHeaders(['User-Agent' => HOO_UA])->get($url))->assertOk();
    $page = hoo_no_cookie($this->withHeaders(['User-Agent' => HOO_UA])->post($url))->assertOk();
    preg_match('/data-nonce="([A-Za-z0-9_-]{43})"/', (string) $page->getContent(), $m);
    hoo_no_cookie($this->postJson(HOO_ORIGIN.'/m/onboarding/session', ['nonce' => $m[1]]))->assertOk();
    hoo_no_cookie($this->withHeaders(['User-Agent' => HOO_UA])->get(HOO_ORIGIN.'/m/onboarding/'.Str::random(43)))->assertNotFound();
});

it('a munkamenet-süti hoszthoz kötött: SESSION_DOMAIN alapból üres, a fő hoszt sütije Domain nélkül', function () {
    $config = require base_path('config/session.php');

    expect(getenv('SESSION_DOMAIN'))->toBeFalse()
        ->and($config['domain'])->toBeNull()
        ->and(config('session.domain'))->toBeNull();

    foreach ($this->get('http://localhost/admin')->headers->getCookies() as $cookie) {
        expect($cookie->getDomain())->toBeNull();
    }
});

it('review: élesben (forceRootUrl az app.url-re) a landing, a komponens- és az üzenetoldal assetjei az onboarding-originről jönnek — a CSP self-je', function () {
    $dir = 'hoo-build-'.Str::lower(Str::random(8));
    File::ensureDirectoryExists(public_path($dir));
    File::put(public_path($dir.'/manifest.json'), (string) json_encode([
        'resources/js/onboarding/main.ts' => ['file' => 'assets/main-abc.js', 'src' => 'resources/js/onboarding/main.ts', 'isEntry' => true, 'css' => ['assets/main-abc.css']],
        'resources/css/pay.css' => ['file' => 'assets/pay-abc.css', 'src' => 'resources/css/pay.css', 'isEntry' => true],
    ]));

    // Issued first: production refuses the test's dev tokens.
    $url = hoo_hosted_url($this->tenant->id);

    try {
        $this->withVite();
        Vite::useBuildDirectory($dir);
        // What production's AppServiceProvider::boot does.
        config()->set('app.url', 'https://pay.ventureco.app');
        app()->instance('env', 'production');
        (new AppServiceProvider(app()))->boot();

        $pages = [
            (string) $this->withHeaders(['User-Agent' => HOO_UA])->get($url)->assertOk()->getContent(),
            (string) $this->withHeaders(['User-Agent' => HOO_UA])->post($url)->assertOk()->getContent(),
            (string) $this->withHeaders(['User-Agent' => HOO_UA])->get($url)->assertStatus(410)->getContent(),
        ];

        foreach ($pages as $html) {
            preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)="([^"]+)"/', $html, $m);
            expect($m[1])->not->toBeEmpty();

            foreach ($m[1] as $asset) {
                expect($asset)->toStartWith(HOO_ORIGIN.'/'.$dir.'/assets/');
            }
        }

        // The main host's own pages keep the main origin.
        expect(URL::to('/admin'))->toStartWith('https://pay.ventureco.app/');
    } finally {
        File::deleteDirectory(public_path($dir));
    }
});

it('review: üres onboarding-URL mellett zárva marad — a /m/onboarding mindenhol 404, és hosztolt session nem nyílik (409)', function () {
    $url = hoo_hosted_url($this->tenant->id);
    config()->set('ventpay.connect.hosted_onboarding_url', '');

    $this->withHeaders(['User-Agent' => HOO_UA])->get($url)->assertNotFound();
    $this->withHeaders(['User-Agent' => HOO_UA])->get('http://localhost'.parse_url($url, PHP_URL_PATH))->assertNotFound();

    $merchant = (string) $this->withHeaders(hoo_headers($this->tenant->id))->getJson('http://localhost/v1/merchants')->json('data.0.id');
    $this->withHeaders(hoo_headers($this->tenant->id))->postJson("http://localhost/v1/merchants/{$merchant}/onboarding-sessions", [
        'mode' => 'hosted', 'components' => ['onboarding'], 'return_url' => 'com.vemoa.business://onboarding/done',
    ])->assertStatus(409)->assertJsonPath('type', fn ($t) => str_ends_with((string) $t, 'hosted-onboarding-unavailable'));
});
