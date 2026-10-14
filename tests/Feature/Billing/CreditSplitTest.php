<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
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
 * A helyesbítő két ellenszámlája a KIFIZETETT összegből (HUMAN-QUEUE #63).
 *
 * Eddig a bizonylat állapotából jött: `paid` → minden visszajáró, egyébként
 * minden követelés-kivezetés. Részfizetésnél ez némán rossz lenne — egy
 * kiegyenlített tétel másodszor kivezetve (1200), egy visszajáró, amivel senki
 * nem tartozik (2400). Most a bizonylat tárolja, mennyit fizettek, és a
 * helyesbítő előbb a még kifizetetlen részt engedi el, csak a maradékot
 * állítja visszajárónak.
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

function split_document(int $total = 12_700, int $tax = 2_700): string
{
    $documentId = test()->createFinalizableDocument(test()->tenant->id, $total, $tax);

    test()->documents->finalize($documentId);

    return $documentId;
}

/**
 * A kulcs szerint, nem „a legutóbbi": befagyasztott óra mellett minden sor
 * ugyanabban a pillanatban keletkezik, és egy UUID szerinti rendezés nem
 * időrendi.
 *
 * @return array{relief: int, refund: int}
 */
function split_of_credit(string $documentId, string $key): array
{
    $row = DB::table('billing_document_credits')
        ->where('billing_document_id', $documentId)
        ->where('idempotency_key', $key)
        ->first();

    return ['relief' => (int) $row->receivable_relief_minor, 'refund' => (int) $row->refund_due_minor];
}

it('a kifizetés rögzíti, MENNYIT fedezett — a kintlévőséget, nem a végösszeget', function () {
    $documentId = split_document();
    $this->documents->credit($documentId, Money::of(2_700, $this->huf), 'Előbb', 'k-1');

    $this->documents->markPaid($documentId, 'pi_teszt');

    expect((int) DB::table('billing_documents')->where('id', $documentId)->value('paid_minor'))->toBe(10_000);
});

it('a VALÓDI úton: helyesbítő, kifizetés, újabb helyesbítő — a második egészében visszajáró', function () {
    $documentId = split_document();

    $this->documents->credit($documentId, Money::of(2_700, $this->huf), 'Előbb', 'k-1');
    $this->documents->markPaid($documentId, 'pi_teszt');
    $this->documents->credit($documentId, Money::of(4_000, $this->huf), 'Utána', 'k-2');

    // Az első a még kifizetetlen követelést engedte el; a második már
    // beérkezett pénzre szól.
    expect(split_of_credit($documentId, 'k-1'))->toBe(['relief' => 2_700, 'refund' => 0])
        ->and(split_of_credit($documentId, 'k-2'))->toBe(['relief' => 0, 'refund' => 4_000]);
});

it('a kifizetett összeg csak a kifizetéssel mozdul — nyitott bizonylaton nem', function () {
    // Egy nyitott bizonylaton emelt `paid_minor` visszajárót könyveltetne
    // olyan pénzre, ami meg sem érkezett.
    $documentId = split_document();

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 4_000]))
        ->toThrow(QueryException::class, 'moves only when it is paid');
});

it('a kifizetett bizonylaton sem írható át utólag', function () {
    $documentId = split_document();
    $this->documents->markPaid($documentId, 'pi_teszt');

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 12_700 - 1]))
        ->toThrow(QueryException::class, 'cannot go down');
});

it('a kifizetett bizonylaton utólag FELFELÉ sem mozdul', function () {
    $documentId = split_document();
    $this->documents->credit($documentId, Money::of(2_700, $this->huf), 'Előbb', 'k-1');
    $this->documents->markPaid($documentId, 'pi_teszt');

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 11_000]))
        ->toThrow(QueryException::class, 'moves only when it is paid');
});

it('a kifizetéskor sem lépheti túl a végösszeget', function () {
    $documentId = split_document();

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['status' => 'paid', 'paid_minor' => 12_701]))
        ->toThrow(QueryException::class, 'billing_documents_paid_within_total');
});
