<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentCustomerNotice;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkUnavailable;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * M7.7 (ADR 0007, spec 13, 20.13, D13): the public document page,
 * `/p/invoice/{token}`.
 *
 * The token is the whole credential: 256 random bits, only its hash stored,
 * one live link per billing document, 90 days from the link's issue
 * (owner decision D13), revocable. The page shows the minimum a document
 * needs — issuer, number, dates, the lines net / tax / gross, the state and
 * the issuer's own PDF — and nothing about the buyer. ventPay renders no
 * document and numbers none: the PDF is the one the invoicer produced.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();
    Storage::fake('local');
    $this->withoutVite();
    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z'));
    $this->ssoIssuer = config('ventpay.family.ventsso_issuer');

    $this->context = app(TenantContext::class);
    $this->alpha = Tenant::create(['slug' => 'dl-alpha', 'name' => 'Alfa Szolgáltató Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'dl-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    foreach ([$this->beta, $this->alpha] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'client_id' => 'vemoa', 'name' => 'Vemoa',
            'scopes' => ['invoices.read', 'invoices.write'], 'customer_ref_prefix' => 'vemoa',
        ]);
        active_service_client([
            'client_id' => 'other', 'name' => 'Other',
            'scopes' => ['invoices.read', 'invoices.write'], 'customer_ref_prefix' => 'other',
        ]);
    }

    $this->account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->account, 'tenant_id' => $this->alpha->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->document = dl_document($this->alpha->id, 'vemoa:biz_1');
    $this->invoice = dl_fiscal($this->alpha->id, $this->account, $this->document, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'VEM-2026-1', 12_700, true);
    $this->customer = (string) DB::table('billing_documents')->where('id', $this->document)->value('customer_id');

    $this->foreignDocument = dl_document($this->alpha->id, 'other:biz_9');
    $this->foreignInvoice = dl_fiscal($this->alpha->id, $this->account, $this->foreignDocument, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'OTH-1', 5_000, true);

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

/** A finalized (open) billing document with one line: 10 000 net + 2 700 VAT. */
function dl_document(string $tenantId, string $externalRef, string $status = 'open'): string
{
    $id = test()->createFinalizableDocument($tenantId, 12_700, 2_700, 'HUF');
    $customer = (string) DB::table('billing_documents')->where('id', $id)->value('customer_id');

    if ($status !== 'draft') {
        // draft -> open first: the schema allows no other way out of a draft.
        DB::table('billing_documents')->where('id', $id)->update([
            'status' => 'open', 'finalized_at' => Carbon::parse('2026-03-09T09:00:00Z'),
        ]);

        if ($status !== 'open') {
            DB::table('billing_documents')->where('id', $id)->update(['status' => $status] + match ($status) {
                'void' => ['voided_at' => Carbon::parse('2026-03-09T10:00:00Z')],
                'uncollectible' => ['written_off_at' => Carbon::parse('2026-03-09T10:00:00Z')],
                default => [],
            });
        }
    }
    DB::table('customers')->where('id', $customer)->update(['external_ref' => $externalRef, 'email' => 'szalon@example.test']);

    return $id;
}

function dl_fiscal(string $tenantId, string $account, string $documentId, string $kind, string $state, ?string $issuedAt, ?string $number = null, ?int $gross = null, bool $pdf = false, ?string $issuer = 'Venture CO Group Kft.', ?string $dueOn = '2026-03-09'): string
{
    $id = (string) Str::uuid();
    $reference = $pdf ? 'ventvault-pending/'.$tenantId.'/'.$id.'.pdf' : null;

    DB::table('fiscal_documents')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $account, 'kind' => $kind, 'state' => $state,
        'external_id' => $state === 'issued' ? 'ext-'.$id : null,
        'number' => $state === 'issued' ? $number : null,
        'is_fiscal' => $state === 'issued',
        'idempotency_key' => 'invoice:'.$id,
        'issued_at' => $issuedAt === null ? null : Carbon::parse($issuedAt),
        'expected_gross_minor' => $gross, 'amount_currency' => $gross === null ? null : 'HUF',
        'pdf_reference' => $reference,
        // The issue-time snapshot (what the fiscal PDF says), not today's config.
        'issuer_name' => $state === 'issued' ? $issuer : null,
        'due_on' => $state === 'issued' ? $dueOn : null,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    if ($reference !== null) {
        Storage::disk('local')->put($reference, '%PDF-1.4 '.$number);
    }

    return $id;
}

/** The amount as the backend formats it (never typed by hand: the separators are ICU's). */
function dl_money(int $minor, string $locale): string
{
    return MoneyDisplay::format(Money::of($minor, new Currency('HUF', 0)), $locale);
}

function dl_bearer(string $tenantId, string $client = 'vemoa', string $scope = 'invoices.read invoices.write'): string
{
    return 'dev.'.base64_encode((string) json_encode(['aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope]));
}

function dl_issue(string $tenantId, string $invoiceId, array $body = [], ?string $key = null, string $client = 'vemoa', string $scope = 'invoices.read invoices.write'): TestResponse
{
    // The admin tests switch the SSO issuer on; the dev token of `/v1` needs it off.
    config()->set('ventpay.family.ventsso_issuer', test()->ssoIssuer);

    return test()->withHeaders(array_filter([
        'Authorization' => 'Bearer '.dl_bearer($tenantId, $client, $scope),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ]))->postJson("/v1/invoices/{$invoiceId}/document-links", $body);
}

/** Issues a link through /v1 and returns its token. */
function dl_token(?string $invoiceId = null): string
{
    $url = (string) dl_issue(test()->alpha->id, $invoiceId ?? test()->invoice)->assertCreated()->json('data.url');

    return substr($url, strrpos($url, '/') + 1);
}

/** Runs a write inside the alpha tenant's test world (row-level security hides it otherwise). */
function dl_db(Closure $write): mixed
{
    return app(TenantContext::class)->runFor(test()->alpha->id, $write, Mode::Test);
}

/** @return list<object> */
function dl_rows(string $table, ?string $tenantId = null): array
{
    return app(TenantContext::class)->runFor($tenantId ?? test()->alpha->id, fn () => DB::table($table)->orderBy('created_at')->get()->all(), Mode::Test);
}

function dl_admin_revoke(string $documentId, ?string $key = null, string $role = 'finance'): TestResponse
{
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    return test()->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => test()->alpha->id,
    ])->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->post("/admin/documents/{$documentId}/public-link/revoke");
}

// ---------------------------------------------------------------- issuing

it('/v1: link a pay oldalon, 90 napra; az adatbázisban csak a token hash-e, az azonosítóból nem származtatható', function () {
    $response = dl_issue($this->alpha->id, $this->invoice, ['locale' => 'hu'])->assertCreated();

    $url = (string) $response->json('data.url');
    $token = substr($url, strrpos($url, '/') + 1);

    expect($url)->toBe(rtrim((string) config('app.url'), '/').'/p/invoice/'.$token)
        ->and($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($response->json('data.invoice_id'))->toBe($this->invoice)
        ->and($response->json('data.billing_document_id'))->toBe($this->document)
        ->and($response->json('data.status'))->toBe('active')
        ->and($response->json('data.expires_at'))->toBe('2026-06-08T09:00:00Z')
        ->and(str_contains($token, str_replace('-', '', (string) $response->json('data.id'))))->toBeFalse();

    expect(json_encode($response->json()))->not->toContain('stripe')->not->toContain('gateway');

    [$link] = dl_rows('document_links');
    $route = DB::table('public_link_routes')->where('kind', 'document')->first();

    expect($link->token_hash)->toBe(hash('sha256', $token))
        ->and($route->token_hash)->toBe(hash('sha256', $token))
        ->and($route->resource_id)->toBe($link->id)
        ->and($link->billing_document_id)->toBe($this->document)
        ->and($link->customer_id)->toBe($this->customer)
        ->and($link->origin)->toBe('api');

    foreach (['document_links', 'public_link_routes', 'audit_logs', 'api_request_logs', 'outbox_events'] as $table) {
        expect(json_encode(dl_rows($table)))->not->toContain($token);
    }

    $audit = collect(dl_rows('audit_logs'))->firstWhere('action', 'document_link.created');
    expect($audit)->not->toBeNull()->and($audit->resource_id)->toBe($link->id);
});

it('/v1: ugyanazzal a kulccsal ugyanaz a link, URL nélkül; más törzzsel 422', function () {
    $key = (string) Str::uuid();
    $first = dl_issue($this->alpha->id, $this->invoice, [], $key)->assertCreated();
    $again = dl_issue($this->alpha->id, $this->invoice, [], $key)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and($again->json('data.url'))->toBeNull()
        ->and(dl_rows('document_links'))->toHaveCount(1);

    dl_issue($this->alpha->id, $this->invoice, ['locale' => 'de'], $key)->assertStatus(422);
});

it('/v1: kulcs nélkül 400/422-t kap — a létrehozó POST Idempotency-Key-t kér', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.dl_bearer($this->alpha->id)])
        ->postJson("/v1/invoices/{$this->invoice}/document-links")
        ->assertStatus(400);
});

it('/v1: bizonylatonként egy élő link — az új a régit visszavonja, a visszavont 404, mint az ismeretlen', function () {
    $old = dl_token();
    $new = dl_token();

    $this->get('/p/invoice/'.$old)->assertNotFound();
    $this->get('/p/invoice/'.$new)->assertOk();

    $rows = dl_rows('document_links');
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->revoked_at)->not->toBeNull()
        ->and($rows[0]->revoke_reason)->toBe('superseded')
        ->and($rows[1]->revoked_at)->toBeNull();
});

it('/v1: idegen bérlő, idegen kliens ügyfele, nem kiállított vagy ismeretlen bizonylat 404; írási scope nélkül 403', function () {
    dl_issue($this->beta->id, $this->invoice)->assertNotFound();
    dl_issue($this->alpha->id, $this->foreignInvoice)->assertNotFound();
    dl_issue($this->alpha->id, (string) Str::uuid())->assertNotFound();
    dl_issue($this->alpha->id, 'nem-uuid')->assertNotFound();

    $this->context->bind($this->alpha->id, Mode::Test);
    $pending = dl_fiscal($this->alpha->id, $this->account, $this->document, 'storno', 'pending', null);
    $this->context->forget();

    dl_issue($this->alpha->id, $pending)->assertNotFound();
    dl_issue($this->alpha->id, $this->invoice, [], null, 'vemoa', 'invoices.read')->assertForbidden();

    expect(dl_rows('document_links'))->toBe([]);
});

it('piszkozat bizonylatra nem adható link (409), de a kiállított-nem-kiállított határ nem 500', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $draft = dl_document($this->alpha->id, 'vemoa:biz_2', 'draft');

    expect(fn () => app(DocumentLinks::class)->issue($draft, DocumentLinkOrigin::Api))
        ->toThrow(DocumentLinkUnavailable::class);
});

// ---------------------------------------------------------------- the page

it('az oldal: a minimális bizonylatadat — kiállító, szám, dátumok, tételek nettó/adó/bruttó, állapot, PDF —, szkript nélkül, szigorú fejlécekkel', function () {
    $token = dl_token();

    $response = $this->get('/p/invoice/'.$token, ['Accept-Language' => 'hu'])->assertOk();
    $html = (string) $response->getContent();

    expect($html)->toContain('Venture CO Group Kft.')
        ->toContain('VEM-2026-1')
        ->toContain(Carbon::parse('2026-03-09')->locale('hu')->isoFormat('L'))
        ->toContain(dl_money(10_000, 'hu'))
        ->toContain(dl_money(2_700, 'hu'))
        ->toContain(dl_money(12_700, 'hu'))
        ->toContain('/p/invoice/'.$token.'/pdf')
        ->toContain('noindex')
        ->toContain('pay__banner')
        ->not->toContain('<script')
        ->not->toContain('data-page')
        // The buyer: no name, no e-mail, no address — those are the PDF's.
        ->not->toContain('szalon@example.test')
        ->not->toContain('Teszt Ügyfél')
        ->not->toContain('Bartók')
        ->not->toContain('vemoa:biz_1');

    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain("form-action 'none'")->not->toContain('script-src')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Set-Cookie'))->toBeNull();

    // Opening is a count, not an audit entry.
    expect((int) dl_rows('document_links')[0]->open_count)->toBe(1)
        ->and(collect(dl_rows('audit_logs'))->filter(fn ($row) => str_starts_with((string) $row->action, 'document_link.open'))->count())->toBe(0);
});

it('az oldal a link nyelvén (vagy a böngészőén) szól mind a hét nyelven', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $url = (string) app(DocumentLinks::class)->issue($this->document, DocumentLinkOrigin::Api, 'de')->url;
    $this->context->forget();

    $this->get('/p/invoice/'.substr($url, strrpos($url, '/') + 1))->assertOk()->assertHeader('Content-Language', 'de')
        ->assertSee('Rechnung', false);

    $token = dl_token();

    foreach (['hu', 'en', 'de', 'fr', 'it', 'es', 'ru'] as $locale) {
        $html = (string) $this->get('/p/invoice/'.$token, ['Accept-Language' => $locale])->assertOk()->getContent();

        expect($html)->toContain('lang="'.$locale.'"')->not->toContain('invoice.status')->not->toContain('invoice.kind')->not->toContain('invoice.title');
    }
});

it('a pénz formázva jön a háttérből, a nyelvnek megfelelően', function () {
    $token = dl_token();

    expect((string) $this->get('/p/invoice/'.$token, ['Accept-Language' => 'en'])->getContent())
        ->toContain(dl_money(12_700, 'en'))
        ->and((string) $this->get('/p/invoice/'.$token, ['Accept-Language' => 'hu'])->getContent())
        ->toContain(dl_money(12_700, 'hu'));
});

it('ismeretlen, hibás alakú, nem kanonikus vagy másfajta token 404', function () {
    $token = dl_token();

    $this->get('/p/invoice/'.str_repeat('A', 43))->assertNotFound();
    $this->get('/p/invoice/short')->assertNotFound();
    $this->get('/index.php/p/invoice/'.$token)->assertNotFound();
    $this->get('/p/invoice/'.$token.'/pdf/extra')->assertNotFound();

    // A card update token names nothing on the document page.
    $this->context->bind($this->alpha->id, Mode::Test);
    app(PublicLinkRoutes::class)->register('card_update', $other = OpaqueToken::generate(), (string) Str::uuid(), Carbon::now()->addDay());
    $this->context->forget();

    $this->get('/p/invoice/'.$other->value)->assertNotFound();
});

it('90 nap után 404 (mint a visszavont), és új link kérhető — az új él, a régi marad 404', function () {
    $old = dl_token();

    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z')->addDays(90)->subSecond());
    $this->get('/p/invoice/'.$old)->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z')->addDays(90)->addSecond());
    $this->get('/p/invoice/'.$old)->assertNotFound();
    $this->get('/p/invoice/'.$old.'/pdf')->assertNotFound();

    $new = dl_token();

    $this->get('/p/invoice/'.$new)->assertOk();
    $this->get('/p/invoice/'.$old)->assertNotFound();

    $rows = dl_rows('document_links');
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->revoke_reason)->toBe('superseded')
        ->and($rows[1]->revoked_at)->toBeNull();
});

it('idegen bérlő vagy idegen mód tokenje 404', function () {
    $token = dl_token();

    // A route of another tenant naming this link: that tenant's rows hold nothing.
    $foreign = OpaqueToken::generate();
    $this->context->bind($this->beta->id, Mode::Test);
    app(PublicLinkRoutes::class)->register('document', $foreign, dl_rows('document_links')[0]->id, Carbon::now()->addDay());
    $this->context->forget();

    $this->get('/p/invoice/'.$foreign->value)->assertNotFound();
    $this->get('/p/invoice/'.$token)->assertOk();

    // A live link while live invoicing is off: the live world does not answer.
    $this->context->bind($this->alpha->id, Mode::Live);
    $liveDocument = dl_document($this->alpha->id, 'vemoa:live_1');
    $liveUrl = (string) app(DocumentLinks::class)->issue($liveDocument, DocumentLinkOrigin::Api)->url;
    $this->context->forget();

    config()->set('ventpay.live.invoicing', false);
    $this->get('/p/invoice/'.substr($liveUrl, strrpos($liveUrl, '/') + 1))->assertNotFound();
});

it('a rate limit tokenenként él, és nyers IP sehol nem tárolódik', function () {
    config()->set('ventpay.documents.rate_limit_per_minute', 3);
    $token = dl_token();

    foreach (range(1, 3) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get('/p/invoice/'.$token)->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get('/p/invoice/'.$token)->assertStatus(429);

    foreach (['document_links', 'audit_logs', 'api_request_logs', 'outbox_events', 'public_link_routes'] as $table) {
        expect(json_encode(dl_rows($table)))->not->toContain('203.0.113.77');
    }
});

// ---------------------------------------------------------------- issuer and due date are the document's own

it('a kiállító és a fizetési határidő a kiállításkor rögzített — a mai konfiguráció nem írja át, és nem mond ellent a PDF-nek', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $document = dl_document($this->alpha->id, 'vemoa:biz_5');
    dl_fiscal($this->alpha->id, $this->account, $document, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'VEM-2026-5', 12_700, true, 'Régi Kibocsátó Zrt.', '2026-03-24');
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
    $this->context->forget();
    $token = substr($url, strrpos($url, '/') + 1);

    // The invoicer's term and the default issuer changed AFTER the invoice went out.
    config()->set('ventpay.invoicing.szamlazz.payment_terms_days', 45);

    $html = (string) $this->get('/p/invoice/'.$token, ['Accept-Language' => 'hu'])->assertOk()->getContent();

    expect($html)->toContain('Régi Kibocsátó Zrt.')
        ->toContain(Carbon::parse('2026-03-24')->locale('hu')->isoFormat('L'))
        ->not->toContain(Carbon::parse('2026-04-23')->locale('hu')->isoFormat('L'))
        ->not->toContain('Venture CO Group Kft.');
});

it('a kibocsátó és a határidő nélküli (régi) sorról az oldal egyiket sem mutatja — a mai értéket soha', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $document = dl_document($this->alpha->id, 'vemoa:biz_6');
    dl_fiscal($this->alpha->id, $this->account, $document, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'VEM-2026-6', 12_700, true, null, null);
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
    $this->context->forget();
    $token = substr($url, strrpos($url, '/') + 1);
    config()->set('ventpay.invoicing.szamlazz.payment_terms_days', 8);

    $response = $this->get('/p/invoice/'.$token, ['Accept-Language' => 'en'])->assertOk();
    $html = (string) $response->getContent();

    expect($html)->toContain('VEM-2026-6')
        ->not->toContain('Venture CO Group Kft.')
        ->not->toContain('Due')
        ->not->toContain('<h1');
});

// ---------------------------------------------------------------- defence in depth, per-address limit, retention

it('elfelejtett ügyfél bizonylatára a szolgáltatás maga sem ad linket (409), a hívó láthatósági ellenőrzésétől függetlenül', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    DB::table('customers')->where('id', $this->customer)->update(['forgotten_at' => now()]);

    expect(fn () => app(DocumentLinks::class)->issue($this->document, DocumentLinkOrigin::Admin))->toThrow(DocumentLinkUnavailable::class);
    expect(DB::table('document_links')->count())->toBe(0);
});

it('a rate limit címenként is él: egy címről sok különböző token 429, és a gyorsítótár kulcsában nincs nyers IP', function () {
    config()->set('ventpay.documents.rate_limit_per_minute', 2);
    $this->context->bind($this->alpha->id, Mode::Test);
    $tokens = [];

    foreach (range(1, 5) as $i) {
        $document = dl_document($this->alpha->id, 'vemoa:biz_a'.$i);
        dl_fiscal($this->alpha->id, $this->account, $document, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'VEM-A'.$i, 12_700, true);
        $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
        $tokens[] = substr($url, strrpos($url, '/') + 1);
    }
    $this->context->forget();

    // The address bucket is twice the token one: 4 pass, the fifth token is refused.
    foreach (array_slice($tokens, 0, 4) as $token) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get('/p/invoice/'.$token)->assertOk();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get('/p/invoice/'.$tokens[4])->assertStatus(429);

    // Another address is not punished for it.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->get('/p/invoice/'.$tokens[4])->assertOk();

    $store = Cache::getStore();
    $keys = (new ReflectionProperty($store, 'storage'))->getValue($store);
    $dump = json_encode(array_keys($keys));

    // The limiter stores md5(key); the key itself is an HMAC of the address.
    // Neither the raw address nor an unkeyed hash of it may be what is stored.
    $stored = array_map(fn (string $key): string => explode(':', $key)[0], array_keys($keys));
    $unkeyed = array_map(fn (string $ip): string => md5('document-page-address:'.$ip), ['198.51.100.9', '198.51.100.10']);

    expect($stored)->not->toBeEmpty()
        ->and(array_intersect($stored, $unkeyed))->toBe([])
        ->and($dump)->not->toContain('198.51.100.9')
        ->and($dump)->not->toContain('198.51.100.10')
        ->and($dump)->not->toContain($tokens[4]);
});

// ---------------------------------------------------------------- the state and the PDF

it('a PDF a számlázó saját, archivált fájlja, letöltésként, gyorsítótár nélkül', function () {
    $token = dl_token();

    $response = $this->get('/p/invoice/'.$token.'/pdf')->assertOk();

    expect($response->getContent())->toBe('%PDF-1.4 VEM-2026-1')
        ->and($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="VEM-2026-1.pdf"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
});

it('ha a bizonylat még nincs kiállítva, az oldal ezt mondja (állapot, nem 500), és a PDF 409', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $document = dl_document($this->alpha->id, 'vemoa:biz_3');
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
    $this->context->forget();
    $token = substr($url, strrpos($url, '/') + 1);

    $html = (string) $this->get('/p/invoice/'.$token, ['Accept-Language' => 'en'])->assertOk()->getContent();

    expect($html)->toContain('being issued')
        ->not->toContain('/pdf')
        ->not->toContain('VEM-');

    $pdf = $this->get('/p/invoice/'.$token.'/pdf', ['Accept-Language' => 'en']);

    expect($pdf->status())->toBe(409)
        ->and($pdf->headers->get('Content-Type'))->not->toContain('application/pdf')
        ->and($pdf->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $pdf->getContent())->toContain('not available yet');
});

it('kiállított, de még nem archivált PDF: az oldal mutatja a számot, a letöltés 409 — nem 500', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $document = dl_document($this->alpha->id, 'vemoa:biz_4');
    dl_fiscal($this->alpha->id, $this->account, $document, 'invoice', 'issued', '2026-03-09T10:00:00Z', 'VEM-2026-9', 12_700, false);
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
    $this->context->forget();
    $token = substr($url, strrpos($url, '/') + 1);

    $html = (string) $this->get('/p/invoice/'.$token, ['Accept-Language' => 'en'])->assertOk()->getContent();

    expect($html)->toContain('VEM-2026-9')->not->toContain('/pdf');

    $pdf = $this->get('/p/invoice/'.$token.'/pdf', ['Accept-Language' => 'en']);

    expect($pdf->status())->toBe(409)
        ->and($pdf->headers->get('Content-Type'))->not->toContain('application/pdf')
        ->and((string) $pdf->getContent())->toContain('not available yet');
});

it('a bizonylat állapota: fizetve, érvénytelenítve és a többi — kiírva, nem találgatva', function () {
    foreach ([['paid', 'Paid'], ['void', 'Voided'], ['uncollectible', 'Uncollectible'], ['open', 'Awaiting payment']] as $i => [$status, $label]) {
        $url = dl_db(function () use ($status, $i): string {
            $document = dl_document($this->alpha->id, 'vemoa:st_'.$i, $status);

            return (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Admin)->url;
        });

        expect((string) $this->get('/p/invoice/'.substr($url, strrpos($url, '/') + 1), ['Accept-Language' => 'en'])->getContent())->toContain($label);
    }
});

// ---------------------------------------------------------------- revocation

it('az admin visszavonja: utána az oldal és a PDF is 404, auditálva, a visszavonó nevével', function () {
    $token = dl_token();

    $this->get('/p/invoice/'.$token)->assertOk();

    dl_admin_revoke($this->document)->assertRedirect("/admin/documents/{$this->document}");

    $this->get('/p/invoice/'.$token)->assertNotFound();
    $this->get('/p/invoice/'.$token.'/pdf')->assertNotFound();

    [$link] = dl_rows('document_links');
    expect($link->revoked_at)->not->toBeNull()
        ->and($link->revoke_reason)->toBe('revoked_by_admin')
        ->and($link->revoked_by_sub)->toContain('sso-anna');

    $audit = collect(dl_rows('audit_logs'))->firstWhere('action', 'document_link.revoked');
    expect($audit)->not->toBeNull()->and($audit->resource_id)->toBe($link->id);

    // And a new link can be asked for.
    $this->get('/p/invoice/'.dl_token())->assertOk();
});

it('az admin visszavonás pénzügyi szerepkört kér, és ismeretlen bizonylatra 404', function () {
    $token = dl_token();

    dl_admin_revoke($this->document, null, 'support')->assertForbidden();
    dl_admin_revoke((string) Str::uuid())->assertNotFound();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->get('/p/invoice/'.$token)->assertOk();
});

it('az admin visszavonás ugyanazzal a kulccsal ismételve egyszer fut', function () {
    $token = dl_token();
    $key = (string) Str::uuid();

    dl_admin_revoke($this->document, $key)->assertRedirect("/admin/documents/{$this->document}");
    dl_admin_revoke($this->document, $key)->assertRedirect("/admin/documents/{$this->document}");

    expect(collect(dl_rows('audit_logs'))->where('action', 'document_link.revoked')->count())->toBe(1);
    $this->get('/p/invoice/'.$token)->assertNotFound();
});

/** The admin document page as a person of the given role, with the props the revoke button reads. */
function dl_admin_page(string $documentId, string $role = 'finance'): TestResponse
{
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    return test()->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => test()->alpha->id,
    ])->get("/admin/documents/{$documentId}");
}

it('az admin bizonylatoldal csak élő linknél kínálja a visszavonást', function () {
    // No link was ever issued.
    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicLink', ['live' => false])
        ->where('linkRevoked', null));

    dl_token();

    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicLink', ['live' => true]));

    // Another document's link is not this one's.
    dl_admin_page($this->foreignDocument)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicLink.live', false));
});

it('az admin bizonylatoldal és a visszavonás is pénzügyi szerepkört kér: a readonly és a support nem látja az élő linket, így gombot sem kap', function (string $role) {
    dl_token();

    // The page is `finance` as the route's own floor, exactly like the write behind the button;
    // so the prop is the whole affordance and needs no role field of its own.
    dl_admin_page($this->document, $role)->assertForbidden();
    dl_admin_revoke($this->document, null, $role)->assertForbidden();
})->with(['readonly', 'support']);

it('az admin bizonylatoldal: visszavonás után és lejárat után nincs élő link, a visszavonás eredménye egyszer látszik', function () {
    dl_token();

    dl_admin_revoke($this->document)->assertRedirect("/admin/documents/{$this->document}");

    // The redirect's own page carries the flash once, and the link is gone.
    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicLink.live', false));

    // A link past its 90 days is not live either (the page answers 404 for it).
    dl_token();
    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $page) => $page->where('publicLink.live', true));
    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z')->addDays(91));
    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $page) => $page->where('publicLink.live', false));
});

it('az admin bizonylatoldal a visszavonás visszajelzését a redirect utáni oldalon adja, egyszer', function () {
    dl_token();

    $page = fn () => $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
        AdminScope::SESSION_KEY => $this->alpha->id,
    ]);

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    $page()->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->followingRedirects()
        ->post("/admin/documents/{$this->document}/public-link/revoke")
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('linkRevoked', 1)
            ->where('publicLink.live', false));

    // Read once: the next visit has nothing to announce.
    dl_admin_page($this->document)->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('linkRevoked', null));
});

// ---------------------------------------------------------------- the notification

it('értesítés kérésére a link a ventMail sablon `document_url` változójában megy, a törzsben, tárgy nélkül', function () {
    $sent = [];
    $this->mock(Mailer::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->andReturnUsing(function (MailMessage $message) use (&$sent): void {
            $sent[] = $message;
        });
    });

    $response = dl_issue($this->alpha->id, $this->invoice, ['notify' => true])->assertCreated();
    $url = (string) $response->json('data.url');

    expect($response->json('data.notified'))->toBeTrue()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe('szalon@example.test')
        ->and($sent[0]->template)->toBe('ventpay.invoice.document_ready')
        ->and($sent[0]->subject)->toBeNull()
        ->and($sent[0]->data)->toBe(['billing_document_id' => $this->document, 'document_number' => 'VEM-2026-1', 'document_url' => $url]);

    // The same key again: the same link, no address, no second mail.
    $key = (string) Str::uuid();
    dl_issue($this->alpha->id, $this->invoice, ['notify' => true], $key);
    dl_issue($this->alpha->id, $this->invoice, ['notify' => true], $key);

    expect($sent)->toHaveCount(2);
});

it('értesítés nélkül nem megy levél; cím nélküli ügyfélnek sem, és ezt a válasz kimondja', function () {
    $this->mock(Mailer::class)->shouldNotReceive('send');

    dl_issue($this->alpha->id, $this->invoice)->assertCreated()->assertJsonPath('data.notified', false);

    dl_db(fn () => DB::table('customers')->where('id', $this->customer)->update(['email' => null]));
    dl_issue($this->alpha->id, $this->invoice, ['notify' => true])->assertCreated()->assertJsonPath('data.notified', false);
});

it('az értesítés változója `_url`-re végződik, így a ventMail `t:` mezőjeként megy', function () {
    $message = DocumentCustomerNotice::message('anna@example.test', 'doc-1', 'VEM-1', 'https://pay.example.test/p/invoice/example-link', 'k', 'customer:1');

    expect(array_keys($message->data))->toBe(['billing_document_id', 'document_number', 'document_url'])
        ->and(str_ends_with('document_url', '_url'))->toBeTrue()
        ->and($message->subject)->toBeNull();

    expect(collect((new DocumentCustomerNotice)->notifications()[0]->variables)->pluck('name')->all())
        ->toBe(array_keys($message->data));
});
