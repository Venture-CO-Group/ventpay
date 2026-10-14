<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A számlázási dokumentumok képernyője (specifikáció 20.1, 5): draft, open,
 * paid — sorok, adóbontás, fiskális státusz.
 *
 * `finance` SZEREPKÖR: összegek, adó, fiskális sorszámok. MINDEN ÖSSZEG A
 * BACKENDTŐL JÖN, FORMÁZVA — a képernyő egyetlen számot sem ad össze.
 */
beforeEach(function () {
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create([
        'slug' => 'docs-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->session = ($this->sessionAs)('finance');

    // Egy véglegesített, forintos bizonylat két sorral, a VALÓDI `finalize()`
    // úton — az összegeket ugyanaz a kód fagyasztja be, ami élesben. Closure,
    // mert a `createBillingDocument` a tesztosztály védett metódusa.
    $this->finalized = function (): string {
        $id = $this->createBillingDocument($this->tenant->id, 'HUF', withTaxDetermination: true);
        $document = DB::table('billing_documents')->where('id', $id)->first();

        foreach ([[1, 'subscription', 1, 10_000, 2_700], [2, 'usage', 3, 1_000, 810]] as [$n, $kind, $qty, $unit, $tax]) {
            DB::table('billing_document_lines')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $id,
                'line_number' => $n, 'kind' => $kind, 'quantity' => $qty,
                'unit_amount_minor' => $unit, 'amount_minor' => $unit * $qty, 'currency' => 'HUF',
                'tax_amount_minor' => $tax, 'period_start' => $document->period_start,
                'period_end' => $document->period_end, 'tax_point_at' => $document->period_start,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // The head carries what the billing run would have written: the net
        // and the tax of its lines. `finalize()` refuses a head that
        // disagrees with its lines — the protection that runs in production.
        DB::table('billing_documents')->where('id', $id)->update([
            'subtotal_minor' => 13_000, 'tax_minor' => 3_510, 'total_minor' => 16_510,
        ]);

        app(BillingDocuments::class)->finalize($id);

        return $id;
    };
});

it('a lista a bizonylatokat mutatja, az összeg a backendtől FORMÁZVA jön', function () {
    $id = ($this->finalized)();

    $rows = $this->withSession($this->session)->get('/admin/documents')
        ->assertOk()->viewData('page')['props']['documents'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($id)
        ->and($rows[0]['status'])->toBe('open')
        ->and($rows[0]['customerName'])->toBe('Teszt Ügyfél')
        // Egy formázott sztring, nem egy szám, amit a képernyő alakítana.
        ->and($rows[0]['total'])->toBeString()->toContain('16')
        ->and($rows[0]['owed'])->toBeString();
});

it('a lista CSAK a rögzített mezőket viszi ki', function () {
    ($this->finalized)();

    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect(array_keys($row))->toEqualCanonicalizing([
        'id', 'customerId', 'customerName', 'status', 'periodStart', 'periodEnd', 'finalizedAt', 'total', 'owed', 'owedLabel', 'creditedAfterPayment', 'taxAwaitingReversal',
    ]);
});

it('állapotra szűrhető, és az ismeretlen állapot MINDET mutatja', function () {
    ($this->finalized)();
    $this->createBillingDocument($this->tenant->id, 'HUF');

    $open = $this->withSession($this->session)->get('/admin/documents?status=open')->viewData('page')['props'];
    $junk = $this->withSession($this->session)->get('/admin/documents?status=nincs%0Ailyen')->viewData('page')['props'];

    expect(array_column($open['documents'], 'status'))->toBe(['open'])
        ->and($junk['documents'])->toHaveCount(2)
        ->and($junk['status'])->toBeNull();
});

it('a részletnézet a sorokat, az adóbontást és a fiskális állapotot mutatja', function () {
    $id = ($this->finalized)();

    $accountId = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz_hu',
        'active' => true, 'display_name' => 'Számlázz.hu', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $id,
        'invoicer_account_id' => $accountId, 'kind' => 'invoice', 'state' => 'issued',
        'external_id' => 'ext-titkos-azonosito', 'number' => 'VP-2026-000123', 'is_fiscal' => true,
        'idempotency_key' => 'idem-titkos-kulcs', 'issued_at' => now(), 'attempts' => 1,
        'pdf_reference' => 'ventvault-pending/titkos/utvonal.pdf',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $props = $this->withSession($this->session)->get("/admin/documents/{$id}")->assertOk()->viewData('page')['props'];

    expect($props['document']['id'])->toBe($id)
        ->and($props['document']['total'])->toBeString()
        ->and($props['lines'])->toHaveCount(2)
        ->and(array_column($props['lines'], 'kind'))->toBe(['subscription', 'usage'])
        ->and($props['lines'][1]['quantity'])->toBe(3)
        ->and($props['lines'][1]['amount'])->toBeString()
        ->and($props['tax'])->toMatchArray(['treatment' => 'domestic', 'rate' => '27%', 'reference' => ''])
        ->and($props['fiscal'])->toHaveCount(1)
        ->and($props['fiscal'][0])->toMatchArray(['kind' => 'invoice', 'state' => 'issued', 'number' => 'VP-2026-000123'])
        ->and(array_keys($props['fiscal'][0]))->toEqualCanonicalizing(['kind', 'state', 'number', 'issuedAt', 'attempts', 'lastErrorCode']);

    // A szolgáltató belső azonosítója, az idempotencia-kulcs, az archívum
    // útvonala és a szolgáltató neve SEHOL nincs a válaszban. És a NAV-státusz
    // sem: azt ma senki nem írja, tehát minden bizonylatra azt mondaná, hogy
    // nincs bejelentve — miközben a számlázó bejelentette.
    $raw = json_encode($props, JSON_THROW_ON_ERROR);

    expect($raw)->not->toContain('ext-titkos-azonosito')
        ->not->toContain('idem-titkos-kulcs')
        ->not->toContain('ventvault-pending')
        ->not->toContain('szamlazz_hu')
        ->not->toContain('not_reported')
        ->not->toContain('navStatus');
});

it('a readonly és a support NEM látja a bizonylatokat — a finance igen', function () {
    $id = ($this->finalized)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/documents')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get("/admin/documents/{$id}")->assertForbidden();
    }

    $this->withSession(($this->sessionAs)('finance'))->get("/admin/documents/{$id}")->assertOk();
});

it('idegen, nem létező és értelmetlen azonosító is 404 — pozitív kontrollal', function (string $bad) {
    $own = ($this->finalized)();

    $this->withSession($this->session)->get("/admin/documents/{$own}")->assertOk();
    $this->withSession($this->session)->get('/admin/documents/'.rawurlencode($bad))->assertNotFound();
})->with([
    'nem létező' => '0192f4a0-0000-7000-8000-000000000099',
    'nem uuid' => 'nem-uuid',
    'sortörés' => "0192f4a0-0000-7000-8000-000000000099\n",
]);

it('idegen bérlő bizonylata 404', function () {
    $other = Tenant::create(['slug' => 'docs-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    $foreign = app(TenantContext::class)->runFor($other->id, fn () => $this->createBillingDocument($other->id, 'HUF'), Mode::Test);
    $own = $this->createBillingDocument($this->tenant->id, 'HUF');

    // Pozitív kontroll: implementáció nélkül ez a teszt is zöld volt.
    $this->withSession($this->session)->get("/admin/documents/{$own}")->assertOk();
    $this->withSession($this->session)->get("/admin/documents/{$foreign}")->assertNotFound();
});

it('a lapozás kurzoros, átfedés nélkül', function () {
    foreach (range(1, 3) as $_) {
        $this->createBillingDocument($this->tenant->id, 'HUF');
    }

    $first = $this->withSession($this->session)->get('/admin/documents?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)
        ->get('/admin/documents?limit=2&cursor='.$first['nextCursor'])->viewData('page')['props'];

    $a = array_column($first['documents'], 'id');
    $b = array_column($second['documents'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([]);
});

it('a kontraktus KÖTETLEN bérlő mellett semmit nem ad vissza', function () {
    ($this->finalized)();

    app(TenantContext::class)->forget();

    expect(app(BillingDocumentBrowse::class)->page()->documents)->toBe([]);
});

it('bérlő nélkül a választást kéri', function () {
    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
    ])->get('/admin/documents')->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()->and($props['documents'])->toBe([]);
});

/**
 * A „tartozás" ÁLLAPOTFÜGGŐ — és az első alakom nem volt az.
 *
 * `total − credited`-et mutattam „Fennálló" címkével minden állapotban, és a
 * tesztem csak a nyitott bizonylatot mérte. A review futtatva mutatta meg: a
 * fizetett, az érvénytelen és a leírt bizonylat is a teljes végösszeggel állt
 * a listán — a „Fizetve" szűrőn MINDEN sor hamisat mondott —, és egy fizetés
 * után jóváírt bizonylaton a képernyő tartozást mutatott ott, ahol az
 * ügyfélnek járt vissza pénz.
 *
 * @return array<string, mixed>
 */
function document_props(object $test, string $id): array
{
    return $test->withSession($test->session)->get("/admin/documents/{$id}")->viewData('page')['props']['document'];
}

it('NYITOTT: a tartozás a jóváírással csökkentett fennálló', function () {
    $id = ($this->finalized)();
    $huf = app(Currencies::class)->get('HUF');
    app(BillingDocuments::class)->credit($id, Money::of(1_000, $huf), 'teszt', 'c-'.Str::random(8));

    $doc = document_props($this, $id);
    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect($doc['owed'])->toBe(Money::of(15_510, $huf)->displayIn('en'))
        ->and($doc['creditedAfterPayment'])->toBeNull()
        ->and($doc['writtenOff'])->toBeNull()
        ->and($row['owed'])->toBe(Money::of(15_510, $huf)->displayIn('en'));
});

it('FIZETVE: nincs tartozás', function () {
    $id = ($this->finalized)();
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    $doc = document_props($this, $id);
    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect($doc['owed'])->toBe(Money::of(0, app(Currencies::class)->get('HUF'))->displayIn('en'))
        ->and($doc['creditedAfterPayment'])->toBeNull()
        ->and($row['owed'])->toBe($doc['owed']);
});

it('FIZETVE, UTÁNA JÓVÁÍRVA: nincs tartozás, és a jóváírás TÉNYKÉNT áll — nem teendőként', function () {
    // A legrosszabb eset az első alakban: tartozás ott, ahol az ügyfélnek
    // jár vissza pénz. Az összeg a jóváírás-sorokból jön (`refund_due_minor`),
    // nem a `credited`-ből: egy fizetés ELŐTT kiadott jóváírás a követelést
    // csökkentette, nem visszatérítés.
    //
    // És a második kör: TÉNY, nem teendő. A Payments visszatérítése nem kötődik
    // a jóváírás-sorhoz, tehát egy már kifizetett visszatérítés is örökre
    // „visszatérítendőként" állt volna — és egy második kolléga újra kifizeti.
    // A mező neve ezért azt mondja, ami igaz: fizetés után jóváírva.
    $id = ($this->finalized)();
    $huf = app(Currencies::class)->get('HUF');
    app(BillingDocuments::class)->credit($id, Money::of(500, $huf), 'fizetés előtt', 'c-'.Str::random(8));
    app(BillingDocuments::class)->markPaid($id, 'pay-1');
    app(BillingDocuments::class)->credit($id, Money::of(1_000, $huf), 'fizetés után', 'c-'.Str::random(8));

    $doc = document_props($this, $id);
    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect($doc['owed'])->toBe(Money::of(0, $huf)->displayIn('en'))
        ->and($doc['creditedAfterPayment'])->toBe(Money::of(1_000, $huf)->displayIn('en'))
        ->and($row['creditedAfterPayment'])->toBe(Money::of(1_000, $huf)->displayIn('en'))
        ->and($doc)->not->toHaveKey('refundDue');
});

it('ÉRVÉNYTELEN: nincs tartozás — soha nem is volt', function () {
    $id = ($this->finalized)();
    app(BillingDocuments::class)->void($id, 'teszt');

    expect(document_props($this, $id)['owed'])->toBe(Money::of(0, app(Currencies::class)->get('HUF'))->displayIn('en'));
});

it('LEÍRVA: a tartozás nem nulla, hanem MÁS kategória; a leírt nettó és a váró ÁFA külön áll', function () {
    // A második kör: „tartozás 0" ütközött a ledgerrel, amíg az ÁFA nincs
    // visszafordítva — a tulajdonos döntése szerint az ilyen követelés
    // továbbra is követelés, és az 1200 nem nulla. Null, a státusz mondja ki,
    // hogy leírva; és a LISTA is jelzi a váró ÁFÁ-t, nem csak a részletnézet.
    // A tulajdonos 1/b döntése: a leírás a NETTÓT vezeti ki, az ÁFA a
    // követelésen marad a visszafordításig. A képernyőnek ezt kell mondania:
    // beszedni nincs mit, leírtunk ennyit, és ennyi adó vár még emberre.
    $id = ($this->finalized)();
    $huf = app(Currencies::class)->get('HUF');
    app(BillingDocuments::class)->writeOff($id, 'behajthatatlan');

    $before = document_props($this, $id);

    app(BillingDocuments::class)->reverseVat($id, 'Áfa tv. 77. § (7) ellenőrizve', 'sso-anna');

    $after = document_props($this, $id);

    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect($before['owed'])->toBeNull()
        ->and($before['owedLabel'])->toBe('written_off')
        ->and($before['writtenOff'])->toBe(Money::of(13_000, $huf)->displayIn('en'))
        ->and($before['taxAwaitingReversal'])->toBe(Money::of(3_510, $huf)->displayIn('en'))
        ->and($after['taxAwaitingReversal'])->toBeNull()
        ->and($row['owed'])->toBeNull()
        ->and($row['taxAwaitingReversal'])->toBeNull();
});

it('LEÍRVA, visszafordítás ELŐTT: a lista is mutatja a váró ÁFÁ-t', function () {
    $id = ($this->finalized)();
    app(BillingDocuments::class)->writeOff($id, 'behajthatatlan');

    $row = $this->withSession($this->session)->get('/admin/documents')->viewData('page')['props']['documents'][0];

    expect($row['taxAwaitingReversal'])->toBe(Money::of(3_510, app(Currencies::class)->get('HUF'))->displayIn('en'));
});

it('PISZKOZAT: a tartozás NINCS még — nem nulla, hanem nem értelmezett', function () {
    $id = $this->createBillingDocument($this->tenant->id, 'HUF');

    $doc = document_props($this, $id);

    expect($doc['owed'])->toBeNull()->and($doc['owedLabel'])->toBe('not_yet');
});

it('kézi ellenőrzésre váró adónál nincs kulcs és jogalap — nem „0%"', function () {
    // A `manual_review` mellett a sor `rate_bps`-e 0, és a kód maga mondja ki
    // (DatabaseFiscalIssuance), hogy ez a „0" POZITÍV állítás volna: nulla
    // kulccsal adózik. A képernyő nem állíthat olyat, amit a számlázó
    // megtagad kimondani.
    $id = $this->createBillingDocument($this->tenant->id, 'HUF');
    // The shape the schema allows for a review: a reason, and no place of
    // supply and no rate id — `rate_bps` is 0 because nothing was decided.
    DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $id,
        'tax_rate_id' => null, 'treatment' => 'manual_review', 'place_of_supply' => null, 'rate_bps' => 0,
        'reference' => 'manual review', 'review_reason' => 'insufficient_evidence',
        'grounds' => 'customer_declaration', 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tax = $this->withSession($this->session)->get("/admin/documents/{$id}")->viewData('page')['props']['tax'];

    expect($tax)->toBe(['treatment' => 'manual_review', 'rate' => null, 'reference' => null]);
});
