<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * A community VAT number, in one canonical form, defined once.
 *
 * There were four shapes for this in three files and a CHECK constraint, and
 * they disagreed: one allowed inner spaces, one trimmed only the edges, one
 * capped the length at 26 and the rest at 20. A customer typing "HU 12345678"
 * — which is how people write it — passed two of them and threw out of the
 * third, and the throw came from the null driver, which is what runs by
 * default. That is the same failure the canonicalisation was supposed to end:
 * a shape difference arriving as a raw exception through the tax engine, which
 * stops a billing run instead of producing a document somebody can look at.
 *
 * The country is the second reason this is a type. A VAT number's prefix is
 * NOT the ISO country code: Greece is GR in ISO 3166 and EL on a VAT number.
 * Comparing the two directly means no Greek business can ever be confirmed,
 * and — worse in the other direction — a country taken from the prefix reads
 * as EL, which is not a member state, which is zero per cent on an intra-Union
 * sale. The mapping lives in configuration because it is a fact about the
 * world, and facts about the world change.
 */
final readonly class VatNumber
{
    private function __construct(
        public string $value,
        public string $prefix,
    ) {}

    public static function parse(string $input): self
    {
        // Inner whitespace too, not just the edges: a number is written with
        // spaces as often as without, and that is not a validity question.
        // Unicode-aware, and separators too. A number copied out of a PDF or a
        // web page carries non-breaking spaces, and people write HU-12345678
        // and HU.12345678 — none of which is a validity question, all of which
        // the plain \s+ left in place while the docblock claimed otherwise.
        $canonical = strtoupper(preg_replace('/[\s\p{Zs}.\-\x{00A0}]+/u', '', $input) ?? '');

        // + and * are Ireland's legacy shape (IE1+23456A): still valid for
        // existing registrations, still listed by the Commission. Refusing them
        // means such a customer cannot be invoiced at all, because this throws
        // before the engine ever runs.
        if (preg_match('/^([A-Z]{2})[0-9A-Z+*]{2,18}$/', $canonical, $matches) !== 1) {
            // Without the number itself. It is a personal identifier for a sole
            // trader (HUMAN-QUEUE #47), and an exception message is the most
            // reliable way to put a value into a log.
            throw new InvalidArgumentException(
                'That is not a community VAT number: two letters followed by 2 to 18 letters or digits.'
            );
        }

        return new self($canonical, $matches[1]);
    }

    public static function looksValid(string $input): bool
    {
        try {
            self::parse($input);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The ISO 3166-1 alpha-2 country this number belongs to.
     *
     * Almost always the prefix; the exceptions are what this method exists for.
     */
    public function country(): string
    {
        /** @var array<string, string> $exceptions */
        $exceptions = Config::get('ventpay.tax.vat_prefix_countries', []);

        $country = $exceptions[$this->prefix] ?? $this->prefix;

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            // A mistyped mapping would otherwise reach a char(2) column with a
            // CHECK on it — after the network call, as a raw QueryException.
            // Exactly the shape of failure this type was created to end.
            throw new InvalidArgumentException(
                "ventpay.tax.vat_prefix_countries maps '{$this->prefix}' to '{$country}', which is not an "
                .'ISO 3166-1 alpha-2 country code.'
            );
        }

        return $country;
    }

    /** The part after the country prefix, as the verification service wants it. */
    public function digits(): string
    {
        return substr($this->value, 2);
    }
}
