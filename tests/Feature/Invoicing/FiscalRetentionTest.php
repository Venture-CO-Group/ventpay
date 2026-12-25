<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Fiscal\FiscalArchiveLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * M6.6b — a nyolcéves horizont (HUMAN-QUEUE #10, #12, #50). A számviteli
 * megőrzés a pénzügyi év végétől számít, egy év biztonsági ráhagyással
 * (HUMAN-QUEUE #79): egy év sorai a tizedik év január 1-jétől törölhetők. Tranzakció nélkül, mert a takarítás az owner
 * kapcsolaton fut.
 */
beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow(Carbon::parse('2026-09-27T10:00:00', 'Europe/Budapest'));

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->account, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function fiscal_issued_on(string $moment): array
{
    $documentId = test()->createBillingDocument(test()->tenant->id, 'HUF');
    $id = (string) Str::uuid();
    $reference = 'ventvault-pending/'.test()->tenant->id.'/'.$id.'.pdf';
    Storage::disk('local')->put($reference, '%PDF-1.4 teszt');

    DB::table('fiscal_documents')->insert([
        'id' => $id, 'tenant_id' => test()->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => test()->account, 'kind' => 'invoice', 'state' => 'issued', 'number' => 'T-'.substr($id, 0, 8), 'external_id' => 'X-'.substr($id, 0, 8),
        'idempotency_key' => 'k-'.$id, 'issued_at' => Carbon::parse($moment), 'pdf_reference' => $reference,
        'created_at' => Carbon::parse($moment), 'updated_at' => Carbon::parse($moment),
    ]);

    return [$id, $reference];
}

function audit_on(string $moment): string
{
    $id = (string) Str::uuid();
    DB::table('audit_logs')->insert([
        'id' => $id, 'tenant_id' => test()->tenant->id, 'actor_type' => 'system', 'action' => 'teszt.muvelet',
        'resource_type' => 'teszt', 'created_at' => Carbon::parse($moment),
    ]);

    return $id;
}

it('a horizont előtti számla-PDF törlődik, a hivatkozás megjelölve; a nyolc éven belüli marad', function () {
    [$old, $oldPath] = fiscal_issued_on('2016-12-31T10:00:00Z');
    [$kept, $keptPath] = fiscal_issued_on('2017-01-02T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($keptPath);

    expect(DB::table('fiscal_documents')->where('id', $old)->value('pdf_reference'))->toBe('[retention]')
        ->and(DB::table('fiscal_documents')->where('id', $kept)->value('pdf_reference'))->toBe($keptPath)
        // A sor maga marad: a számla száma és állapota a nyilvántartás része.
        ->and(DB::table('fiscal_documents')->where('id', $old)->exists())->toBeTrue();
});

it('a horizont előtti audit törlődik, a nyolc éven belüli marad', function () {
    $old = audit_on('2016-06-01T10:00:00Z');
    $kept = audit_on('2017-03-01T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect(DB::table('audit_logs')->where('id', $old)->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->where('id', $kept)->exists())->toBeTrue();
});

it('a próbafuttatás semmit nem töröl', function () {
    [, $oldPath] = fiscal_issued_on('2016-12-31T10:00:00Z');
    $old = audit_on('2016-06-01T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--dry-run' => true])->assertSuccessful();

    Storage::disk('local')->assertExists($oldPath);
    expect(DB::table('audit_logs')->where('id', $old)->exists())->toBeTrue();
});

it('a horizontot a konfiguráció adja, és nyolcnál rövidebbet nem fogad el', function () {
    config()->set('ventpay.retention.fiscal_years', 5);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertFailed();
});

it('az évhatár a bérlő naptára szerint van, nem UTC szerint', function () {
    // Budapesten 2017. január 1. 00:30 — UTC-ben még 2016. december 31.
    [$newYear, $path] = fiscal_issued_on('2016-12-31T23:30:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    Storage::disk('local')->assertExists($path);
    expect(DB::table('fiscal_documents')->where('id', $newYear)->value('pdf_reference'))->toBe($path);
});

it('egy bérlő menete nem nyúl a másik bérlő soraihoz — akkor sem, ha az owner megkerüli az RLS-t', function () {
    [$mine, $minePath] = fiscal_issued_on('2016-06-01T10:00:00Z');

    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    // A másik bérlőnek is van egy régi PDF-je. Bérlői szűrés nélkül az első
    // bérlő menete ezt is látná, és a saját bérlőjére kötött archívum
    // elutasítaná — a parancs hibával lépne ki.
    $alpha = [$this->tenant, $this->account];
    [, $otherPath] = app(TenantContext::class)->runFor($other->id, function () use ($other) {
        $this->tenant = $other;
        $this->account = (string) Str::uuid();
        DB::table('invoicer_accounts')->insert([
            'id' => $this->account, 'tenant_id' => $other->id, 'provider' => 'null',
            'display_name' => 'Béta', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return fiscal_issued_on('2016-06-01T10:00:00Z');
    }, Mode::Test);
    [$this->tenant, $this->account] = $alpha;

    $otherAudit = (string) Str::uuid();
    app(TenantContext::class)->runFor($other->id, fn () => DB::table('audit_logs')->insert([
        'id' => $otherAudit, 'tenant_id' => $other->id, 'actor_type' => 'system', 'action' => 'teszt.muvelet',
        'resource_type' => 'teszt', 'created_at' => Carbon::parse('2016-06-01T10:00:00Z'),
    ]), Mode::Test);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    // Mindkettő a saját bérlője menetében ment el — egyik sem hibával.
    Storage::disk('local')->assertMissing($minePath);
    Storage::disk('local')->assertMissing($otherPath);
    expect(app(TenantContext::class)->runFor($other->id, fn () => DB::table('audit_logs')->where('id', $otherAudit)->exists(), Mode::Test))->toBeFalse();
});

it('az audit-határ bérlőnként a saját naptára szerint van — eltérő időzónánál is', function () {
    // Ugyanaz a pillanat: Kiritimatin (UTC+14) már 2017, Los Angelesben még 2016.
    $moment = Carbon::parse('2016-12-31T12:00:00Z');
    $east = Tenant::create(['slug' => 'kelet', 'name' => 'Kelet', 'timezone' => 'Pacific/Kiritimati']);
    $west = Tenant::create(['slug' => 'nyugat', 'name' => 'Nyugat', 'timezone' => 'America/Los_Angeles']);
    $rows = [];

    foreach ([$east, $west] as $tenant) {
        $rows[$tenant->id] = (string) Str::uuid();
        app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('audit_logs')->insert([
            'id' => $rows[$tenant->id], 'tenant_id' => $tenant->id, 'actor_type' => 'system', 'action' => 'teszt.muvelet',
            'resource_type' => 'teszt', 'created_at' => $moment,
        ]), Mode::Test);
    }

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    $exists = fn ($tenant) => app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('audit_logs')->where('id', $rows[$tenant->id])->exists(), Mode::Test);

    expect($exists($east))->toBeTrue()
        ->and($exists($west))->toBeFalse();
});

it('a régi számla PDF-je marad, amíg egy újabb, megőrzendő helyesbítő hivatkozik rá', function () {
    [$invoice, $invoicePath] = fiscal_issued_on('2016-06-01T10:00:00Z');
    $billingDocument = (string) DB::table('fiscal_documents')->where('id', $invoice)->value('billing_document_id');

    $correction = (string) Str::uuid();
    DB::table('fiscal_documents')->insert([
        'id' => $correction, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $billingDocument,
        'invoicer_account_id' => $this->account, 'kind' => 'storno', 'state' => 'issued', 'number' => 'H-1', 'external_id' => 'XH-1',
        'idempotency_key' => 'k-'.$correction, 'issued_at' => Carbon::parse('2020-03-01T10:00:00Z'),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    Storage::disk('local')->assertExists($invoicePath);
});

it('nyomot hagy: a törlésről maintenance_runs sor, a PDF-ről bérlői audit', function () {
    fiscal_issued_on('2016-06-01T10:00:00Z');
    audit_on('2016-06-01T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect(DB::table('maintenance_runs')->where('command', 'ventpay:prune-fiscal')->pluck('target')->sort()->values()->all())
        ->toBe(['audit_logs', 'invoice_pdfs'])
        ->and(DB::table('audit_logs')->where('action', 'fiscal_document.pdf_discarded')->count())->toBe(1);
});

it('másodszor futtatva semmit nem töröl újra', function () {
    fiscal_issued_on('2016-06-01T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();
    $this->artisan('ventpay:prune-fiscal', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('0 invoice PDF(s) removed');
});

it('az elfelejtett vevő megőrzött adata a horizonton túl megy, a horizonton belüli számla mellett marad', function () {
    [$old] = fiscal_issued_on('2016-06-01T10:00:00Z');
    [$recent] = fiscal_issued_on('2025-06-01T10:00:00Z');

    $customerOf = fn (string $fiscal): string => (string) DB::table('billing_documents')
        ->where('id', DB::table('fiscal_documents')->where('id', $fiscal)->value('billing_document_id'))->value('customer_id');

    foreach ([$old, $recent] as $fiscal) {
        DB::table('fiscal_buyers')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $customerOf($fiscal),
            'name' => 'Megőrzött Vevő', 'country' => 'HU', 'postal_code' => '1011', 'city' => 'Budapest',
            'street' => 'Fő utca 1.', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect(DB::table('fiscal_buyers')->where('customer_id', $customerOf($old))->exists())->toBeFalse()
        ->and(DB::table('fiscal_buyers')->where('customer_id', $customerOf($recent))->exists())->toBeTrue();
});

it('a megőrzött vevő marad, ha egy bizonylatához még nincs kiállított számla', function () {
    // Egy régi, lezárt bizonylat, aminek a számlája még nem jött létre
    // (aszinkron kiállítás, hiányzó számlázó fiók): a számla ebből a sorból
    // épülne, tehát nem mehet el.
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    DB::table('fiscal_buyers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $customerId,
        'name' => 'Megőrzött Vevő', 'country' => 'HU', 'postal_code' => '1011', 'city' => 'Budapest',
        'street' => 'Fő utca 1.', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect(DB::table('fiscal_buyers')->where('customer_id', $customerId)->exists())->toBeTrue();
});

it('egy régen félbehagyott számla nem tartja meg örökre a vevőadatot', function () {
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $this->account, 'kind' => 'invoice', 'state' => 'abandoned',
        'idempotency_key' => 'k-felbe', 'created_at' => Carbon::parse('2016-03-01T10:00:00Z'), 'updated_at' => now(),
    ]);
    DB::table('fiscal_buyers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $customerId,
        'name' => 'Megőrzött Vevő', 'country' => 'HU', 'postal_code' => '1011', 'city' => 'Budapest',
        'street' => 'Fő utca 1.', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect(DB::table('fiscal_buyers')->where('customer_id', $customerId)->exists())->toBeFalse();
});

it('S2: a ventpay:prune-fiscal ugyanazt a bérlőnkénti zárat veszi, mint az archívum-áthelyezés', function () {
    // NEM `ventvault-pending/` alakú hivatkozás — az ilyen a KONFIGURÁLT
    // archívumon (itt a próbán) megy át, nem a mindig elérhető pending
    // olvasón (SHOULD #3). A zár viszont a hivatkozás alakjától függetlenül,
    // a SELECT előtt már áll.
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $old = (string) Str::uuid();
    DB::table('fiscal_documents')->insert([
        'id' => $old, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $this->account, 'kind' => 'invoice', 'state' => 'issued',
        'number' => 'T-'.substr($old, 0, 8), 'external_id' => 'X-'.substr($old, 0, 8),
        'idempotency_key' => 'k-'.$old, 'issued_at' => Carbon::parse('2016-12-31T10:00:00Z'),
        'pdf_reference' => 'ventvault/mar-athelyezve.pdf',
        'created_at' => Carbon::parse('2016-12-31T10:00:00Z'), 'updated_at' => Carbon::parse('2016-12-31T10:00:00Z'),
    ]);

    // A discard()-ot lecseréljük egy próbára: amíg a prune a törlés
    // KÖZEPÉN van, egy MÁSIK kapcsolatról (a `pgsql_owner`-től különböző,
    // alapértelmezett) megpróbáljuk ugyanazt a zárat venni. Ha a prune
    // valóban tartja, a próbálkozás nem sikerül.
    $probe = new class($this->tenant->id) implements DocumentArchive
    {
        public ?bool $heldDuringDiscard = null;

        public function __construct(private readonly string $tenantId) {}

        public function store(string $fiscalDocumentId, PdfResult $pdf): string
        {
            throw new RuntimeException('not used in this test');
        }

        public function retrieve(string $reference): PdfResult
        {
            throw new RuntimeException('not used in this test');
        }

        public function discard(string $reference): void
        {
            $attempt = DB::connection()->selectOne(
                'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
                [FiscalArchiveLock::NAMESPACE, $this->tenantId],
            );

            $this->heldDuringDiscard = ! $attempt->taken;

            if ($attempt->taken) {
                // Ne maradjon zár, ha véletlenül mégis sikerült — nem ezt
                // méri a teszt, csak a mellékhatását takarítja el.
                DB::connection()->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
                    FiscalArchiveLock::NAMESPACE, $this->tenantId,
                ]);
            }
        }
    };

    app()->instance(DocumentArchive::class, $probe);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect($probe->heldDuringDiscard)->toBeTrue();

    // Utána szabad — a prune elengedte, ahogy végzett.
    $after = DB::connection()->selectOne(
        'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
        [FiscalArchiveLock::NAMESPACE, $this->tenant->id],
    );

    expect($after->taken)->toBeTrue();

    DB::connection()->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
        FiscalArchiveLock::NAMESPACE, $this->tenant->id,
    ]);
});

it('SHOULD #3: egy lejárt, MÉG pending hivatkozású sor a driver-váltás UTÁN is törölhető', function () {
    // A konfigurált driver 'ventvault' — mintha valaki már átbillentette
    // volna a kapcsolót —, DE ez a sor még sosem ment át: a hivatkozása
    // `ventvault-pending/…`. A törlésnek EZT a KÖZTUDOTT pending olvasón
    // keresztül kell mennie, nem a (ma mindig elutasító) konfigurált
    // archívumon — különben egy switch utáni, még át nem helyezett sor
    // soha többé nem lenne törölhető.
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    [$old, $oldPath] = fiscal_issued_on('2016-12-31T10:00:00Z');

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    Storage::disk('local')->assertMissing($oldPath);
    expect(DB::table('fiscal_documents')->where('id', $old)->value('pdf_reference'))->toBe('[retention]');
});

it('SHOULD #3: egy már ÁTHELYEZETT (nem pending) sor a KONFIGURÁLT archívumon át törlődik', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    $old = (string) Str::uuid();
    DB::table('fiscal_documents')->insert([
        'id' => $old, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'invoicer_account_id' => $this->account, 'kind' => 'invoice', 'state' => 'issued',
        'number' => 'T-'.substr($old, 0, 8), 'external_id' => 'X-'.substr($old, 0, 8),
        'idempotency_key' => 'k-'.$old, 'issued_at' => Carbon::parse('2016-12-31T10:00:00Z'),
        'pdf_reference' => 'ventvault/mar-athelyezve.pdf',
        'created_at' => Carbon::parse('2016-12-31T10:00:00Z'), 'updated_at' => Carbon::parse('2016-12-31T10:00:00Z'),
    ]);

    $discardedWith = null;

    $fake = new class($discardedWith) implements DocumentArchive
    {
        public ?string $discardedWith = null;

        public function store(string $fiscalDocumentId, PdfResult $pdf): string
        {
            throw new RuntimeException('not used in this test');
        }

        public function retrieve(string $reference): PdfResult
        {
            throw new RuntimeException('not used in this test');
        }

        public function discard(string $reference): void
        {
            $this->discardedWith = $reference;
        }
    };

    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:prune-fiscal', ['--force' => true])->assertSuccessful();

    expect($fake->discardedWith)->toBe('ventvault/mar-athelyezve.pdf')
        ->and(DB::table('fiscal_documents')->where('id', $old)->value('pdf_reference'))->toBe('[retention]');
});

it('v1.38.1: NINCS ütemezve — az ütemező konténerben nincs owner-jelszó; kézi ops-futás (HUMAN-QUEUE #174, tulajdonosi döntés 2026-12-25)', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'ventpay:prune-fiscal'));

    expect($event)->toBeNull();
});
