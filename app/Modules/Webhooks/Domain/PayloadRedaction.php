<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use App\Modules\Platform\Domain\ReadsPayloadDepth;
use App\Support\Security\LuhnCardNumber;

/**
 * What we are not allowed to keep, removed before the body is stored.
 *
 * The specification says store the raw body, and the second and twelfth
 * prohibitions say card data and raw addresses live nowhere — not in a log,
 * not in an error message, and not in a table with no DELETE grant on it.
 * Where those two meet, the prohibitions win, because they are absolute and
 * the reason for the raw body is not.
 *
 * It is a real conflict, not a technicality. A `payment_intent.payment_failed`
 * carries `last_payment_error.payment_method.card.exp_month` and the customer's
 * name, e-mail and billing address; a `charge.*` carries
 * `payment_method_details.card.exp_*`; a `review.*` carries `ip_address`. Which
 * of those arrive is a checkbox in the provider's dashboard, so no amount of
 * care in this repository decides it.
 *
 * What the raw body was for survives: the signature was checked on arrival,
 * against the bytes as they came, and `payload_digest` records what those bytes
 * were. Replay does not re-read the payload either — it asks the provider what
 * is true now. What is left is everything the processor uses (`id`, `type`,
 * `created`, the object it names) and everything a human needs to understand
 * what happened, minus the fields nobody is allowed to hold.
 *
 * Provider-agnostic on purpose. A redactor that knew Stripe's schema would be
 * exactly as correct as our reading of it, and the next adapter would start
 * from nothing. This one works on field names and on the shape of values, so a
 * field nobody anticipated is still caught when it looks like a card number or
 * an address.
 */
final class PayloadRedaction
{
    use ReadsPayloadDepth;

    public const MARK = '[redacted]';

    /**
     * Fields whose value never survives, at any depth.
     *
     * Expiry is on this list and `last4` is not, deliberately: the second
     * prohibition names PAN, CVV and expiry, while the last four digits are
     * what a customer recognises their own card by, and we store them on
     * `payment_methods` for that reason.
     */
    private const FORBIDDEN_FIELDS = [
        'exp_month', 'exp_year', 'exp_date', 'expiry', 'expiration',
        'number', 'card_number', 'pan', 'cvc', 'cvv', 'cvv2', 'iin',
        'fingerprint', 'dynamic_last4',
        // The same names as the second provider spells them. The value rules
        // below catch a PAN or an e-mail by SHAPE whatever the field is
        // called, but an expiry month arrives as the integer 12 — which
        // matches no shape and, under a name this list did not know, went
        // into `gateway_events.payload` untouched. That table has no DELETE
        // grant and no tenant column.
        'expmonth', 'expyear', 'cardnumber', 'clientip', 'ipaddress',
        // The twelfth prohibition: country code yes, address no.
        'ip_address', 'ip', 'client_ip',
        // A bank account's or payment method's holder: a person's name
        // (Connect V3b security review), wherever it appears.
        'account_holder_name',
        // Not card data, but a live capability: a client secret in a table is
        // a way to confirm somebody else's payment.
        'client_secret',
        // Not named by any prohibition, and kept out anyway. It is the field a
        // deletion request is actually about, it sits here in a table with no
        // tenant and no DELETE grant, and nothing in the processing path reads
        // it. Three separate spellings, because the provider uses all three.
        'email', 'receipt_email', 'customer_email',
        // A charge's receipt link (Connect V4b review, S9): a bearer address
        // that shows the guest's receipt to whoever holds it.
        'receipt_url',
    ];

    /**
     * Free text on a connected account's money objects — the merchant's own
     * `description` and `metadata`, where a guest's name ends up (Connect V4b
     * review, S9). Dropped whole from Connect payment and refund events: the
     * object is always read back, and processing reads only its id.
     */
    private const CONNECT_MONEY_FREE_TEXT = ['description', 'metadata'];

    private const CONNECT_MONEY_TYPES = '/^(payment_intent|charge|refund)\./';

    /**
     * Objects that exist to carry a person or a card. Dropped whole, because
     * naming their fields one by one is a list that goes stale silently.
     *
     * Only when the value is an object: `payment_method` is a `pm_…` token at
     * the top of an intent, and a token is the thing SAQ-A is built on — it is
     * the nested object of the same name that holds the card.
     */
    private const FORBIDDEN_OBJECTS = [
        'card', 'card_present', 'payment_method', 'payment_method_details',
        'payment_method_options', 'billing_details', 'owner', 'shipping',
        'customer_details', 'address', 'ip_address_location', 'source',
        'radar_options',
        // A dispute's evidence (HUMAN-QUEUE #28): the customer's name, billing
        // and shipping address, email and purchase IP — as plain strings, so
        // no `address` object catches them. Processing reads nothing from it.
        'evidence',
        // A connected account's snapshot (ADR 0012 14. (g), Connect V3b): the
        // representative's and the company's identity, the payout bank
        // account, the merchant's support contact, the terms-acceptance
        // browser, and the requirement errors' free-text reasons. The account
        // is always read back; nothing in processing reads these.
        'individual', 'company', 'external_accounts', 'business_profile',
        'tos_acceptance', 'errors', 'representative', 'person',
        // `settings`: the statement descriptor and the dashboard display name
        // carry a sole trader's own name (V3b security review).
        'settings',
        // A merchant checkout (Connect V4a): the guest's shipping name and
        // address and whatever they typed into custom fields. The checkout is
        // always read back; nothing in processing reads these.
        'shipping_details', 'collected_information', 'custom_fields',
    ];

    /**
     * A card number's shape, with or without the usual separators.
     *
     * Twelve digits at the low end, not thirteen: ISO 7812 allows a
     * twelve-digit number, and a pattern that starts at thirteen lets exactly
     * those through.
     */
    private const PAN_SHAPE = '/^\s*(?:\d[ -]?){11,18}\d\s*$/';

    /**
     * An address literal, tightly. A loose pattern would also swallow a bare
     * clock time, and a redaction that eats ordinary values teaches everyone
     * to stop trusting the mark.
     */
    private const IPV4_SHAPE = '/^\s*(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}\s*$/';

    /**
     * The dot is in the character class for the IPv4-mapped form
     * (`::ffff:203.0.113.9`), which otherwise passed both patterns — the IPv6
     * one because it rejected the dots, the IPv4 one because it is anchored.
     */
    private const IPV6_SHAPE = '/^\s*(?=.*::|(?:[0-9A-Fa-f]{1,4}:){7})[0-9A-Fa-f:.]{2,45}\s*$/';

    /**
     * Things that may not be kept even when they are only part of a longer
     * string — which is where the whole-value patterns above stop being
     * enough.
     *
     * A 3DS redirect is the case that matters: the field is called `url`, so
     * no name rule fires, and the client secret sits in its query string.
     * That URL is the capability the `client_secret` entry above exists to
     * keep out, and it was walking straight past it on every
     * `requires_action` event.
     */
    private const EMBEDDED_SHAPES = [
        // A client secret, however it is carried.
        '/[A-Za-z0-9_]*_secret_[A-Za-z0-9_-]+/',
        '/client_secret=[^&\s"]+/i',
        // An IPv6 literal inside a message, the IPv4-mapped form included. It
        // runs BEFORE the IPv4 rule, which would otherwise take the tail of
        // `::ffff:203.0.113.9` and leave the rest. The token must carry a `::`
        // or all eight groups, so a clock time (`12:30:00`) or a ratio (`3:2`)
        // is not an address; the lookbehind keeps `Foo::bar` out as well. A
        // `key:` prefix (`remote_addr:2001:db8::5`) used to shield the address,
        // because ANY colon before the token stopped it: a single colon after
        // a letter or underscore now starts one (security re-review). And the
        // long IPv4-mapped form (`0:0:0:0:0:ffff:1.2.3.4`) counts as eight.
        '/(?:(?<![0-9A-Za-z:.])|(?<=[A-Za-z_]:))(?=[0-9A-Fa-f:.]*::|(?:[0-9A-Fa-f]{1,4}:){7}|(?:[0-9A-Fa-f]{1,4}:){6}\d)(?=[:.]*[0-9A-Fa-f])[0-9A-Fa-f:.]{2,45}(?![0-9A-Za-z:])/',
        // An address literal inside a message.
        '/(?<![0-9.])(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}(?![0-9.])/',
        // An e-mail address inside a message.
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
    ];

    public static function apply(string $payload): string
    {
        $decoded = json_decode($payload, true, self::maxPayloadDepth());

        if (! is_array($decoded)) {
            // Not JSON, or nested past what the adapters parse. We cannot see
            // inside it, so we cannot promise it holds nothing forbidden — and
            // storing it on that promise is the thing this class exists to
            // stop. What is left is the digest, which proves what arrived
            // without keeping it, and the columns beside the payload: the
            // type, the object it named, and when.
            return (string) json_encode(['[unreadable]' => true]);
        }

        if (is_string($decoded['account'] ?? null) && is_string($decoded['type'] ?? null)
            && preg_match(self::CONNECT_MONEY_TYPES, $decoded['type']) === 1 && is_array($decoded['data'] ?? null)) {
            $decoded['data'] = self::dropFreeText($decoded['data']);
        }

        $encoded = json_encode(self::walk($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Encoding can fail on what decoding accepted — malformed UTF-8 inside
        // a string, most plausibly. Storing nothing is better than storing
        // `false` cast to an empty string and calling it the provider's
        // message; the digest still records what arrived.
        return $encoded === false ? (string) json_encode(['[unreadable]' => true]) : $encoded;
    }

    public static function digest(string $payload): string
    {
        return hash('sha256', $payload);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function walk(array $value): array
    {
        $clean = [];

        foreach ($value as $key => $item) {
            $name = is_string($key) ? strtolower($key) : '';

            if (in_array($name, self::FORBIDDEN_FIELDS, true)) {
                $clean[$key] = self::MARK;

                continue;
            }

            if (is_array($item)) {
                $clean[$key] = in_array($name, self::FORBIDDEN_OBJECTS, true)
                    ? self::MARK
                    : self::walk($item);

                continue;
            }

            $clean[$key] = self::scrub($item);
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function dropFreeText(array $value): array
    {
        $kept = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), self::CONNECT_MONEY_FREE_TEXT, true)) {
                continue;
            }

            $kept[$key] = is_array($item) ? self::dropFreeText($item) : $item;
        }

        return $kept;
    }

    private static function scrub(mixed $item): mixed
    {
        // HUMAN-QUEUE #96 (e): a PAN sent as a bare JSON number rather than a
        // string is the same prohibited value in a different encoding — a
        // provider's own choice, not something this class controls.
        if (is_int($item)) {
            return LuhnCardNumber::isValid((string) $item) ? self::MARK : $item;
        }

        if (is_float($item)) {
            // A float this large cannot be Luhn-checked reliably (PR #91
            // review NIT): PHP's default string cast switches to scientific
            // notation well inside PAN magnitude — a 16-digit test PAN cast
            // this way reads as `"4.1111111111111E+15"`, which contains no
            // 16-digit run to check at all, so a real PAN sent this way
            // walked straight past the check below. `1e12` is comfortably
            // under the twelve-digit floor `PAN_SHAPE` itself uses — small
            // enough that nothing this shape-unsafe is worth trying to read
            // digit-exactly, so it is redacted unconditionally rather than
            // Luhn-checked.
            return abs($item) >= 1e12 ? self::MARK : (LuhnCardNumber::isValid((string) $item) ? self::MARK : $item);
        }

        if (! is_string($item)) {
            return $item;
        }

        // The shape check catches what the name list does not: a field nobody
        // anticipated, holding something nobody may hold.
        foreach ([self::PAN_SHAPE, self::IPV4_SHAPE, self::IPV6_SHAPE] as $shape) {
            if (preg_match($shape, $item) === 1) {
                return self::MARK;
            }
        }

        // A PAN sitting INSIDE a longer string, not the whole value — the
        // case `PAN_SHAPE` above cannot catch, because it is anchored to the
        // whole string. Luhn-checked here rather than shape-only, because
        // unanchored a shape check alone would eat any 13-19 digit run —
        // an order id, a phone number — that happens to sit in free text.
        return self::scrubText($item);
    }

    /**
     * A string we keep, with the forbidden parts of it taken out — a redirect
     * URL still says where the customer was sent, without carrying the secret
     * that lets anyone finish the payment. Public because a value that is not
     * a body field (the developer log's Idempotency-Key) needs the same
     * embedded rules and no others.
     */
    public static function scrubText(string $item): string
    {
        return (string) preg_replace(self::EMBEDDED_SHAPES, self::MARK, LuhnCardNumber::maskValid($item));
    }
}
