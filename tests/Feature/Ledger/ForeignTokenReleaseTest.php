<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\AwaitingEarlierEvent;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Eurós token-kötelezettség a főkönyvben (M6.14).
 *
 * A 2300 előre kifizetett szolgáltatás: a forintértéke a vásárlás könyvelt
 * értéke, és a felhasználás abból szabadít fel — új átváltás és árfolyam-
 * különbözet nélkül, maradvány nélkül.
 */
beforeEach(function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->tenant = Tenant::create(['slug' => 'eur-tokens', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->posting = app(PostLedgerEntries::class);

    $this->quote = fn (string $date, string $rate) => DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => $date.'T09:20:00Z', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->purchase = fn (string $document, int $net, int $tax, string $at) => $this->posting->handle(new OutboxEvent('token_package.purchased', [
        'billing_document_id' => $document, 'total_minor' => $net + $tax, 'tax_minor' => $tax, 'currency' => 'EUR', 'occurred_at' => $at,
    ], TokenPackageEvents::idFor('token_package.purchased', $document), $this->tenant->id));

    $this->release = fn (?string $document, int $amount, string $at, string $event = 'tokens.consumed', ?string $id = null) => $this->posting->handle(new OutboxEvent($event, [
        'wallet_id' => 'w', 'billing_document_id' => $document, 'amount_minor' => $amount, 'currency' => 'EUR', 'occurred_at' => $at,
    ], $id ?? (string) Str::uuid(), $this->tenant->id));

    $this->huf = fn (string $account): int => (int) DB::table('journal_lines')->where('account_code', $account)
        ->sum(DB::raw('case when debit_minor > 0 then huf_amount_minor else -huf_amount_minor end'));
});

afterEach(fn () => Carbon::setTestNow());

it('a felhasználás a vásárlás jegyzését idézi, nem a saját napjáét', function () {
    ($this->quote)('2026-08-10', '400');
    ($this->quote)('2026-08-14', '410');
    $document = (string) Str::uuid();

    ($this->purchase)($document, 10_000, 2_700, '2026-08-10T10:00:00+00:00');
    ($this->release)($document, 2_500, '2026-08-14T10:00:00+00:00');

    $entry = DB::table('journal_entries')->where('description', 'Tokens consumed')->first();

    expect((string) $entry->fx_quote_date)->toBe('2026-08-10')
        ->and((string) $entry->fx_rate_id)->toBe((string) DB::table('fx_rates')->where('quote_date', '2026-08-10')->value('id'))
        // Az IDŐSZAK a felhasználásé.
        ->and(substr((string) $entry->occurred_at, 0, 10))->toBe('2026-08-14')
        ->and(($this->huf)('4200'))->toBe(-10_000);
});

it('friss jegyzés nélkül is könyvel: a felszabadítás nem vált át semmit', function () {
    ($this->quote)('2026-08-10', '400');
    $document = (string) Str::uuid();
    ($this->purchase)($document, 10_000, 2_700, '2026-08-10T10:00:00+00:00');

    // Fél évvel később, a max_stale_days-en messze túl.
    ($this->release)($document, 10_000, '2027-02-10T10:00:00+00:00');

    expect(($this->huf)('4200'))->toBe(-40_000)->and(($this->huf)('2300'))->toBe(0);
});

it('a vásárlás könyvelése előtt a felszabadítás vár', function () {
    ($this->quote)('2026-08-10', '400');
    $document = (string) Str::uuid();

    expect(fn () => ($this->release)($document, 100, '2026-08-10T10:00:00+00:00'))->toThrow(AwaitingEarlierEvent::class);
    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('bizonylat nélküli eurós felszabadítás hiba, nem becslés', function () {
    ($this->quote)('2026-08-10', '400');

    expect(fn () => ($this->release)(null, 100, '2026-08-10T10:00:00+00:00'))->toThrow(UnmappedLedgerEvent::class);
});

it('az eladottnál több nem szabadítható fel, és a visszautasítás után a lot érintetlen', function () {
    ($this->quote)('2026-08-10', '400');
    $document = (string) Str::uuid();
    ($this->purchase)($document, 1_000, 270, '2026-08-10T10:00:00+00:00');

    expect(fn () => ($this->release)($document, 1_001, '2026-08-10T11:00:00+00:00'))->toThrow(RuntimeException::class, 'liability');

    expect((int) DB::table('fx_lots')->where('account_code', '2300')->value('amount_remaining_minor'))->toBe(1_000)
        ->and(DB::table('journal_entries')->count())->toBe(1);
});

it('ugyanaz az esemény másodszor nem könyvel és a lotból sem vesz el', function () {
    ($this->quote)('2026-08-10', '400');
    $document = (string) Str::uuid();
    $event = (string) Str::uuid();
    ($this->purchase)($document, 1_000, 270, '2026-08-10T10:00:00+00:00');

    ($this->release)($document, 400, '2026-08-10T11:00:00+00:00', 'tokens.consumed', $event);
    expect(($this->release)($document, 400, '2026-08-10T11:00:00+00:00', 'tokens.consumed', $event))->toBeNull();

    expect((int) DB::table('fx_lots')->where('account_code', '2300')->value('amount_remaining_minor'))->toBe(600);
});

it('két rendelés felszabadítása nem keveredik: mindegyik a saját árfolyamán', function () {
    ($this->quote)('2026-08-10', '400');
    ($this->quote)('2026-08-14', '410');
    [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];

    ($this->purchase)($first, 1_000, 0, '2026-08-10T10:00:00+00:00');
    ($this->purchase)($second, 1_000, 0, '2026-08-14T10:00:00+00:00');
    ($this->release)($second, 1_000, '2026-08-14T11:00:00+00:00');

    expect(($this->huf)('4200'))->toBe(-4_100)->and(($this->huf)('2300'))->toBe(-4_000);
});

it('a fordulónapi átértékelés a 2300-at nem érinti', function () {
    ($this->quote)('2026-12-10', '400');
    ($this->quote)('2026-12-31', '410');
    Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));
    $document = (string) Str::uuid();
    ($this->purchase)($document, 10_000, 2_700, '2026-12-10T10:00:00+00:00');

    $this->artisan('ventpay:revalue-fx', ['--date' => '2026-12-31', '--mode' => 'test'])->assertSuccessful();

    // A követelés (1200) igen: 127,00 × 10 Ft.
    expect(($this->huf)('1200'))->toBe(52_070)
        ->and(($this->huf)('2300'))->toBe(-40_000)
        ->and((int) DB::table('fx_lots')->where('account_code', '2300')->value('huf_remaining_minor'))->toBe(40_000);
});

it('a forintos felszabadítás változatlan: nem vár és nem nyit lotot', function () {
    $this->posting->handle(new OutboxEvent('tokens.consumed', [
        'wallet_id' => 'w', 'amount_minor' => 500, 'currency' => 'HUF', 'occurred_at' => '2026-08-10T10:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    expect(($this->huf)('4200'))->toBe(-500)->and(DB::table('fx_lots')->count())->toBe(0);
});

it('TULAJDONSÁG: a részek forintja bitre a vásárlás forintja, bármilyen darabolásban és árfolyam-mozgásban', function () {
    mt_srand(20270101);

    for ($round = 0; $round < 25; $round++) {
        $day = sprintf('2026-%02d-%02d', 1 + intdiv($round, 25), 1 + $round);
        ($this->quote)($day, sprintf('%d.%02d', mt_rand(330, 450), mt_rand(0, 99)));

        $document = (string) Str::uuid();
        $net = mt_rand(1, 250_000);
        ($this->purchase)($document, $net, mt_rand(0, 60_000), $day.'T10:00:00+00:00');

        $booked = (int) DB::table('fx_lots')->where('billing_document_id', $document)->where('account_code', '2300')->value('huf_remaining_minor');
        $released = 0;
        $before = ($this->huf)('4200');

        while ($released < $net) {
            $part = mt_rand(0, 3) === 0 ? $net - $released : mt_rand(1, $net - $released);
            ($this->release)($document, $part, '2026-06-01T10:00:00+00:00', mt_rand(0, 1) === 0 ? 'tokens.consumed' : 'tokens.expired');
            $released += $part;
        }

        expect($before - ($this->huf)('4200'))->toBe($booked, "round {$round}: 4200")
            ->and(($this->huf)('2300'))->toBe(0, "round {$round}: 2300");
    }

    expect(DB::table('journal_entries')->where('description', 'like', 'Realised exchange%')->count())->toBe(0);
});
