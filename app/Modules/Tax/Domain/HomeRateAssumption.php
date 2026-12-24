<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * The assumption the domestic shortcut rests on, as code that can be called.
 *
 * RuleTaxEngine accepts a home-country VAT number without verification because
 * nothing turns on it: the treatment is the home rate either way, and inventing
 * one is charged MORE tax rather than less. That last clause is not a property
 * of the code — it holds while the home country's rate is the highest of those
 * in force at the same time, and the home country comes from an environment
 * variable.
 *
 * This lived as a loop inside a contract test, and the test could not fail: the
 * rate table is deliberately empty, so the loop never ran, and a second test
 * "proving" the logic had copied the loop rather than calling it. Two docblocks
 * pointed at that test as the place the assumption is checked. It was not
 * checked anywhere.
 *
 * As a function it can be called by a test with fixtures, by a console command
 * against real rates, and by whatever loads them one day — and a mutation to it
 * fails something.
 */
final readonly class HomeRateAssumption
{
    /**
     * Where another country's rate exceeds the home rate during a period they
     * share.
     *
     * Per overlapping window rather than against the home country's maximum:
     * the maximum erases time. 27% until June, 25% from July, and a foreign 26%
     * from July passes a maximum comparison while being exactly the case this
     * exists to catch.
     *
     * @param  iterable<object{country: string, kind: string, code?: ?string, rate_bps: int|string, valid_from: string, valid_to: ?string}>  $rates
     * @return list<string>
     */
    public static function violations(iterable $rates, string $homeCountry): array
    {
        $all = is_array($rates) ? $rates : iterator_to_array($rates);
        $violations = [];

        foreach ($all as $other) {
            if ($other->country === $homeCountry) {
                continue;
            }

            foreach ($all as $ours) {
                // The same RATE KEY — `coalesce(code, kind)`, as the exclusion constraint reads it
                // (v1.36.0): Hungary's `reduced_5` is not Germany's uncoded `reduced`.
                if ($ours->country !== $homeCountry || self::key($ours) !== self::key($other)) {
                    continue;
                }

                if (! self::overlap($ours, $other)) {
                    continue;
                }

                if ((int) $other->rate_bps > (int) $ours->rate_bps) {
                    $violations[] = "{$other->country} {$other->kind} {$other->rate_bps} > "
                        ."{$homeCountry} {$ours->rate_bps} (".self::window($ours).')';
                }
            }
        }

        return $violations;
    }

    private static function key(object $rate): string
    {
        $code = $rate->code ?? null;

        return is_string($code) && $code !== '' ? $code : (string) $rate->kind;
    }

    private static function overlap(object $left, object $right): bool
    {
        return ($left->valid_to === null || $left->valid_to >= $right->valid_from)
            && ($right->valid_to === null || $right->valid_to >= $left->valid_from);
    }

    private static function window(object $rate): string
    {
        return substr((string) $rate->valid_from, 0, 10).'…'.substr((string) ($rate->valid_to ?? ''), 0, 10);
    }
}
