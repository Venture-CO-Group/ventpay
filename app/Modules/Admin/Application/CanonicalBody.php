<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

/**
 * The canonical form of a request body, for the step-up binding (ADR 0005):
 * JSON, object keys sorted lexicographically at every level, UTF-8, no
 * insignificant whitespace; the order of arrays is kept.
 */
final class CanonicalBody
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public static function json(array $body): string
    {
        return (string) json_encode(self::sorted($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    public static function hash(array $body): string
    {
        return hash('sha256', self::json($body));
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sorted(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
