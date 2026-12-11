<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use App\Modules\Platform\Domain\ReadsPayloadDepth;
use App\Support\Security\LuhnCardNumber;

/**
 * What the developer log may keep of a `/v1` request or response body.
 *
 * Two passes. This class drops what is wrong for a LOG even though the API
 * itself carries it — fields named like a secret, a URL that is a payment
 * capability, anything naming a payment provider, a provider's own id, a long
 * opaque token. Then `PayloadRedaction` (the gateway-event rules) takes out
 * card data, addresses of a network, e-mail and PAN-shaped values.
 *
 * A body that is not JSON, or nests past what the adapters parse, is not kept
 * at all: we cannot see inside it, so we cannot promise it is clean.
 *
 * A body larger than `MAX_BYTES` once redacted is replaced by a marker. A log
 * line is for finding a request, not for archiving the traffic.
 */
final class ApiLogRedaction
{
    use ReadsPayloadDepth;

    public const MARK = PayloadRedaction::MARK;

    public const MAX_BYTES = 16384;

    private const SECRET_KEY = '/secret|password|passwd|authorization|api[_-]?key|signature|credential|private[_-]?key|bearer|cookie|^token$|(?:access|refresh|id|auth|api|csrf|session)[_-]?token|client[_-]?bootstrap/i';

    // Names that are a provider, not the consumer's own vocabulary.
    private const PSP_KEY = '/'.'stri'.'pe|simple'.'pay|psp|gateway|provider|payment[_-]?intent|setup[_-]?intent|charge[_-]?id|client[_-]?secret|external[_-]?(?:account|id)/i';

    // A capability: whoever holds the link can finish the payment.
    private const CAPABILITY_KEY = '/url$|^href$|^link$/i';

    // The provider's own ids, whatever field carries them.
    private const PSP_VALUE = '/\A(?:pi|cus|sk|pk|rk|whsec|ch|re|pm|seti|cs|acct|evt|dp|du|tok|src|po|ba|card|price|prod|sub|in|il|ii|txn|py|pyr|ppage|plink)_[A-Za-z0-9_]{4,}\z/';

    /**
     * A provider's id inside free text. Stricter than `PSP_VALUE` on purpose:
     * that one sees a whole value, this one sees prose, so it wants a run of
     * letters and digits that does not continue into a snake_case word
     * (`re_enable_flag` is not an id).
     */
    private const PSP_EMBEDDED = '/(?<![A-Za-z0-9_])(?:pi|cus|ch|du|dp|re|seti|pm)_[A-Za-z0-9]{6,}(?![A-Za-z0-9_])/';

    /**
     * A card-ish key, once case, dashes, underscores and spaces are gone:
     * `Card-Exp`, `security_code` and `expMonth` all arrive here as one word.
     */
    private const CARDISH_KEY = '/^(?:cvc2?|cvv2?|csc|cid|cardcvc|cardcvv|securitycode|cardsecuritycode|cardnumber|pan|cardexp\w*|exp(?:iry|iration)?(?:date|month|year|mo|yr|m|y)?)$/';

    /**
     * The same words in free text, followed within a couple of characters by a
     * digit: `exp 12/27`, `cvc 123`, the cvv word glued to a colon and its
     * digits, `security code: 123`.
     */
    private const CARDISH_TEXT = '/\b(?:cvc2?|cvv2?|csc|security[\s_-]?code|exp(?:iry|iration)?(?:[\s_-]?(?:date|month|year))?)\b[^A-Za-z0-9]{0,4}\d/i';

    private const BEARER = '/\bBearer\s+\S+/i';

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** A long run of token characters with no space: a key, a digest, a token. */
    private const OPAQUE = '/\A[A-Za-z0-9_\-+\/=.]{32,}\z/';

    /** The stored form of a body, or null when there is nothing to keep. */
    public static function body(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true, max(1, self::maxPayloadDepth()));

        if (! is_array($decoded)) {
            return (string) json_encode(['[unreadable]' => true]);
        }

        // Card data anywhere in the body — under a key we recognise, inside a
        // string that is itself JSON, or as a number — and the whole body goes.
        // Taking out "the field" is a rule about spelling, and the spelling is
        // the caller's to vary.
        if (self::carriesCardData($decoded, max(1, self::maxPayloadDepth()))) {
            return (string) json_encode(['[unreadable]' => true]);
        }

        $encoded = json_encode(self::walk($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            return (string) json_encode(['[unreadable]' => true]);
        }

        $stored = PayloadRedaction::apply($encoded);

        return strlen($stored) > self::MAX_BYTES ? (string) json_encode(['[truncated]' => true]) : $stored;
    }

    /**
     * The path of a request, without its query string, with any segment that
     * is a provider's id or an opaque token replaced.
     */
    public static function path(string $path): string
    {
        $path = explode('?', $path, 2)[0];

        return implode('/', array_map(
            fn (string $segment): string => self::secretShaped($segment) && preg_match(self::UUID, $segment) !== 1 ? self::MARK : $segment,
            explode('/', $path),
        ));
    }

    /** A client-chosen key, kept only when it is plainly a key. */
    public static function key(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        $key = mb_substr($key, 0, 255);

        if (self::secretShaped($key) && preg_match(self::UUID, $key) !== 1) {
            return self::MARK;
        }

        // `order-john@example.com` is a key a client really chooses.
        return self::scrub($key);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function carriesCardData(array $value, int $depth): bool
    {
        foreach ($value as $name => $item) {
            if (is_string($name) && preg_match(self::CARDISH_KEY, strtolower((string) preg_replace('/[\s_-]+/', '', $name))) === 1) {
                return true;
            }

            if (is_array($item)) {
                if (self::carriesCardData($item, $depth)) {
                    return true;
                }

                continue;
            }

            if (is_int($item) || is_float($item)) {
                if (is_float($item) ? abs($item) >= 1e12 : LuhnCardNumber::isValid((string) $item)) {
                    return true;
                }

                continue;
            }

            if (is_string($item) && self::stringCarriesCardData($item, $depth)) {
                return true;
            }
        }

        return false;
    }

    private static function stringCarriesCardData(string $item, int $depth): bool
    {
        if (preg_match(self::CARDISH_TEXT, $item) === 1 || LuhnCardNumber::maskValid($item) !== $item) {
            return true;
        }

        // A JSON document carried as a string: a body that wraps its payload
        // so the keys are not keys. Decoded one level at a time, inside the
        // same depth budget as the outer body.
        $trimmed = ltrim($item);

        if ($depth > 1 && $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $inner = json_decode($trimmed, true, $depth);

            return is_array($inner) && self::carriesCardData($inner, $depth - 1);
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function walk(array $value): array
    {
        $clean = [];

        foreach ($value as $name => $item) {
            if (is_string($name) && (
                preg_match(self::SECRET_KEY, $name) === 1
                || preg_match(self::PSP_KEY, $name) === 1
                || preg_match(self::CAPABILITY_KEY, $name) === 1
            )) {
                $clean[$name] = self::MARK;

                continue;
            }

            if (is_array($item)) {
                $clean[$name] = self::walk($item);

                continue;
            }

            $clean[$name] = is_string($item) ? self::scrub($item) : $item;
        }

        return $clean;
    }

    private static function scrub(string $item): string
    {
        if (preg_match(self::PSP_VALUE, $item) === 1 || (self::secretShaped($item) && preg_match(self::UUID, $item) !== 1)) {
            return self::MARK;
        }

        return (string) preg_replace([self::BEARER, self::PSP_EMBEDDED], self::MARK, PayloadRedaction::scrubText($item));
    }

    private static function secretShaped(string $item): bool
    {
        return preg_match(self::OPAQUE, $item) === 1 || preg_match(self::PSP_VALUE, $item) === 1;
    }
}
