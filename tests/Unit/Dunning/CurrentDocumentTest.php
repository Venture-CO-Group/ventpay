<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Dunning\Domain\CurrentDocument;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * HUMAN-QUEUE #105 (c): csak a jelenlegi periódus bizonylatának vitája lép.
 * A jelenlegi periódus 2026-04-01-jén kezdődik.
 */
function current_doc(string $start, string $end, string $raised): DocumentRef
{
    $huf = new Currency('HUF', 0);

    return new DocumentRef(
        id: 'bd', subscriptionId: 's', customerId: 'c', status: DocumentStatus::Paid,
        periodStart: Carbon::parse($start), periodEnd: Carbon::parse($end),
        subtotal: Money::of(1, $huf), discount: Money::zero($huf), tax: Money::zero($huf), total: Money::of(1, $huf),
        credited: Money::zero($huf), creditedTax: Money::zero($huf), raisedAt: Carbon::parse($raised),
    );
}

it('az ELŐRE kiállított, a mostani periódust fedő bizonylat jelenlegi', function () {
    expect(CurrentDocument::is(current_doc('2026-04-01', '2026-05-01', '2026-04-01 00:05'), Carbon::parse('2026-04-01')))->toBeTrue();
});

it('az ELŐRE kiállított MÚLT HAVI bizonylat nem jelenlegi — a vége épp a mostani kezdet', function () {
    expect(CurrentDocument::is(current_doc('2026-03-01', '2026-04-01', '2026-03-01 00:05'), Carbon::parse('2026-04-01')))->toBeFalse();
});

it('az UTÓLAG kiállított, épp lezárt periódus bizonylata jelenlegi — a mostaninak még nincs', function () {
    expect(CurrentDocument::is(current_doc('2026-03-01', '2026-04-01', '2026-04-01 00:05'), Carbon::parse('2026-04-01')))->toBeTrue();
});

it('egy RÉGEBBI periódus bizonylata semmilyen számlázásnál nem jelenlegi', function () {
    expect(CurrentDocument::is(current_doc('2026-02-01', '2026-03-01', '2026-03-01 00:05'), Carbon::parse('2026-04-01')))->toBeFalse()
        ->and(CurrentDocument::is(current_doc('2026-02-01', '2026-03-01', '2026-02-01 00:05'), Carbon::parse('2026-04-01')))->toBeFalse();
});
