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
     * Keys under which a LIST-SHAPED change names its field — `[{"field":
     * "password", "new": "…"}]`. There the forbidden word is a value, not a
     * key, and a key-only rule lets the sibling value through.
     *
     * @var list<string>
     */
    private const NAME_KEYS = ['field', 'name', 'key', 'attribute', 'property'];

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
        // A list-shaped change names its field in a sibling value. If that
        // name is forbidden, every other value in the same object goes.
        $namesForbiddenField = false;

        foreach (self::NAME_KEYS as $nameKey) {
            if (isset($values[$nameKey]) && is_string($values[$nameKey]) && self::isForbidden($values[$nameKey])) {
                $namesForbiddenField = true;
            }
        }

        $redacted = [];

        foreach ($values as $field => $value) {
            $isNameKey = in_array($field, self::NAME_KEYS, true);

            $redacted[$field] = self::isForbidden((string) $field) || ($namesForbiddenField && ! $isNameKey)
                ? self::PLACEHOLDER
                : self::value($value, $shorten);
        }

        return $redacted;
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

        $decoded = json_decode($value, true);

        if (! is_array($decoded)) {
            return null;
        }

        return (string) json_encode(self::walk($decoded, $shorten), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
