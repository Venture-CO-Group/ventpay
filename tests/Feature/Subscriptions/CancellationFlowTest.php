<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\CancellationStatistics;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.5 (ADR 0009, spec 9.4, 20.13): the cancellation flow with a save offer.
 *
 * The rules under test are the ADR's, and they are not negotiable: the offer
 * is skipped in one click, cancelling takes no more steps than subscribing,
 * the reason is optional, at most one offer, accepted at most once per
 * subscription, and every write is idempotent and audited. The customer's own
 * words go to `reasons` (730 days) and never to the audit trail or a webhook.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();
    $this->withoutVite();
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $catalogue = app(Catalogue::class);

    $this->alpha = Tenant::create(['slug' => 'cf-alpha', 'name' => 'Alfa Szolgáltató Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'cf-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa',
        'scopes' => ['subscriptions.read', 'subscriptions.write'], 'customer_ref_prefix' => 'vemoa',
    ]);

    $this->context->bind($this->alpha->id, Mode::Test);
    active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa',
        'scopes' => ['subscriptions.read', 'subscriptions.write'], 'customer_ref_prefix' => 'vemoa',
    ]);
    app(TenantReturnOrigins::class)->add([ReturnOrigin::parse('https://app.example.test')]);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('vemoa', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->publish($version->id);
    $this->planId = $plan->id;

    $this->couponId = app(Coupons::class)->create('MARAD20', CouponDuration::Repeating, Percentage::fromPercent(20), durationInPeriods: 3);
    $this->offerId = app(SaveOffers::class)->create($this->couponId, null)->id;

    $this->customer = app(Customers::class)->create('Szalon Kft.', null, 'vemoa:biz_1')->id;
    $this->subscription = $this->subscriptions->create($this->customer, $version->id, 'HUF')->id;
    $this->subscriptions->transition($this->subscription, SubscriptionState::Active, 'fizetve');

    $this->second = $this->subscriptions->create(app(Customers::class)->create('Másik Kft.', null, 'vemoa:biz_2')->id, $version->id, 'HUF')->id;
    $this->subscriptions->transition($this->second, SubscriptionState::Active, 'fizetve');

    app(RelayOutbox::class)->handle();
    $this->context->forget();

    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function cf_token(string $tenantId, string $scope = 'subscriptions.read subscriptions.write'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => $scope,
    ]));
}

function cf_post(string $tenantId, string $uri, array $body = [], ?string $key = null, string $scope = 'subscriptions.read subscriptions.write')
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.cf_token($tenantId, $scope),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson($uri, $body);
}

function cf_get(string $tenantId, string $uri, array $headers = [])
{
    return test()->withHeaders(['Authorization' => 'Bearer '.cf_token($tenantId)] + $headers)->getJson($uri);
}

/** @return list<object> */
function cf_rows(string $tenantId, string $table): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table($table)->orderBy('created_at')->get()->all(), Mode::Test);
}

/** @return list<object> */
function cf_audit(string $tenantId, string $prefix): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('audit_logs')
        ->where('action', 'like', $prefix.'%')->orderBy('id')->get()->all(), Mode::Test);
}

/** Opens a hosted session through /v1 and returns its token. */
function cf_session(string $tenantId, string $subscriptionId, array $body = []): string
{
    $url = (string) cf_post($tenantId, "/v1/subscriptions/{$subscriptionId}/cancellation-sessions", $body)
        ->assertCreated()->json('data.url');

    return substr($url, strrpos($url, '/') + 1);
}

// ---------------------------------------------------------------- /v1 cancel

it('a /cancel opcionális indokkal: a kód a lemondási kérésen, a szöveg a reasons táblában — auditban és webhookban nincs', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", [
        'reason_code' => 'too_expensive',
        'reason_text' => 'Drága lett, Kovács Béla',
    ])->assertOk()->assertJsonPath('data.cancel_at_period_end', true);

    $requests = cf_rows($this->alpha->id, 'cancellation_requests');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->channel)->toBe('api')
        ->and($requests[0]->reason_code)->toBe('too_expensive')
        ->and($requests[0]->outcome)->toBe('cancelled')
        ->and($requests[0]->cancel_mode)->toBe('at_period_end')
        ->and($requests[0]->reason_ref)->not->toBeNull();

    $reasons = cf_rows($this->alpha->id, 'reasons');
    expect($reasons)->toHaveCount(1)
        ->and($reasons[0]->text)->toBe('Drága lett, Kovács Béla')
        ->and($reasons[0]->action)->toBe('subscription.cancellation_feedback')
        ->and($reasons[0]->subject_type)->toBe('subscription');

    $audit = cf_audit($this->alpha->id, 'cancellation_request.');
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('cancellation_request.cancelled')
        ->and((string) $audit[0]->changes)->toContain('too_expensive')
        ->not->toContain('Kovács')
        ->not->toContain('reason_ref');

    $outbox = app(TenantContext::class)->runFor($this->alpha->id, fn () => DB::table('outbox_events')->pluck('payload')->implode(' '), Mode::Test);
    expect($outbox)->not->toContain('Kovács')->not->toContain('too_expensive');

    $logged = app(TenantContext::class)->runFor($this->alpha->id, fn () => DB::table('api_request_logs')->get()->toJson(), Mode::Test);
    expect($logged)->not->toContain('Kovács');
});

it('a /cancel indok nélkül is lemond, és ezt is kérésként rögzíti', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertOk();

    $requests = cf_rows($this->alpha->id, 'cancellation_requests');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->reason_code)->toBeNull()
        ->and($requests[0]->reason_ref)->toBeNull();
    expect(cf_rows($this->alpha->id, 'reasons'))->toBe([]);
});

it('a /cancel ismeretlen indokkódot és túl hosszú szöveget 422-vel utasít el, írás nélkül', function (array $body) {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", $body)->assertStatus(422);

    expect(cf_rows($this->alpha->id, 'cancellation_requests'))->toBe([]);
})->with([
    'unknown code' => [['reason_code' => 'hate_it']],
    'long text' => [['reason_text' => str_repeat('a', 501)]],
]);

it('egy már a periódus végére lemondott előfizetés újabb lemondása nem ír új kérést', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['reason_code' => 'not_using'])->assertOk();
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['reason_code' => 'other'])->assertOk();

    expect(cf_rows($this->alpha->id, 'cancellation_requests'))->toHaveCount(1);
});

// ---------------------------------------------------------- /v1 save offer

it('GET /save-offer a konfigurált ajánlatot adja, a kuponkód nélkül, a backend formázásával', function () {
    $response = cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer", ['Accept-Language' => 'hu'])
        ->assertOk()
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.offer.id', $this->offerId)
        ->assertJsonPath('data.offer.kind', 'discount')
        ->assertJsonPath('data.offer.percent_off', '20%')
        ->assertJsonPath('data.offer.amount_off', null)
        ->assertJsonPath('data.offer.duration', 'repeating')
        ->assertJsonPath('data.offer.duration_in_periods', 3);

    expect((string) $response->json('data.offer.description'))->toContain('20%')->toContain('3');
    expect($response->getContent())->not->toContain('MARAD20');
});

it('GET /save-offer: nincs ajánlat, ha nincs aktív konfiguráció, vagy a kupon nem váltható be', function (string $why) {
    $this->context->bind($this->alpha->id, Mode::Test);
    match ($why) {
        'deactivated offer' => app(SaveOffers::class)->deactivate($this->offerId),
        'deactivated coupon' => app(Coupons::class)->deactivate('MARAD20'),
    };
    $this->context->forget();

    cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer")
        ->assertOk()
        ->assertJsonPath('data.available', false)
        ->assertJsonPath('data.offer', null);
})->with(['deactivated offer', 'deactivated coupon']);

it('az ajánlat elfogadása a kupon-motoron át kedvezményt ad, idempotens, auditált, és előfizetésenként egyszer fogadható el', function () {
    $key = (string) Str::uuid();

    $first = cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => $this->offerId], $key)
        ->assertOk()
        ->assertJsonPath('data.outcome', 'offer_accepted')
        ->assertJsonPath('data.save_offer_id', $this->offerId)
        ->assertJsonPath('data.channel', 'api');

    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => $this->offerId], $key)
        ->assertOk()
        ->assertHeader('Idempotent-Replay', 'true')
        ->assertExactJson($first->json());

    // A fresh key does not buy a second discount.
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => $this->offerId])
        ->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'save-offer-unavailable'));

    $discounts = cf_rows($this->alpha->id, 'discounts');
    expect($discounts)->toHaveCount(1)
        ->and($discounts[0]->code)->toBe('MARAD20')
        ->and($discounts[0]->subscription_id)->toBe($this->subscription);

    $subscription = cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}")->json('data');
    expect($subscription['cancel_at_period_end'])->toBeFalse();

    expect(array_column(cf_audit($this->alpha->id, 'cancellation_request.'), 'action'))->toBe(['cancellation_request.offer_accepted']);

    cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer")->assertJsonPath('data.available', false);
});

it('az elfogadás idegen vagy inaktív ajánlattal 409, kedvezmény nélkül', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => (string) Str::uuid()])
        ->assertStatus(409);

    expect(cf_rows($this->alpha->id, 'discounts'))->toBe([]);
});

it('a save-offer végpontok idegen bérlőnek 404, és a scope-ot kérik', function () {
    cf_get($this->beta->id, "/v1/subscriptions/{$this->subscription}/save-offer")->assertNotFound();
    cf_post($this->beta->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => $this->offerId])->assertNotFound();
    cf_post($this->beta->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions")->assertNotFound();

    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/save-offer/accept", ['save_offer_id' => $this->offerId], scope: 'subscriptions.read')
        ->assertForbidden();
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", scope: 'subscriptions.read')
        ->assertForbidden();
});

// --------------------------------------------------- the hosted session

it('a session a ventPay saját /p/cancel/ címét adja EGYSZER; a tokenből csak a hash marad; auditált', function () {
    $response = cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", [
        'return_url' => 'https://app.example.test/account',
        'locale' => 'hu',
    ])->assertCreated()
        ->assertJsonPath('data.subscription_id', $this->subscription)
        ->assertJsonStructure(['data' => ['id', 'url', 'expires_at']]);

    $url = (string) $response->json('data.url');
    $token = substr($url, strrpos($url, '/') + 1);

    expect($url)->toBe(rtrim((string) config('app.url'), '/').'/p/cancel/'.$token)
        ->and(strlen($token))->toBe(43);

    $route = DB::table('public_link_routes')->where('kind', 'cancellation')->first();
    expect($route->token_hash)->toBe(hash('sha256', $token));

    $stored = json_encode([cf_rows($this->alpha->id, 'cancellation_requests'), cf_audit($this->alpha->id, '')]);
    expect($stored)->not->toContain($token);

    expect(array_column(cf_audit($this->alpha->id, 'cancellation_session.'), 'action'))->toBe(['cancellation_session.created']);
});

it('a session kulcsa a hívóé: ugyanazzal a kulccsal ugyanaz a session url nélkül; más törzzsel 422', function () {
    $key = (string) Str::uuid();
    $first = cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", [], $key)->assertCreated();
    $again = cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", [], $key)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and($again->json('data.url'))->toBeNull()
        ->and($first->json('data.url'))->toBeString();

    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", ['locale' => 'de'], $key)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, 'idempotency-key-reused'));

    expect(cf_rows($this->alpha->id, 'cancellation_requests'))->toHaveCount(1);
});

it('a session idegen visszatérési címet 422-vel utasít el', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions", ['return_url' => 'https://evil.example.test/'])
        ->assertStatus(422);
});

it('lezárult vagy már lemondott előfizetésre nincs session (409)', function () {
    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertOk();

    cf_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancellation-sessions")->assertStatus(409);
});

it('az oldal: egy képernyő, opcionális indok, egy ajánlat, és a két gomb UGYANAZZAL a variánssal', function () {
    $token = cf_session($this->alpha->id, $this->subscription);

    $page = $this->get('/p/cancel/'.$token, ['Accept-Language' => 'hu'])
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $page->headers->get('Cache-Control'))->toContain('no-store');

    $html = (string) $page->getContent();
    expect($html)->toContain('Alfa Szolgáltató Kft.')
        ->toContain('Pro')
        ->toContain('2026. április 1.')
        ->toContain('20%')
        ->not->toContain('MARAD20')
        ->not->toContain('<script');

    // One form; both submit buttons in it, same class, no preselected offer.
    expect(substr_count($html, '<form'))->toBe(1);
    preg_match_all('/<button([^>]*)>/', $html, $buttons);
    expect($buttons[1])->toHaveCount(2);
    preg_match_all('/class="([^"]*)"/', implode(' ', $buttons[1]), $classes);
    expect($classes[1][0])->toBe($classes[1][1]);
    expect($html)->toContain('name="action" value="cancel"')->toContain('name="action" value="accept_offer"');
    // The reason is optional, nothing is preselected but "no answer".
    expect($html)->not->toContain('required')->not->toContain('checked');
});

it('EGY kattintás az ajánlat mellett: a lemondás indok nélkül végigmegy, a visszaigazolás kiírja a dátumot és a visszaállítást', function () {
    $token = cf_session($this->alpha->id, $this->subscription);

    $done = $this->post('/p/cancel/'.$token, ['action' => 'cancel'], ['Accept-Language' => 'hu'])->assertOk();

    expect((string) $done->getContent())->toContain('2026. április 1.')
        ->toContain(__('cancel.done.cancelled.resume', [], 'hu'));

    $subscription = cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}")->json('data');
    expect($subscription['cancel_at_period_end'])->toBeTrue()
        ->and($subscription['state'])->toBe('active');

    $requests = cf_rows($this->alpha->id, 'cancellation_requests');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->channel)->toBe('hosted')
        ->and($requests[0]->outcome)->toBe('cancelled')
        ->and($requests[0]->save_offer_id)->toBe($this->offerId)
        ->and($requests[0]->reason_code)->toBeNull();

    expect(cf_rows($this->alpha->id, 'discounts'))->toBe([]);
    expect(array_column(cf_audit($this->alpha->id, 'cancellation_request.'), 'action'))->toBe(['cancellation_request.cancelled']);
});

it('a lemondás nem több lépés, mint a feliratkozás: egy űrlap-beküldés, és a checkout is legalább egy', function () {
    // The checkout is one POST /v1/checkout-sessions and the provider's page;
    // the hosted cancellation is the page and ONE submit — the same count of
    // customer actions or fewer (ADR 0009 1.).
    $token = cf_session($this->alpha->id, $this->subscription);
    $html = (string) $this->get('/p/cancel/'.$token)->getContent();

    expect(substr_count($html, '<form'))->toBe(1);
    $this->post('/p/cancel/'.$token, ['action' => 'cancel'])->assertOk();

    expect(cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}")->json('data.cancel_at_period_end'))->toBeTrue();
});

it('indokkal és szöveggel: a kód a kérésen, a szöveg a reasons-ben', function () {
    $token = cf_session($this->alpha->id, $this->subscription);

    $this->post('/p/cancel/'.$token, ['action' => 'cancel', 'reason_code' => 'missing_features', 'reason_text' => 'Hiányzik az export'])
        ->assertOk();

    $requests = cf_rows($this->alpha->id, 'cancellation_requests');
    expect($requests[0]->reason_code)->toBe('missing_features')
        ->and(cf_rows($this->alpha->id, 'reasons')[0]->text)->toBe('Hiányzik az export');
});

it('az ajánlat elfogadása a hosztolt oldalon: kedvezmény, az előfizetés folytatódik', function () {
    $token = cf_session($this->alpha->id, $this->subscription);

    $done = $this->post('/p/cancel/'.$token, ['action' => 'accept_offer'], ['Accept-Language' => 'hu'])->assertOk();
    expect((string) $done->getContent())->toContain('20%');

    expect(cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}")->json('data.cancel_at_period_end'))->toBeFalse();
    expect(cf_rows($this->alpha->id, 'discounts'))->toHaveCount(1);
    expect(cf_rows($this->alpha->id, 'cancellation_requests')[0]->outcome)->toBe('offer_accepted');
});

it('a felhasznált link: az ismételt beküldés nem ír újra, a GET 410', function () {
    $token = cf_session($this->alpha->id, $this->subscription);
    $this->post('/p/cancel/'.$token, ['action' => 'cancel'])->assertOk();
    $events = app(TenantContext::class)->runFor($this->alpha->id, fn () => DB::table('subscription_events')->count(), Mode::Test);

    $this->post('/p/cancel/'.$token, ['action' => 'accept_offer'])->assertStatus(410);
    $this->get('/p/cancel/'.$token)->assertStatus(410);

    expect(app(TenantContext::class)->runFor($this->alpha->id, fn () => DB::table('subscription_events')->count(), Mode::Test))->toBe($events)
        ->and(cf_rows($this->alpha->id, 'discounts'))->toBe([]);
});

it('ismeretlen vagy torz token 404; lejárt 410', function () {
    $this->get('/p/cancel/'.str_repeat('A', 43))->assertNotFound();
    $this->get('/p/cancel/short')->assertNotFound();

    $token = cf_session($this->alpha->id, $this->subscription);
    Carbon::setTestNow(Carbon::now()->addHours(2));

    $this->get('/p/cancel/'.$token)->assertStatus(410);
    $this->post('/p/cancel/'.$token, ['action' => 'cancel'])->assertStatus(410);
    expect(cf_get($this->alpha->id, "/v1/subscriptions/{$this->subscription}")->json('data.cancel_at_period_end'))->toBeFalse();
});

it('egy új session a régit visszavonja: a régi link 404', function () {
    $old = cf_session($this->alpha->id, $this->subscription);
    $new = cf_session($this->alpha->id, $this->subscription);

    $this->get('/p/cancel/'.$old)->assertNotFound();
    $this->get('/p/cancel/'.$new)->assertOk();
});

it('ha nincs ajánlat, az oldal csak a lemondó gombot mutatja', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    app(SaveOffers::class)->deactivate($this->offerId);
    $this->context->forget();

    $html = (string) $this->get('/p/cancel/'.cf_session($this->alpha->id, $this->subscription))->getContent();

    expect($html)->not->toContain('value="accept_offer"');
    preg_match_all('/<button/', $html, $buttons);
    expect($buttons[0])->toHaveCount(1);
});

it('a visszatérési cím linkként jelenik meg, és nem kerül a lemondó gomb helyére', function () {
    $token = cf_session($this->alpha->id, $this->subscription, ['return_url' => 'https://app.example.test/account']);

    $html = (string) $this->get('/p/cancel/'.$token)->getContent();
    expect($html)->toContain('href="https://app.example.test/account"');
});

it('minden termék-nyelven ugyanazok a kulcsok és ugyanazok a helyőrzők', function () {
    $keys = function (array $messages, string $prefix = '') use (&$keys): array {
        $out = [];
        foreach ($messages as $key => $value) {
            $out = is_array($value) ? [...$out, ...$keys($value, $prefix.$key.'.')] : [...$out, $prefix.$key];
        }

        return $out;
    };
    $placeholders = function (array $messages) use ($keys): array {
        $out = [];
        foreach ($keys($messages) as $key) {
            preg_match_all('/:[a-z_]+/', (string) data_get($messages, $key), $found);
            $names = array_values(array_unique($found[0]));
            sort($names);
            $out[$key] = $names;
        }

        return $out;
    };

    $english = require base_path('lang/en/cancel.php');

    foreach ((array) config('ventpay.locales.supported') as $locale) {
        $messages = require base_path("lang/{$locale}/cancel.php");
        expect($keys($messages))->toBe($keys($english), "{$locale}: a kulcsok eltérnek")
            ->and($placeholders($messages))->toBe($placeholders($english), "{$locale}: a helyőrzők eltérnek");
    }
});

it('minden lemondási ok-kódnak van felirata minden nyelven', function () {
    foreach ((array) config('ventpay.locales.supported') as $locale) {
        $messages = require base_path("lang/{$locale}/cancel.php");
        expect(array_keys($messages['reasons']))->toBe(['too_expensive', 'not_using', 'missing_features', 'switching_service', 'technical_issues', 'temporary_pause', 'other']);
    }
});

// ------------------------------------------------- review round (PR #179)

/** The page and the confirmation, in Hungarian, for a fresh session. */
function cf_page_and_done(string $tenantId, string $subscriptionId): array
{
    $token = cf_session($tenantId, $subscriptionId);
    $page = (string) test()->get('/p/cancel/'.$token, ['Accept-Language' => 'hu'])->assertOk()->getContent();
    $done = (string) test()->post('/p/cancel/'.$token, ['action' => 'cancel'], ['Accept-Language' => 'hu'])->assertOk()->getContent();

    return [$page, $done];
}

it('előre számlázott átalánydíjnál: a lemondás után újabb díj nincs — az oldalon és a visszaigazoláson', function () {
    config()->set('ventpay.billing.timing', 'advance');
    cf_billed_ahead($this->alpha->id, $this->subscription);

    [$page, $done] = cf_page_and_done($this->alpha->id, $this->subscription);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.none', [], 'hu')))
            ->not->toContain(e(__('cancel.money.period', [], 'hu')))
            ->not->toContain(e(__('cancel.money.usage', [], 'hu')));
    }
});

it('utólagos számlázásnál (arrears) kimondja, hogy a folyó időszak díját még kiszámlázzuk', function () {
    config()->set('ventpay.billing.timing', 'arrears');

    [$page, $done] = cf_page_and_done($this->alpha->id, $this->subscription);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.period', [], 'hu')))
            ->not->toContain(e(__('cancel.money.none', [], 'hu')));
    }
});

/** The billing run raised the current period's document at its start (advance mode). */
function cf_billed_ahead(string $tenantId, string $subscriptionId): void
{
    app(TenantContext::class)->runFor($tenantId, function () use ($subscriptionId): void {
        $subscriptions = app(Subscriptions::class);
        $subscriptions->billedInAdvance($subscriptionId, $subscriptions->find($subscriptionId)->currentPeriodStart);
    }, Mode::Test);
}

/** A published metered version on its own plan; returns the version id. */
function cf_metered_version(string $key): string
{
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('vemoa', $key, 'API '.$key);
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Metered, Money::of(26, $huf), PriceDefinition::metered(Money::of(26, $huf), 'api_calls'));
    $catalogue->publish($version->id);

    return $version->id;
}

it('előre számlázott módban, ha a futás a folyó időszakot még nem számlázta ki, kimondja, hogy kiszámlázzuk', function () {
    config()->set('ventpay.billing.timing', 'advance');
    // Renewed at the boundary, the run has not raised the new period's document yet.
    app(TenantContext::class)->runFor($this->alpha->id, fn () => app(Subscriptions::class)
        ->billedInAdvance($this->subscription, Carbon::parse('2026-02-01T00:00:00', 'Europe/Budapest')), Mode::Test);

    [$page, $done] = cf_page_and_done($this->alpha->id, $this->subscription);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.period', [], 'hu')))
            ->not->toContain(e(__('cancel.money.none', [], 'hu')));
    }
});

it('a próbaidő alatt nincs záró számla, a számlázási módtól függetlenül', function () {
    config()->set('ventpay.billing.timing', 'arrears');
    $this->context->bind($this->alpha->id, Mode::Test);
    $version = app(Subscriptions::class)->find($this->subscription)->planVersionId;
    $trial = $this->subscriptions->create(app(Customers::class)->create('Próba Kft.', null, 'vemoa:biz_trial')->id, $version, 'HUF', trialDays: 14)->id;
    expect($this->subscriptions->find($trial)->state)->toBe(SubscriptionState::Trialing);
    $this->context->forget();

    [$page, $done] = cf_page_and_done($this->alpha->id, $trial);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.none', [], 'hu')))
            ->not->toContain(e(__('cancel.money.period', [], 'hu')));
    }
});

it('ha az időszak mért áron nyílt és közben átalánydíjra váltott, a futás a használatot még kiszámlázza — az oldal is ezt mondja', function () {
    config()->set('ventpay.billing.timing', 'advance');
    $this->context->bind($this->alpha->id, Mode::Test);
    $metered = cf_metered_version('api-switch');
    $flat = app(Subscriptions::class)->find($this->subscription)->planVersionId;
    $id = $this->subscriptions->create(app(Customers::class)->create('Váltó Kft.', null, 'vemoa:biz_switch')->id, $metered, 'HUF')->id;
    $this->subscriptions->transition($id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->billedInAdvance($id, $this->subscriptions->find($id)->currentPeriodStart);
    // The lifecycle refuses a mid-period change away from a metered price
    // (NotProratableByDay); the run's rule must still hold if such a phase
    // pair exists (a correction, an import), so the phases are written as
    // the lifecycle would: the metered phase closes, the flat one opens.
    Carbon::setTestNow(Carbon::now()->addDays(5));
    $now = Carbon::now();
    DB::table('subscription_phases')->where('subscription_id', $id)->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
    DB::table('subscription_phases')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->alpha->id, 'subscription_id' => $id,
        'plan_version_id' => $flat, 'quantity' => 1, 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('subscriptions')->where('id', $id)->update(['plan_version_id' => $flat]);
    expect($this->subscriptions->find($id)->planVersionId)->toBe($flat)
        ->and($this->subscriptions->phasesIn($id, $this->subscriptions->find($id)->currentPeriodStart, $this->subscriptions->find($id)->currentPeriodEnd))->toHaveCount(2);
    $this->context->forget();

    [$page, $done] = cf_page_and_done($this->alpha->id, $id);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.usage', [], 'hu')))
            ->not->toContain(e(__('cancel.money.none', [], 'hu')));
    }
});

it('használatalapú árnál előre számlázott módban is kimondja, hogy a folyó időszak használatát még kiszámlázzuk', function () {
    config()->set('ventpay.billing.timing', 'advance');
    $this->context->bind($this->alpha->id, Mode::Test);
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('vemoa', 'api', 'API');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Metered, Money::of(26, $huf), PriceDefinition::metered(Money::of(26, $huf), 'api_calls'));
    $catalogue->publish($version->id);
    $metered = $this->subscriptions->create(app(Customers::class)->create('Mért Kft.', null, 'vemoa:biz_3')->id, $version->id, 'HUF')->id;
    $this->subscriptions->transition($metered, SubscriptionState::Active, 'fizetve');
    $this->context->forget();

    [$page, $done] = cf_page_and_done($this->alpha->id, $metered);

    foreach ([$page, $done] as $html) {
        expect($html)->toContain(e(__('cancel.money.usage', [], 'hu')))
            ->not->toContain(e(__('cancel.money.none', [], 'hu')));
    }
});

it('a dátum csak nap, óra nélkül', function () {
    $token = cf_session($this->alpha->id, $this->subscription);
    $html = (string) $this->get('/p/cancel/'.$token, ['Accept-Language' => 'hu'])->assertOk()->getContent();

    expect($html)->toContain('2026. április 1.')->not->toContain('0:00');
});

it('a CSP szkriptet nem enged, keretbe nem tehető, és csak magának küld űrlapot', function () {
    $token = cf_session($this->alpha->id, $this->subscription);
    $csp = (string) $this->get('/p/cancel/'.$token)->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)->toContain("default-src 'none'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("form-action 'self'")
        ->not->toContain('script-src');
});

it('a német lemondó gomb a BGB 312k szerinti felirat', function () {
    expect(__('cancel.cancel_button', [], 'de'))->toBe('Jetzt kündigen');
});

it('a statisztika a visszavont sessiont nem számolja ajánlatként, és az API-n át elfogadottat külön adja', function () {
    cf_session($this->alpha->id, $this->subscription);          // revoked by the next one
    $token = cf_session($this->alpha->id, $this->subscription);
    $this->post('/p/cancel/'.$token, ['action' => 'cancel'])->assertOk();

    cf_post($this->alpha->id, "/v1/subscriptions/{$this->second}/save-offer/accept", ['save_offer_id' => $this->offerId])->assertOk();

    // Well past every session's expiry: a revoked one would otherwise read as "offered, not taken".
    Carbon::setTestNow(Carbon::now()->addDays(2));

    $stats = app(TenantContext::class)->runFor($this->alpha->id, fn () => app(CancellationStatistics::class)
        ->since(Carbon::parse('2026-01-01')), Mode::Test);

    expect($stats->rows)->toHaveCount(1)
        ->and($stats->rows[0]->offered)->toBe(1)
        ->and($stats->rows[0]->accepted)->toBe(0)
        ->and($stats->rows[0]->acceptedViaApi)->toBe(1)
        ->and($stats->rows[0]->abandoned)->toBe(0)
        ->and($stats->rows[0]->cancelled)->toBe(1);
});
