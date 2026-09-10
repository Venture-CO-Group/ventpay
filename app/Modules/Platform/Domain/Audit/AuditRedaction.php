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
    ];

    public const PLACEHOLDER = '[redacted]';

    /**
     * Values longer than this are a document, not a field, and a document in an
     * audit diff is where a payload ends up by accident.
     */
    public const MAX_VALUE_LENGTH = 500;

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function apply(array $values): array
    {
        $redacted = [];

        foreach ($values as $field => $value) {
            $redacted[$field] = self::isForbidden((string) $field)
                ? self::PLACEHOLDER
                : self::limit($value);
        }

        return $redacted;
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

    private static function limit(mixed $value): mixed
    {
        if (is_string($value) && strlen($value) > self::MAX_VALUE_LENGTH) {
            return substr($value, 0, self::MAX_VALUE_LENGTH).'…';
        }

        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return self::apply($value);
        }

        return $value;
    }
}
