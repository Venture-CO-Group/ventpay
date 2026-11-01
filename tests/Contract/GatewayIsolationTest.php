<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\Stripe\StripeAmountMapper;
use App\Modules\Platform\Domain\Contracts\Currencies;
use Symfony\Component\Finder\Finder;

/**
 * A szolgáltató a saját adapterében marad.
 *
 * A 7. tiltás: PSP-specifikus mező a publikus API-ban vagy a fogyasztó appban.
 * A szivárgás nem egy nagy lépésben történik — valaki visszaad egy `pi_...`
 * azonosítót egy Resource-ban, valaki más `match`-el a `card_declined`-ra a
 * dunningban, és két packet múlva a második szolgáltató már nem adapter,
 * hanem projekt.
 */
function files_under(string $directory): Finder
{
    return (new Finder)->files()->in(base_path($directory))->name('*.php');
}

it('Stripe-szó csak a Stripe adapterben van', function () {
    $allowed = 'Modules/Payments/Infrastructure/Stripe/';
    $offenders = [];

    foreach (files_under('app') as $file) {
        $path = $file->getRelativePathname();

        if (str_contains($path, $allowed)) {
            continue;
        }

        // Ez a parancs az emberi kaput írja ki, magyarul, embernek. Ott a
        // szolgáltató NEVE a tartalom — pont azt mondja meg, mire várunk.
        if (str_contains($path, 'VentpayHumanQueueCommand.php')) {
            continue;
        }

        $source = $file->getContents();

        foreach (['stripe', 'Stripe'] as $needle) {
            if (! str_contains($source, $needle)) {
                continue;
            }

            // A gyári feloldás és a konfigurációs kulcs megnevezi a drivert —
            // az a neve, nem a típusa. Minden más találat szivárgás.
            foreach (explode("\n", $source) as $number => $line) {
                if (! str_contains($line, $needle)) {
                    continue;
                }

                $isNaming = str_contains($line, "'stripe' =>")
                    || str_contains($line, 'StripeGateway::class')
                    || str_contains($line, 'Payments\\Infrastructure\\Stripe')
                    || str_contains($line, 'ventpay.payments.stripe')
                    || str_contains($line, 'STRIPE_')
                    || str_starts_with(ltrim($line), '//')
                    || str_starts_with(ltrim($line), '*');

                if (! $isNaming) {
                    $offenders[] = $path.':'.($number + 1).' — '.trim($line);
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a Stripe SDK-nak nyoma sincs', function () {
    $offenders = [];

    foreach (files_under('app') as $file) {
        // A gyökér-névtér, nem a sajátunk: az `App\...\Infrastructure\Stripe\`
        // a mi adapterünk, a `\Stripe\` a szolgáltató SDK-ja.
        if (preg_match('/(?<![A-Za-z0-9_\\\\])Stripe\\\\/', $file->getContents()) === 1) {
            $offenders[] = $file->getRelativePathname().' → a Stripe SDK névtere';
        }
    }

    /** @var array{require: array<string, string>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

    expect($offenders)->toBe([])
        ->and(array_keys($composer['require']))->not->toContain('stripe/stripe-php');
});

it('aláírást és titkot senki nem hasonlít össze egyenlőségjellel', function () {
    // Az időzítéses szivárgás nem mérhető funkcionális teszttel: egy `===`
    // ugyanazt a választ adja, csak más idő alatt, és a digest bájtonként
    // kitalálható belőle. Ezért a kód alakja az őr, nem a viselkedése.
    $offenders = [];

    foreach (files_under('app') as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            // Két VÁLTOZÓ összehasonlítása, ahol az egyik aláírás vagy
            // lenyomat. A `$secret === ''` ürességvizsgálat, nem titok-egyezés,
            // és a névlista szűk, hogy egy `$expected` állapotnév ne essen bele.
            $comparesSecret = preg_match(
                '/\$\w*(signature|digest|hmac)\w*\s*(===|!==|==|!=)\s*\$|'
                .'\$\w+\s*(===|!==|==|!=)\s*\$\w*(signature|digest|hmac)\w*/i',
                $line
            ) === 1;

            $isConstantTime = str_contains($line, 'hash_equals');

            if ($comparesSecret && ! $isConstantTime) {
                $offenders[] = $file->getRelativePathname().':'.($number + 1).' — '.trim($line);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('az adapter a domain devizakódjait adja vissza, nem a szolgáltatóét', function () {
    // A Stripe kisbetűs devizakódot használ. Ha az kikerül az adapterből, a
    // `Money` devizaregisztere nem találja meg, és a hiba a legrosszabb helyen
    // jelentkezik: egy összegen.
    $mapper = new StripeAmountMapper(
        app(Currencies::class)
    );

    expect($mapper->fromStripe(3_100_000, 'huf')->currency->code)->toBe('HUF');
});

it('Elavon-szó csak az Elavon adapterben van — a megnevezésen túl', function () {
    // A harmadik gateway (2026-11-01) ugyanazt a határt kapja, mint a Stripe:
    // a mag a nevét mondhatja ki (adapterlista, eseménytípus-előtag, a
    // konfiguráció kulcsa), a szolgáltató mezőit, állapotszavait nem.
    $offenders = [];

    foreach (files_under('app') as $file) {
        $path = $file->getRelativePathname();

        if (str_contains($path, 'Modules/Payments/Infrastructure/Elavon/')) {
            continue;
        }

        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (stripos($line, 'elavon') === false) {
                continue;
            }

            $trimmed = ltrim($line);
            $isNaming = str_contains($line, "'elavon' =>")
                || str_contains($line, 'ElavonGateway::class')
                || str_contains($line, 'ElavonAccountRegistration::class')
                || str_contains($line, 'Payments\\Infrastructure\\Elavon')
                || str_contains($line, 'ventpay.payments.elavon')
                || str_starts_with($trimmed, "'elavon.")
                || str_contains($line, '{provider=elavon')
                || str_starts_with($trimmed, '//')
                || str_starts_with($trimmed, '*');

            if (! $isNaming) {
                $offenders[] = $path.':'.($number + 1).' — '.trim($line);
            }
        }
    }

    expect($offenders)->toBe([]);
});
