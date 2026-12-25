<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * An ISO 3166-1 alpha-2 country code, checked against the standard.
 *
 * A positive list, and the difference from what came before is the whole point.
 * Rejecting the codes known to be VAT prefixes — EL, and XI the day it matters
 * — is a denylist with one entry on it, and everything not on it passes: SP
 * (an alias several payment forms and older systems still emit), UK, ZZ. None
 * of those is on the member state list either, so each one puts an intra-Union
 * sale on the outside-scope branch at zero per cent, with self-consistent
 * evidence and nothing to review. A Spanish consumer's hundred euros would
 * carry no VAT at all.
 *
 * The list is a constant rather than configuration because it is a published
 * standard, not a policy: which countries exist is not something this system's
 * owner decides, and the fourteen prohibitions are about rates, which are. The
 * member state subset stays in configuration, where it belongs — a state
 * joining or leaving the Union is exactly the kind of change that should not
 * need a release.
 */
final readonly class CountryCode
{
    /**
     * ISO 3166-1 alpha-2, officially assigned. Not the user-assigned range
     * (AA, QM–QZ, XA–XZ, ZZ) — those are private use, and one of them, XI, is
     * a VAT prefix rather than a country.
     *
     * @var list<string>
     */
    private const ASSIGNED = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ',
        'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS',
        'BT', 'BV', 'BW', 'BY', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN',
        'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE',
        'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GF',
        'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM',
        'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM',
        'JO', 'JP', 'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC',
        'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK',
        'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA',
        'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG',
        'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW',
        'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS',
        'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO',
        'TR', 'TT', 'TV', 'TW', 'TZ', 'UA', 'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI',
        'VN', 'VU', 'WF', 'WS', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
    ];

    private function __construct(public string $value) {}

    /**
     * Every officially assigned code, for a screen that offers a choice.
     *
     * @return list<string>
     */
    public static function assigned(): array
    {
        return self::ASSIGNED;
    }

    public static function parse(string $input): self
    {
        $code = strtoupper(trim($input));

        /** @var array<string, string> $vatPrefixes */
        $vatPrefixes = Config::get('ventpay.tax.vat_prefix_countries', []);

        // Only for keys that are NOT themselves countries. Monaco is the case
        // that will come: MC maps to FR for VAT purposes and is a real ISO
        // code, so a blanket rejection would make every Monegasque customer
        // throw at this boundary — with a message telling them to use FR, which
        // would move the place of supply as well.
        if (array_key_exists($code, $vatPrefixes) && ! in_array($code, self::ASSIGNED, true)) {
            // Named separately from "not a country", because the caller's
            // mistake is a specific and recoverable one: they have a VAT
            // prefix where they think they have a country, and the message
            // says which code to use instead. Mapping it silently would leave
            // that source unfixed and the next field wrong too.
            throw new InvalidArgumentException(
                "'{$code}' is a VAT number prefix, not an ISO 3166-1 country code — use '{$vatPrefixes[$code]}'."
            );
        }

        if (! in_array($code, self::ASSIGNED, true)) {
            throw new InvalidArgumentException(
                "'{$code}' is not an officially assigned ISO 3166-1 alpha-2 country code."
            );
        }

        return new self($code);
    }
}
