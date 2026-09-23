<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Audit;

/**
 * What must never reach the audit trail.
 *
 * audit_logs is append-only by grant and kept for eight years: the application
 * has no DELETE on it, so a PAN or a password written once cannot be removed
 * from inside ventPay at all. The trail therefore refuses the value rather than
 * trusting every future caller to leave it out.
 */
final class AuditRedaction
{
    /**
     * Substrings, not exact names: card_number, cardNumber and
     * customer_card_number are all the same mistake.
     *
     * @var list<string>
     */
    private const FORBIDDEN = [
        'password', 'secret', 'token', 'api_key', 'apikey', 'private_key',
        'card_number', 'cardnumber', 'cvv', 'cvc', 'security_code',
        'iban', 'authorization', 'bearer',
        // The review found these two getting through: `credentials` and
        // `passphrase` name secrets as plainly as `password` does.
        'credential', 'passphrase',
    ];

    /**
     * A LIST ELEMENT that describes a change names its field in a value —
     * `[{"field": "password", "new": "…"}]` — and a key-only rule lets the
     * sibling value through.
     *
     * NOT `name` OR `key`. The first version of this rule included them and
     * fired on flat data at every level: the catalogue writes
     * `['plan_key' => …, 'name' => 'API Token Pack']`, and the plan keys of a
     * perfectly ordinary token pack were written to the eight-year trail as
     * `[redacted]`. On a screen, over-redaction is an annoyance; in an
     * append-only record it destroys the evidence the record exists for.
     *
     * @var list<string>
     */
    private const NAME_KEYS = ['field', 'attribute', 'property'];

    /**
     * And only when the element also carries a value — otherwise it is not
     * describing a change, and there is nothing beside the name to hide.
     *
     * @var list<string>
     */
    private const VALUE_KEYS = ['old', 'new', 'value', 'before', 'after', 'from', 'to'];

    public const PLACEHOLDER = '[redacted]';

    /**
     * Values longer than this are a document, not a field, and a document in an
     * audit diff is where a payload ends up by accident.
     */
    public const MAX_VALUE_LENGTH = 500;

    /**
     * Redact AND shorten — the write path.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function apply(array $values): array
    {
        return self::walk($values, shorten: true);
    }

    /**
     * Redact only — the READ path.
     *
     * Not `apply()`, and the difference was a blocker: the writer had already
     * shortened the value, and shortening it a second time on the way out
     * cut through the replacement character the first cut had left, produced
     * invalid UTF-8, and made Inertia's `json_encode` fail — the whole audit
     * page came back empty, with a 200. A read may hide more than the writer
     * did; it must never rewrite what was recorded.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function redact(array $values): array
    {
        return self::walk($values, shorten: false);
    }

    public static function isForbidden(string $field): bool
    {
        $normalised = strtolower(str_replace(['-', ' '], '_', $field));

        // Whole words only for the short ones: "plan" and "company" must stay
        // readable, while "pan" and "pan_number" must not.
        if (in_array($normalised, ['pan', 'pan_number', 'card', 'card_no'], true)) {
            return true;
        }

        foreach (self::FORBIDDEN as $forbidden) {
            if (str_contains($normalised, $forbidden)) {
                return true;
            }

        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function walk(array $values, bool $shorten): array
    {
        $redacted = [];

        foreach ($values as $field => $value) {
            if (is_array($value) && is_int($field)) {
                // A list element: the only place a field is named by value.
                $redacted[$field] = self::describesForbiddenChange($value)
                    ? self::hideValues($value)
                    : self::walk($value, $shorten);

                continue;
            }

            $redacted[$field] = self::isForbidden((string) $field)
                ? self::PLACEHOLDER
                : self::value($value, $shorten);
        }

        return $redacted;
    }

    /**
     * @param  array<array-key, mixed>  $element
     */
    private static function describesForbiddenChange(array $element): bool
    {
        $namesForbidden = false;

        foreach (self::NAME_KEYS as $nameKey) {
            if (isset($element[$nameKey]) && is_string($element[$nameKey]) && self::isForbidden($element[$nameKey])) {
                $namesForbidden = true;
            }
        }

        return $namesForbidden && array_intersect(self::VALUE_KEYS, array_keys($element)) !== [];
    }

    /**
     * Keep the name — "the password changed" is what the trail should say —
     * and hide every value beside it.
     *
     * @param  array<array-key, mixed>  $element
     * @return array<array-key, mixed>
     */
    private static function hideValues(array $element): array
    {
        foreach ($element as $key => $value) {
            if (! in_array($key, self::NAME_KEYS, true)) {
                $element[$key] = self::PLACEHOLDER;
            }
        }

        return $element;
    }

    private static function value(mixed $value, bool $shorten): mixed
    {
        if (is_array($value)) {
            return self::walk($value, $shorten);
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = self::insideJson($value, $shorten) ?? self::insideUrls($value);

        if ($shorten && strlen($value) > self::MAX_VALUE_LENGTH) {
            // ON A CHARACTER BOUNDARY. `substr` cut through the middle of a
            // multi-byte character; `json_encode` then substituted U+FFFD for
            // the stump, and the stored value grew past the limit it had just
            // been cut to.
            return mb_strcut($value, 0, self::MAX_VALUE_LENGTH, 'UTF-8').'…';
        }

        return $value;
    }

    /**
     * A string that is itself a JSON object or array is redacted inside and
     * re-encoded — `"payload": "{\"api_key\": …}"` hides a key-named secret
     * one level of quoting down.
     */
    private static function insideJson(string $value, bool $shorten): ?string
    {
        $trimmed = ltrim($value);

        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return null;
        }

        // Big integers as strings, so a re-encode cannot turn
        // 12345678901234567890 into 1.2345678901234567e+19.
        $decoded = json_decode($value, true, 512, JSON_BIGINT_AS_STRING);

        if (! is_array($decoded)) {
            return null;
        }

        $walked = self::walk($decoded, $shorten);

        // WHEN IT DOES CHANGE, two small type shifts come with the
        // re-encode, and they are accepted: a big integer comes back as a
        // quoted string (every digit kept, which a float would not), and an
        // empty object `{}` becomes `[]`. Both happen only to a value that
        // held something to hide.
        //
        // UNCHANGED STAYS BYTE FOR BYTE. Re-encoding a string that held no
        // secret rewrote it anyway — `[1, 2, 3]` became `[1,2,3]`, `{}`
        // became `[]` — and the write path must not rewrite what it did not
        // need to hide.
        if ($walked === $decoded) {
            return $value;
        }

        return (string) json_encode($walked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Credentials written INTO a URL: the userinfo (`https://user:pass@…`),
     * and any query parameter whose NAME is forbidden (`?token=…`). The host,
     * the path and the harmless parameters stay — an audit row that says
     * which endpoint changed is the point of it.
     */
    private static function insideUrls(string $value): string
    {
        $value = (string) preg_replace('~\b([a-z][a-z0-9+.-]*://)[^\s/@]+@~i', '$1'.self::PLACEHOLDER.'@', $value);

        return (string) preg_replace_callback(
            '~([?&])([^=&#\s]+)=([^&#\s]*)~',
            fn (array $m): string => $m[1].$m[2].'='.(self::isForbidden(rawurldecode($m[2])) ? self::PLACEHOLDER : $m[3]),
            $value,
        );
    }
}
