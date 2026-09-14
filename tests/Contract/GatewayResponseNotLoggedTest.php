<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A szolgáltató válaszának törzse soha nem kerül naplóba, sorosításba vagy
 * kivétel-üzenetbe.
 *
 * A 2. és a 12. tiltás abszolút, és a válasz-törzs hordozza, amit tiltanak: a
 * kibontott terhelés `payment_method_details.card.exp_month`-ot, a
 * `billing_details` vevőnevet, e-mail-címet és számlázási címet. A bejövő
 * webhookokra ott a `PayloadRedaction`; a KIMENŐ hívások válaszára nincs, mert
 * azokat soha nem tároljuk.
 *
 * Ma nincs szivárgási pont. Ez az őr azt a következő embert állítja meg, aki
 * hibakeresés közben odaír egy `Log::debug($body)`-t.
 *
 * A minta a NYERS TÖRZSET hordozó változókra szól, és csak a puszta változóra:
 * `$refund->id` egy skalár, `$refund` egy szolgáltatói objektum. Az első
 * változat két néven kereste a törzset (`$body`, `$response`), miközben ez az
 * adapter `$row`-ban, `$source`-ban és `$charge`-ban forgatja ugyanazt — és a
 * `$row` épp egy kibontott forrású balance transaction.
 */
function raw_body_variables(): string
{
    return '\$(body|response|row|source|charge|intent)(?![A-Za-z0-9_>])';
}

/**
 * A forrás, kommentek nélkül.
 *
 * Egy kommentben említett `dd()` nem hívás, és az őr, ami a saját
 * magyarázatán akad fönn, egy hónapon belül kikapcsolásra kerül.
 */
function source_without_comments(string $contents): string
{
    return (string) preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $contents);
}

it('a gateway-adapter nem naplózza a válasz törzsét', function () {
    $offenders = [];
    $variables = raw_body_variables();

    $forbidden = [
        // Bármelyik naplózó hívás bármelyik argumentumában.
        '/(Log::|logger\(\)->)\w+\([^;]*'.$variables.'/',
        // Sorosítva bárhová.
        '/json_encode\(\s*'.$variables.'/',
        // Vagy szövegbe fűzve — így jut egy kivétel üzenetébe, onnan pedig
        // logba és nyomkövetésbe. A `throw`-ra mintázva az illesztés átfutott
        // a `match` ágain a következő sorra; a beillesztés és az összefűzés
        // az, ahogy egy törzs ténylegesen üzenetbe kerül.
        '/\.\s*'.$variables.'/',
        '/"[^"\n]*'.$variables.'/',
    ];

    // A Webhooks is hozzá tartozik: a szolgáltató válasza ott is átmegy.
    $finder = (new Finder)->files()
        ->in([base_path('app/Modules/Payments'), base_path('app/Modules/Webhooks')])
        ->name('*.php');

    foreach ($finder as $file) {
        $contents = source_without_comments($file->getContents());

        foreach ($forbidden as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    $variables = raw_body_variables();

    $patterns = [
        '/(Log::|logger\(\)->)\w+\([^;]*'.$variables.'/',
        '/json_encode\(\s*'.$variables.'/',
        '/\.\s*'.$variables.'/',
        '/"[^"\n]*'.$variables.'/',
    ];

    $planted = [
        'Log::debug("stripe", ["body" => $body]);',
        '$encoded = json_encode($row);',
        'throw new RuntimeException("bad: ".$charge);',
        'throw new RuntimeException("bad: $source");',
    ];

    foreach ($planted as $index => $line) {
        expect(preg_match($patterns[$index], $line))->toBe(1, "átcsúszott: {$line}");
    }

    // És amit nem szabad összetévesztenie vele: a saját, skalár mezőink.
    foreach ([
        'Log::warning("x", ["refund_id" => $refund->id]);',
        'Log::warning("x", ["bytes" => strlen($payload)]);',
        '$result = $this->presentedAmount($row);',
    ] as $innocent) {
        foreach ($patterns as $pattern) {
            expect(preg_match($pattern, $innocent))->toBe(0, "téves találat: {$innocent}");
        }
    }
});

it('hibakereső kiírás sehol nincs az alkalmazásban', function () {
    // A `dd($body)` egy hibakeresésből bennfelejtve közvetlenül a válaszba
    // írja a kártyalejáratot — és ez általános szabály, nem csak a gateway-é.
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
        $contents = source_without_comments($file->getContents());

        if (preg_match('/(?<![A-Za-z0-9_>$])(dd|dump|var_dump|print_r|ray)\s*\(/', $contents) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});
