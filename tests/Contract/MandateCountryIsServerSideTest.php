<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/**
 * HUMAN-QUEUE #107 (b): a megbízás országa a tényleges adódöntés független
 * bizonyítéka (`IpCountry`) — csak akkor, ha a SZERVER állapítja meg, soha nem
 * egy kérésmező vagy a checkout metaadata. Ez a teszt minden
 * `acceptMandate()`-hívást számba vesz: ország-argumentumot csak az itt
 * felsorolt, indokolt hely adhat át. Ma egy sem — az oldal országot nem mond.
 *
 * Aki ide hívót vesz fel, a forrását is megnevezi: honnan jön az ország, és
 * miért nem a kliens szava.
 */
const COUNTRY_GIVING_MANDATE_CALLERS = [];

/**
 * The `acceptMandate()` calls in a piece of code that hand it a country: a fourth
 * positional argument, a `countryCode:` named argument, or a spread (`...$args`,
 * whose content cannot be told apart from a country). Plain AND nullsafe
 * (`?->acceptMandate`) calls both count (M7.3 security review).
 *
 * @return list<int> the lines of the offending calls
 */
function mandateCallsGivingACountry(string $code): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $lines = [];

    $calls = (new NodeFinder)->find($parser->parse($code) ?? [], fn (Node $n): bool => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall)
        && $n->name instanceof Node\Identifier && $n->name->toString() === 'acceptMandate');

    foreach ($calls as $call) {
        $named = array_filter($call->args, fn ($a): bool => $a instanceof Node\Arg && $a->name?->toString() === 'countryCode');
        $spread = array_filter($call->args, fn ($a): bool => $a instanceof Node\Arg && $a->unpack);

        if (count($call->args) > 3 || $named !== [] || $spread !== []) {
            $lines[] = $call->getStartLine();
        }
    }

    return $lines;
}

it('acceptMandate() országot csak indokolt, szerveroldali forrásból kap', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        $code = (string) file_get_contents($file->getPathname());

        if (! str_contains($code, 'acceptMandate(')) {
            continue;
        }

        foreach (mandateCallsGivingACountry($code) as $line) {
            $where = str_replace(base_path().'/', '', $file->getPathname()).':'.$line;

            if (! in_array($where, COUNTRY_GIVING_MANDATE_CALLERS, true)) {
                $offenders[] = $where;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('az őr a szétterített (spread) és a nullsafe hívást is elkapja', function () {
    expect(mandateCallsGivingACountry('<?php $a->acceptMandate($x, $y, $z);'))->toBe([])
        ->and(mandateCallsGivingACountry('<?php $a->acceptMandate($x, $y, $z, "HU");'))->toBe([1])
        ->and(mandateCallsGivingACountry('<?php $a->acceptMandate(countryCode: "HU", x: 1);'))->toBe([1])
        ->and(mandateCallsGivingACountry('<?php $a->acceptMandate(...$args);'))->toBe([1])
        ->and(mandateCallsGivingACountry('<?php $a?->acceptMandate($x, $y, $z, "HU");'))->toBe([1])
        ->and(mandateCallsGivingACountry('<?php $a?->acceptMandate(...$args);'))->toBe([1])
        ->and(mandateCallsGivingACountry('<?php $a?->acceptMandate(countryCode: "HU");'))->toBe([1]);
});

it('az őr valódi hívót lát — nem nulla fájlt', function () {
    $callers = collect((new Finder)->files()->in(app_path())->name('*.php'))
        ->filter(fn ($f): bool => str_contains((string) file_get_contents($f->getPathname()), '->acceptMandate('));

    expect($callers)->not->toBeEmpty();
});

/**
 * M7.3 (security review of #183): the confirmed country a PRICE is resolved for
 * reads the mandate country as independent evidence beside the billing address.
 * If a caller could hand `acceptMandate()` a client-supplied country, the two
 * pieces would both be the customer's own word and a cheaper price could be
 * bought by typing the same country twice. The allow-list above is the guard;
 * this pins that it stays empty while pricing relies on it, so adding a caller
 * means changing the price rule on purpose, not by accident.
 */
it('az ár-feloldás miatt a megbízás-ország hívólistája üres, és a ConfirmedCustomerCountry ugyanazt a gyűjtőt használja', function () {
    expect(COUNTRY_GIVING_MANDATE_CALLERS)->toBe([]);

    $gatherer = (string) file_get_contents(app_path('Modules/Tax/Infrastructure/GatheredCustomerEvidence.php'));
    $query = (string) file_get_contents(app_path('Modules/Tax/Domain/ConfirmedCustomerCountry.php'));

    expect($gatherer)->toContain('mandateCountryFor')
        ->and($query)->toContain('CustomerEvidence');
});
