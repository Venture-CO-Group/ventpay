<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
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
 * ADR 0011, tulajdonosi döntés (2026-10-15): „kell átértékelés". A nyitott
 * devizás pozíció a fordulónapi jegyzésen értékelődik, a különbözet forintban
 * a 4800/5400-ra megy, és a lot az új értéket viszi tovább — a későbbi
 * kiegyenlítés már csak a fordulónap UTÁNI elmozdulást realizálja.
 */
beforeEach(function () {
    // A lot „a fordulónapig nyitott” kérdése az óráé (`created_at`): a valódi
    // órával ez a fájl 2027-01-01-től pirosra váltott.
    Carbon::setTestNow(Carbon::parse('2026-12-20T10:00:00Z'));
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->tenant = Tenant::create(['slug' => 'reval-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->posting = app(PostLedgerEntries::class);

    $this->quote = fn (string $date, string $rate) => DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => $date.'T09:20:00Z', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('a nyitott devizás követelés a fordulónapon átértékelődik, és a kiegyenlítés utána már nem realizál', function () {
    ($this->quote)('2026-12-10', '400');
    ($this->quote)('2026-12-31', '410');
    ($this->quote)('2027-01-05', '410');
    $documentId = (string) Str::uuid();

    $this->posting->handle(new OutboxEvent('billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-12-10T10:00:00+00:00',
    ], FinalizedEvent::idFor($documentId), $this->tenant->id));

    $this->artisan('ventpay:revalue-fx', ['--date' => '2026-12-31', '--mode' => 'test'])->assertSuccessful();

    $revaluation = DB::table('journal_entries')->where('description', 'Exchange revaluation gain')->first();

    expect($revaluation)->not->toBeNull()
        ->and((string) $revaluation->currency)->toBe('HUF')
        ->and((string) $revaluation->realises_currency)->toBe('EUR')
        ->and((int) DB::table('journal_lines')->where('journal_entry_id', $revaluation->id)->where('account_code', '4800')->value('credit_minor'))->toBe(1_270)
        ->and((int) DB::table('fx_lots')->sum('huf_remaining_minor'))->toBe(52_070);

    // Ugyanarra a napra másodszor semmi.
    $this->artisan('ventpay:revalue-fx', ['--date' => '2026-12-31', '--mode' => 'test'])->assertSuccessful();
    expect(DB::table('journal_entries')->where('description', 'like', 'Exchange revaluation%')->count())->toBe(1);

    // A fordulónapi árfolyamon érkező fizetés már nem realizál különbözetet.
    $this->posting->handle(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(), 'billing_document_id' => $documentId, 'amount_minor' => 12_700, 'currency' => 'EUR',
        'occurred_at' => '2027-01-05T10:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    expect(DB::table('journal_entries')->where('description', 'like', 'Realised exchange%')->count())->toBe(0)
        ->and((int) DB::table('journal_lines')->sum(DB::raw("case when account_code = '1200' then huf_amount_minor * (case when debit_minor > 0 then 1 else -1 end) else 0 end")))->toBe(0);
});

it('a visszajáró (2400) drágább árfolyamon kifizetve árfolyamveszteség — és a lotos tétel nem sztornózható magában', function () {
    ($this->quote)('2026-08-10', '400');
    ($this->quote)('2026-08-14', '410');
    $documentId = (string) Str::uuid();
    $paymentId = (string) Str::uuid();

    $this->posting->handle(new OutboxEvent('billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-10T10:00:00+00:00',
    ], FinalizedEvent::idFor($documentId), $this->tenant->id));

    // A helyesbítő a 2400-on visszajárót nyit 400-on (12 700 × 400 = 50 800).
    $this->posting->handle(new OutboxEvent('billing_document.credited', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700,
        'receivable_relief_minor' => 0, 'refund_due_minor' => 12_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-10T11:00:00+00:00', 'ledger_fx_as_of' => '2026-08-10T11:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    // A visszatérítés 410-en megy ki: 52 070 Ft — 1 270 Ft-tal több, mint amit a kötelezettség vitt.
    $this->posting->handle(new OutboxEvent('payment.refunded', [
        'payment_id' => $paymentId, 'ledger_billing_document_id' => $documentId, 'amount_minor' => 12_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-14T10:00:00+00:00', 'ledger_fx_as_of' => '2026-08-14T10:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    $loss = DB::table('journal_entries')->where('description', 'Realised exchange loss')->first();

    expect($loss)->not->toBeNull()
        ->and((int) DB::table('journal_lines')->where('journal_entry_id', $loss->id)->where('account_code', '5400')->value('debit_minor'))->toBe(1_270)
        ->and((int) DB::table('journal_lines')->sum(DB::raw("case when account_code = '2400' then huf_amount_minor * (case when debit_minor > 0 then 1 else -1 end) else 0 end")))->toBe(0);

    $refundEntry = (string) DB::table('journal_entries')->where('description', 'Refund paid out')->value('id');

    expect(fn () => app(LedgerPoster::class)->reverse($refundEntry, 'próba'))
        ->toThrow(RuntimeException::class, 'exchange position');
});

it('a szolgáltatói egyenleg (1100) is átértékelődik — a devizánkénti forint-egyenleget nem szennyezi', function () {
    ($this->quote)('2026-12-10', '400');
    ($this->quote)('2026-12-31', '410');
    $documentId = (string) Str::uuid();

    $this->posting->handle(new OutboxEvent('billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-12-10T10:00:00+00:00',
    ], FinalizedEvent::idFor($documentId), $this->tenant->id));
    $this->posting->handle(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(), 'billing_document_id' => $documentId, 'amount_minor' => 12_700, 'currency' => 'EUR',
        'occurred_at' => '2026-12-10T11:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    $this->artisan('ventpay:revalue-fx', ['--date' => '2026-12-31', '--mode' => 'test'])->assertSuccessful();

    $poster = app(LedgerPoster::class);
    $gain = DB::table('journal_entries')->where('description', 'Exchange revaluation gain')->first();

    expect($gain)->not->toBeNull()
        ->and((int) DB::table('journal_lines')->where('journal_entry_id', $gain->id)->where('account_code', '1100')->value('debit_minor'))->toBe(1_270)
        ->and($gain->fx_rate_id)->not->toBeNull()
        ->and($poster->balance('1100', 'HUF')->amountMinor)->toBe(0)
        ->and($poster->balance('1100', 'EUR')->amountMinor)->toBe(12_700);
});
