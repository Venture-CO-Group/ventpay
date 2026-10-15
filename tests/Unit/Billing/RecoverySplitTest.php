<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\RecoverySplit;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * HUMAN-QUEUE #91: a leírt követelés megtérülése halmozottan oszlik — két
 * befizetés nem könyvel kétszer egyéb bevételt, és az adórészek összege a
 * még álló adó.
 */
function recovery_doc(int $total, int $tax, int $credited = 0, int $creditedTax = 0): DocumentRef
{
    $huf = new Currency('HUF', 0);

    return new DocumentRef(
        id: 'bd', subscriptionId: 's', customerId: 'c', status: DocumentStatus::Uncollectible,
        periodStart: Carbon::parse('2026-01-01'), periodEnd: Carbon::parse('2026-02-01'),
        subtotal: Money::of($total - $tax, $huf), discount: Money::zero($huf), tax: Money::of($tax, $huf),
        total: Money::of($total, $huf), credited: Money::of($credited, $huf), creditedTax: Money::of($creditedTax, $huf),
    );
}

it('teljes megtérülés: nettó és a teljes adó, többlet nélkül', function () {
    $split = RecoverySplit::of(recovery_doc(12_700, 2_700), 0, 0, Money::of(12_700, new Currency('HUF', 0)));

    expect([$split->net->amountMinor, $split->tax->amountMinor, $split->excess->amountMinor])->toBe([10_000, 2_700, 0]);
});

it('a MÁSODIK befizetés csak a maradékot kapja — a túl rész visszajár', function () {
    $huf = new Currency('HUF', 0);
    $document = recovery_doc(12_700, 2_700);
    $first = RecoverySplit::of($document, 0, 0, Money::of(12_700, $huf));
    $second = RecoverySplit::of($document, 12_700, $first->tax->amountMinor, Money::of(12_700, $huf));

    expect([$second->net->amountMinor, $second->tax->amountMinor, $second->excess->amountMinor])->toBe([0, 0, 12_700]);
});

it('PROPERTY: akárhány befizetés után a részek kiadják a befolyt összeget, és az adó összesen soha nem több a még álló adónál', function () {
    mt_srand(9191);
    $huf = new Currency('HUF', 0);

    for ($i = 0; $i < 1_500; $i++) {
        $total = mt_rand(1, 3_000_000);
        $tax = mt_rand(0, $total);
        $creditedTax = mt_rand(0, $tax);
        $credited = mt_rand(0, $total - $tax) + $creditedTax;
        $document = recovery_doc($total, $tax, $credited, $creditedTax);

        $recovered = 0;
        $recoveredTax = 0;

        for ($n = mt_rand(1, 4); $n > 0; $n--) {
            $arrived = mt_rand(1, $total);
            $split = RecoverySplit::of($document, $recovered, $recoveredTax, Money::of($arrived, $huf));

            expect($split->net->amountMinor + $split->tax->amountMinor + $split->excess->amountMinor)->toBe($arrived)
                ->and($split->net->amountMinor)->toBeGreaterThanOrEqual(0)
                ->and($split->tax->amountMinor)->toBeGreaterThanOrEqual(0);

            $recovered += $split->net->amountMinor + $split->tax->amountMinor;
            $recoveredTax += $split->tax->amountMinor;
        }

        expect($recovered)->toBeLessThanOrEqual($total - $credited)
            ->and($recoveredTax)->toBeLessThanOrEqual($tax - $creditedTax);

        if ($recovered === $total - $credited) {
            expect($recoveredTax)->toBe($tax - $creditedTax);
        }
    }
});
