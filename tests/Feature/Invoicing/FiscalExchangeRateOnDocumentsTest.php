<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A devizás fiskális bizonylat az árfolyamával megy ki (M6.16) — azzal a
 * jegyzéssel, amelyiken a főkönyv ugyanazt az eseményt könyveli.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    // 23:30 UTC = másnap 00:30 Budapesten: a bérlő napja dönt, nem az UTC-é.
    Carbon::setTestNow(Carbon::parse('2026-11-10T23:30:00Z'));

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz',
        'active' => true, 'livemode' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->quote = function (string $day, string $rate): string {
        DB::table('fx_rates')->insert([
            'id' => $id = (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $day,
            'source' => config('ventpay.fx.provider'), 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    $this->sent = fn (): array => Http::recorded(fn ($request): bool => str_contains((string) $request->body(), 'action-xmlagentxmlfile'))
        ->map(fn (array $pair): string => (string) $pair[0]->body())->values()->all();
    $this->answers = function (int ...$statuses): void {
        Http::fake(['szamlazz.example/*' => function ($request) use (&$statuses) {
            if (! str_contains((string) $request->body(), 'action-xmlagentxmlfile')) {
                return Http::response('<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>7</hibakod></xmlszamlavalasz>');
            }

            $status = array_shift($statuses) ?? 200;

            return $status === 200
                ? Http::response('<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>2026-A-'.Str::random(5).'</szamlaszam></xmlszamlavalasz>')
                : Http::response('', $status);
        }]);
    };
    $this->documents = app(BillingDocuments::class);
    $this->issuance = app(FiscalIssuance::class);
    $this->finalized = function (string $currency = 'EUR'): string {
        $id = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700, $currency);
        $this->documents->finalize($id);

        return $id;
    };
    // Lekönyveli az eseményt, és a tétel jegyzését adja vissza.
    $this->book = function (string $name): ?string {
        $event = DB::table('outbox_events')->where('name', $name)->first();
        app(PostLedgerEntries::class)->handle(new OutboxEvent(
            name: $name, payload: json_decode((string) $event->payload, true), id: (string) $event->id, tenantId: $this->tenant->id,
        ));

        return DB::table('journal_entries')->where('source_event_id', $event->id)->value('fx_rate_id');
    };
});

afterEach(fn () => Carbon::setTestNow());

it('a számla a véglegesítés bérlői napjának jegyzését viszi, és ugyanazt, mint a főkönyv', function () {
    ($this->quote)('2026-11-10', '390.000000');
    $rate = ($this->quote)('2026-11-11', '397.530000');
    ($this->answers)();

    $document = ($this->finalized)();
    $id = $this->issuance->issueFor($document);

    expect(($this->sent)()[0])->toContain('<arfolyam>397.53</arfolyam>')
        ->and(DB::table('fiscal_documents')->where('id', $id)->value('fx_rate_id'))->toBe($rate);

    expect(($this->book)('billing_document.finalized'))->toBe($rate);
});

it('a könyvelés után érkezett jegyzés nem tér el a könyvtől: a számla és a helyesbítő a KÖNYVELT árfolyamot viszi', function () {
    // Éjfél után könyvelünk, az MNB csak délelőtt jegyez: addig a tegnapi az érvényes.
    $early = ($this->quote)('2026-11-10', '390.000000');
    ($this->answers)();
    $document = ($this->finalized)();
    expect(($this->book)('billing_document.finalized'))->toBe($early);

    Carbon::setTestNow(Carbon::parse('2026-11-11T10:30:00Z'));
    ($this->quote)('2026-11-11', '397.530000');
    $this->issuance->issueFor($document);

    Carbon::setTestNow(Carbon::parse('2026-11-20T07:00:00Z'));
    $before = ($this->quote)('2026-11-19', '405.000000');
    $this->documents->credit($document, Money::of(5_000, new Currency('EUR', 2)), 'Részleges visszatérítés', 'credit-1');
    expect(($this->book)('billing_document.credited'))->toBe($before);
    Carbon::setTestNow(Carbon::parse('2026-11-20T10:30:00Z'));
    ($this->quote)('2026-11-20', '410.000000');
    $this->issuance->correctFor((string) DB::table('billing_document_credits')->where('idempotency_key', 'credit-1')->value('id'));

    [$invoice, $correction] = ($this->sent)();
    expect($invoice)->toContain('<arfolyam>390</arfolyam>')->and($correction)->toContain('<arfolyam>405</arfolyam>');
});

it('jegyzés nélkül a bizonylat vár, és a jegyzés megérkezése után kimegy', function () {
    ($this->answers)();
    $document = ($this->finalized)();

    expect(fn () => $this->issuance->issueFor($document))->toThrow(RequestNotBuildable::class);
    $row = DB::table('fiscal_documents')->where('billing_document_id', $document)->first();
    expect(($this->sent)())->toBe([])
        ->and($row->state)->toBe('pending')->and((int) $row->attempts)->toBe(1)->and($row->fx_rate_id)->toBeNull();

    ($this->quote)('2026-11-11', '397.530000');
    $this->issuance->issueFor($document);
    expect(DB::table('fiscal_documents')->where('billing_document_id', $document)->value('state'))->toBe('issued');
});

it('az újrapróbálás ugyanazt az árfolyamot állítja, akkor is, ha közben helyesbített jegyzés jött', function () {
    $first = ($this->quote)('2026-11-11', '397.530000');
    ($this->answers)(503);
    $document = ($this->finalized)();

    try {
        $this->issuance->issueFor($document);
    } catch (Throwable) {
        // A szolgáltató kiesett.
    }

    Carbon::setTestNow(now()->addMinutes(30));
    ($this->quote)('2026-11-11', '401.000000');

    $this->issuance->issueFor($document);

    expect(($this->sent)())->toHaveCount(2)->each->toContain('<arfolyam>397.53</arfolyam>')
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $document)->value('state'))->toBe('issued')
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $document)->value('fx_rate_id'))->toBe($first)
        ->and(fn () => DB::table('fiscal_documents')->where('billing_document_id', $document)->update(['fx_rate_id' => (string) Str::uuid()]))
        ->toThrow(QueryException::class);
});

it('a helyesbítő a saját napján vált, ahogy a főkönyv (#70 b)', function () {
    ($this->quote)('2026-11-11', '397.530000');
    ($this->answers)();
    $document = ($this->finalized)();
    $this->issuance->issueFor($document);

    Carbon::setTestNow(Carbon::parse('2026-11-20T10:00:00Z'));
    $later = ($this->quote)('2026-11-20', '410.000000');
    $this->documents->credit($document, Money::of(5_000, new Currency('EUR', 2)), 'Részleges visszatérítés', 'credit-1');
    $id = $this->issuance->correctFor((string) DB::table('billing_document_credits')->where('idempotency_key', 'credit-1')->value('id'));

    expect(($this->sent)()[1])->toContain('<arfolyam>410</arfolyam>')
        ->and(DB::table('fiscal_documents')->where('id', $id)->value('fx_rate_id'))->toBe($later);
});

it('a forintos bizonylat jegyzést sem kér, sem nem ír', function () {
    ($this->answers)();
    $id = $this->issuance->issueFor(($this->finalized)('HUF'));

    expect(($this->sent)()[0])->not->toContain('arfolyam')
        ->and(DB::table('fiscal_documents')->where('id', $id)->value('fx_rate_id'))->toBeNull();
});
