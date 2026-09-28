<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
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
    $this->context->bind($this->tenant->id);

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

it('a RÉSZBEN fizetett bizonylat helyesbítője előbb a kifizetetlen részt engedi el, a maradék visszajáró', function () {
    $documentId = split_document();

    // Részfizetés ma nem érhető el az alkalmazásból; a sor az, amit egy
    // jövőbeli részfizetés írna. A trigger felfelé engedi.
    DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 4_000]);

    $this->documents->credit($documentId, Money::of(10_000, $this->huf), 'Elállás', 'k-1');

    // 12 700 − 4 000 = 8 700 kifizetetlen: az elengedhető; a maradék 1 300
    // megérkezett pénz, ami visszajár.
    expect(split_of_credit($documentId, 'k-1'))->toBe(['relief' => 8_700, 'refund' => 1_300]);
});

it('a felosztás VÉLETLEN fizetéseken és helyesbítőkön is kiadja az összeget, és nem enged el többet a kifizetetlennél', function () {
    mt_srand(6_3);

    for ($round = 0; $round < 40; $round++) {
        $total = mt_rand(1, 500_000);
        $documentId = split_document($total, intdiv($total, 5));
        $paid = mt_rand(0, $total);
        DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => $paid]);

        $credited = 0;
        $released = 0;

        foreach (range(1, mt_rand(1, 4)) as $i) {
            $left = $total - $credited;

            if ($left === 0) {
                break;
            }

            $amount = mt_rand(1, $left);
            $this->documents->credit($documentId, Money::of($amount, $this->huf), 'kör', "k-{$round}-{$i}");

            $split = split_of_credit($documentId, "k-{$round}-{$i}");
            $unpaid = max(0, $total - $credited - $paid);

            expect($split['relief'] + $split['refund'])->toBe($amount)
                ->and($split['relief'])->toBe(min($amount, $unpaid))
                ->and($split['refund'])->toBeGreaterThanOrEqual(0);

            $credited += $amount;
            $released += $split['relief'];
        }

        // Összesen soha nem enged el többet, mint ami kifizetetlen volt.
        expect($released)->toBeLessThanOrEqual($total - $paid);
    }
});

it('a kifizetett összeg nem csökkenhet', function () {
    $documentId = split_document();
    DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 4_000]);

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 3_000]))
        ->toThrow(QueryException::class, 'cannot go down');
});

it('a kifizetett összeg nem lépheti túl a végösszeget', function () {
    $documentId = split_document();

    expect(fn () => DB::table('billing_documents')->where('id', $documentId)->update(['paid_minor' => 12_701]))
        ->toThrow(QueryException::class, 'billing_documents_paid_within_total');
});
