<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\CreditSplit;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A helyesbítő felosztása, a képlettől FÜGGETLEN invariánsokkal (HUMAN-QUEUE
 * #63, PR #82 review).
 *
 * Az első alakom a várt felosztást ugyanazzal a képlettel számolta, mint a
 * kód — egy hibás képlet így a saját tesztjét is igazolta volna. Itt csak
 * könyvelési tények állnak:
 *
 * - a követelés (1200 = végösszeg − fizetett − kivezetett) SOHA nem negatív;
 * - a visszajáró (2400) soha nem több, mint ami befolyt;
 * - a teljes helyesbítés után a kivezetés pontosan a ki nem fizetett rész, a
 *   visszajáró pontosan a befolyt összeg — a 13-as aranyminta állítása.
 *
 * Egy fizetési esemény (teljes vagy részleges) a helyesbítők sorában bárhol.
 */
it('véletlen sorrendeken a követelés soha nem negatív, a visszajáró soha nem több a befolytnál', function () {
    $huf = new Currency('HUF', 0);
    mt_srand(20260929);

    for ($round = 0; $round < 2_000; $round++) {
        $total = mt_rand(1, 1_000_000);
        $credited = 0;
        $paid = 0;
        $released = 0;
        $owedBack = 0;
        $paidYet = false;
        $paymentAt = mt_rand(0, 4);

        for ($step = 0; $step <= 5; $step++) {
            if (! $paidYet && $step === $paymentAt) {
                // Egy fizetés: a még álló kintlévőség egésze vagy egy része.
                $outstanding = $total - $credited;
                $paid = $outstanding === 0 ? 0 : mt_rand(1, $outstanding);
                $paidYet = true;
            }

            $left = $total - $credited;

            if ($left === 0) {
                continue;
            }

            $amount = $step === 5 ? $left : mt_rand(1, $left);
            $split = CreditSplit::of(
                Money::of($amount, $huf),
                Money::of($total, $huf),
                Money::of($credited, $huf),
                Money::of($paid, $huf),
            );

            expect($split->relief->amountMinor)->toBeGreaterThanOrEqual(0)
                ->and($split->refundDue->amountMinor)->toBeGreaterThanOrEqual(0)
                ->and($split->relief->amountMinor + $split->refundDue->amountMinor)->toBe($amount);

            $credited += $amount;
            $released += $split->relief->amountMinor;
            $owedBack += $split->refundDue->amountMinor;

            expect($total - $paid - $released)->toBeGreaterThanOrEqual(0)
                ->and($owedBack)->toBeLessThanOrEqual($paid);
        }

        // Teljesen helyesbítve: ami nem folyt be, azt elengedtük; ami
        // befolyt, az visszajár.
        expect($credited)->toBe($total)
            ->and($released)->toBe($total - $paid)
            ->and($owedBack)->toBe($paid);
    }
});

it('a 13-as aranyminta számait adja: 12 700-ból 5 000 befolyt, a teljes sztornó 7 700 kivezetés és 5 000 visszajáró', function () {
    /** @var array{events: list<array{name: string, payload: array<string, int|string>}>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path('tests/Golden/fixtures/13-credit-note-part-paid.json')), true, 512, JSON_THROW_ON_ERROR);
    $events = array_column($fixture['events'], 'payload', 'name');
    $huf = new Currency('HUF', 0);

    $split = CreditSplit::of(
        Money::of((int) $events['billing_document.credited']['total_minor'], $huf),
        Money::of((int) $events['billing_document.finalized']['total_minor'], $huf),
        Money::of(0, $huf),
        Money::of((int) $events['payment.succeeded']['amount_minor'], $huf),
    );

    expect($split->relief->amountMinor)->toBe((int) $events['billing_document.credited']['receivable_relief_minor'])
        ->and($split->refundDue->amountMinor)->toBe((int) $events['billing_document.credited']['refund_due_minor']);
});

it('az álló követelésből számolt felosztás elvesztett vita nélkül bitre ugyanaz, mint a régi (véletlen sorrendeken)', function () {
    $huf = new Currency('HUF', 0);
    mt_srand(20261028);

    for ($round = 0; $round < 2_000; $round++) {
        $total = mt_rand(1, 1_000_000);
        $credited = 0;
        $released = 0;
        $paid = 0;
        $paidYet = false;
        $paymentAt = mt_rand(0, 4);

        for ($step = 0; $step <= 5; $step++) {
            if (! $paidYet && $step === $paymentAt) {
                $outstanding = $total - $credited;
                $paid = $outstanding === 0 ? 0 : mt_rand(1, $outstanding);
                $paidYet = true;
            }

            $left = $total - $credited;

            if ($left === 0) {
                continue;
            }

            $amount = mt_rand(1, $left);
            $old = CreditSplit::of(Money::of($amount, $huf), Money::of($total, $huf), Money::of($credited, $huf), Money::of($paid, $huf));
            $new = CreditSplit::ofStandingClaim(Money::of($amount, $huf), Money::of($total - $paid - $released, $huf));

            expect($new->relief->amountMinor)->toBe($old->relief->amountMinor)
                ->and($new->refundDue->amountMinor)->toBe($old->refundDue->amountMinor);

            $credited += $amount;
            $released += $new->relief->amountMinor;
        }
    }
});

it('visszatérítéses helyesbítő, majd elvesztett vita a maradékra: az új helyesbítő a követelést csökkenti, a 30 nem megy vissza kétszer', function () {
    $huf = new Currency('HUF', 0);
    // 100, kifizetve 100; helyesbítő 30 → visszajáró 30 (kifizetve); a vita a maradék 70-et viszi; helyesbítő 70.
    $standing = 100 - 100 + 70 - 0;

    $split = CreditSplit::ofStandingClaim(Money::of(70, $huf), Money::of($standing, $huf));

    expect($split->relief->amountMinor)->toBe(70)->and($split->refundDue->amountMinor)->toBe(0);
});
