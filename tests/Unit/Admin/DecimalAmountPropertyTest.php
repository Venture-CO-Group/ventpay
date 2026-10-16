<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Platform\Domain\Money\Currency;

/**
 * `CLAUDE.md` §8: pénzt átalakító kódra property-based teszt kötelező. A
 * `DecimalAmount` minden admin-összeget visz (ár, kupon, visszatérítés,
 * jóváírás), és egy rossz kitevő csendben százszoros vagy századrész.
 *
 * A központi állítás a definíció, nem egy második implementáció: egy egész
 * minor összeg a pénznem kitevőjével leírva — egész rész, pont, pontosan
 * `exponent` jegy — PONTOSAN azt az egészet adja vissza. Fix maggal, hogy egy
 * bukás reprodukálható legyen.
 */

/** Egy minor összeg kanonikus tizedes alakja, a megvalósítástól függetlenül, sztringműveletekkel. */
function decimal_text(int $minor, int $exponent, string $separator = '.'): string
{
    if ($exponent === 0) {
        return (string) $minor;
    }

    $digits = str_pad((string) $minor, $exponent + 1, '0', STR_PAD_LEFT);

    return substr($digits, 0, -$exponent).$separator.substr($digits, -$exponent);
}

it('oda-vissza: bármely minor összeg tizedes alakja ugyanazt az egészet adja, mindkét kitevőn és mindkét elválasztóval', function () {
    mt_srand(20261016);

    foreach ([['HUF', 0], ['EUR', 2]] as [$code, $exponent]) {
        $currency = new Currency($code, $exponent);

        for ($i = 0; $i < 2_000; $i++) {
            // Kis és nagy összegek egyaránt: a plafonig, a nagyságrendek szerint szórva.
            $minor = mt_rand(0, 15) === 0 ? DecimalAmount::MAX_MINOR : mt_rand(0, 10 ** mt_rand(0, 15));
            $minor = min($minor, DecimalAmount::MAX_MINOR);

            foreach (['.', ','] as $separator) {
                $text = decimal_text($minor, $exponent, $separator);

                expect(DecimalAmount::toMinor($text, $currency))->toBe($minor, "{$code} '{$text}'");
            }
        }
    }
});

it('a kitevőnél rövidebb tört kiegészül, nem tolódik: "x.y" EUR-ban x·100 + y·10', function () {
    mt_srand(20261017);
    $eur = new Currency('EUR', 2);

    for ($i = 0; $i < 2_000; $i++) {
        $whole = mt_rand(0, 9_999_999);
        $tenth = mt_rand(0, 9);

        expect(DecimalAmount::toMinor("{$whole}.{$tenth}", $eur))->toBe($whole * 100 + $tenth * 10)
            ->and(DecimalAmount::toMinor((string) $whole, $eur))->toBe($whole * 100);
    }
});

it('a pénznem által nem kifejezhető összeget elutasítja, sosem kerekít: túl sok tizedes, előjel, kitevő, plafon felett', function () {
    mt_srand(20261018);

    foreach ([['HUF', 0], ['EUR', 2]] as [$code, $exponent]) {
        $currency = new Currency($code, $exponent);

        for ($i = 0; $i < 1_000; $i++) {
            $minor = mt_rand(1, 10 ** mt_rand(1, 12));
            $text = decimal_text($minor, $exponent);

            // Egy jeggyel több tizedes, mint amit a pénznem tud: elutasítva, akkor is, ha az utolsó jegy nulla.
            $tooFine = ($exponent === 0 ? $text.'.' : $text).(string) mt_rand(0, 9);
            expect(DecimalAmount::toMinor($tooFine, $currency))->toBeNull("{$code} '{$tooFine}'")
                ->and(DecimalAmount::toMinor('-'.$text, $currency))->toBeNull()
                ->and(DecimalAmount::toMinor('+'.$text, $currency))->toBeNull()
                ->and(DecimalAmount::toMinor($text.'e2', $currency))->toBeNull();
        }

        // A plafon fölött egy minor egységgel már nem összeg.
        expect(DecimalAmount::toMinor(decimal_text(DecimalAmount::MAX_MINOR + 1, $exponent), $currency))->toBeNull();
    }
});
