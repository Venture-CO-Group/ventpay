<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentBalance;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A `credited` végállapot (HUMAN-QUEUE #65, tulajdonosi döntés 2026-09-28).
 *
 * A helyesbítőkkel teljesen kivezetett, KI NEM FIZETETT bizonylat eddig
 * `open` maradt, miközben nem tartozott semmivel. Egy riport, egy export vagy
 * az admin képernyő, ami csak az állapotot olvassa, tartozást látott ott, ahol
 * nincs. A kifizetett bizonylat viszont `paid` marad: ott a pénz megjött, és a
 * helyesbítő visszajárót hozott létre, nem egy megszűnt követelést.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->documents = app(BillingDocuments::class);
    $this->huf = app(Currencies::class)->get('HUF');
});

afterEach(fn () => Carbon::setTestNow());

function credited_status_document(int $total = 12_700, int $tax = 2_700): string
{
    $documentId = test()->createFinalizableDocument(test()->tenant->id, $total, $tax);

    test()->documents->finalize($documentId);

    return $documentId;
}

it('a kifizetetlen bizonylat TELJES helyesbítése `credited` állapotba viszi', function () {
    $documentId = credited_status_document();

    $after = test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');

    expect($after->status)->toBe(DocumentStatus::Credited)
        ->and($after->status->isTerminal())->toBeTrue()
        ->and($after->outstanding()->isZero())->toBeTrue()
        ->and(DocumentBalance::of($after, Money::of(0, test()->huf))->owed?->amountMinor)->toBe(0);
});

it('a RÉSZLEGES helyesbítés nyitva hagyja', function () {
    $documentId = credited_status_document();

    $after = test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Részben', 'k-1');

    expect($after->status)->toBe(DocumentStatus::Open);
});

it('a több helyesbítőből ÖSSZEÁLLÓ teljes kivezetés az utolsónál zár', function () {
    $documentId = credited_status_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első', 'k-1');
    $after = test()->documents->credit($documentId, Money::of(7_700, test()->huf), 'Második', 'k-2');

    expect($after->status)->toBe(DocumentStatus::Credited);
});

it('a KIFIZETETT bizonylat teljes helyesbítés után is `paid` marad', function () {
    $documentId = credited_status_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    $after = test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Visszatérítés', 'k-1');

    expect($after->status)->toBe(DocumentStatus::Paid);
});

it('az állapotváltás az AUDITSORBAN is látszik', function () {
    $documentId = credited_status_document();

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');

    $changes = json_decode((string) DB::table('audit_logs')
        ->where('action', 'billing_document.credited')
        ->where('resource_id', $documentId)
        ->value('changes'), true);

    expect($changes['status_from'])->toBe('open')
        ->and($changes['status_to'])->toBe('credited');
});

it('ugyanaz a kulcs újra: csendes ismétlés, nem hiba a lezárt bizonylaton', function () {
    $documentId = credited_status_document();

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');
    $again = test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');

    expect($again->status)->toBe(DocumentStatus::Credited)
        ->and(DB::table('billing_document_credits')->where('billing_document_id', $documentId)->count())->toBe(1);
});

it('a `credited` bizonylatot nem lehet újra helyesbíteni, sem kifizetettnek jelölni', function () {
    $documentId = credited_status_document();
    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');

    expect(fn () => test()->documents->credit($documentId, Money::of(1, test()->huf), 'Még', 'k-2'))
        ->toThrow(InvalidArgumentException::class, 'credited')
        ->and(fn () => test()->documents->markPaid($documentId, 'pi_keso'))
        ->toThrow(InvalidArgumentException::class, 'credited');
});

it('az ADATBÁZIS sem enged `credited` állapotot, ami nem teljesen helyesbített', function () {
    $documentId = credited_status_document();

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['status' => 'credited']))
        ->toThrow(QueryException::class, 'billing_documents_credited_consistently');
});

it('a `credited` végállapot: a trigger nem engedi vissza `open`-be', function () {
    $documentId = credited_status_document();
    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás', 'k-1');

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['status' => 'open']))
        ->toThrow(QueryException::class, 'cannot go from credited to open');
});

it('a PISZKOZAT nem ugorhat `credited`-be', function () {
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update([
        'status' => 'credited',
        'finalized_at' => now(),
        'credited_total_minor' => 12_700,
    ]))->toThrow(QueryException::class, 'cannot go from draft to credited');
});
