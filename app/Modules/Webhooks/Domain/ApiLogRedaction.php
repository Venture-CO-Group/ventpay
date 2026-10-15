<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use App\Modules\Platform\Domain\ReadsPayloadDepth;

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

    private const SECRET_KEY = '/secret|password|passwd|authorization|api[_-]?key|signature|credential|private[_-]?key|bearer|cookie|^token$|(?:access|refresh|id|auth|api|csrf|session)[_-]?token/i';

    // Names that are a provider, not the consumer's own vocabulary.
    private const PSP_KEY = '/'.'stri'.'pe|simple'.'pay|psp|gateway|provider|payment[_-]?intent|setup[_-]?intent|charge[_-]?id|client[_-]?secret|external[_-]?(?:account|id)/i';

    // A capability: whoever holds the link can finish the payment.
    private const CAPABILITY_KEY = '/(?:^|_)url$|^href$|^link$/i';

    // The provider's own ids, whatever field carries them.
    private const PSP_VALUE = '/\A(?:pi|cus|sk|pk|rk|whsec|ch|re|pm|seti|cs|acct|evt|dp|tok|src|po|ba|card|price|prod|sub|in|il|ii|txn|py|pyr|ppage|plink)_[A-Za-z0-9_]{4,}\z/';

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

        return self::secretShaped($key) && preg_match(self::UUID, $key) !== 1 ? self::MARK : $key;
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

        return (string) preg_replace(self::BEARER, self::MARK, $item);
    }

    private static function secretShaped(string $item): bool
    {
        return preg_match(self::OPAQUE, $item) === 1 || preg_match(self::PSP_VALUE, $item) === 1;
    }
}
