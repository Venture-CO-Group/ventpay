<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * Where the next page of a newest-first list starts: the last row's moment and
 * id, so rows sharing a timestamp are neither skipped nor repeated.
 *
 * Opaque to the caller. Decoding is strict — anything that is not exactly what
 * `encode()` writes is "no cursor", never a value that reaches a query.
 */
final readonly class KeysetCursor
{
    private function __construct(public string $at, public string $id) {}

    public static function at(string $at, string $id): self
    {
        return new self($at, $id);
    }

    public static function decode(?string $token): ?self
    {
        if ($token === null || $token === '' || strlen($token) > 200) {
            return null;
        }

        $raw = base64_decode(strtr($token, '-_', '+/'), true);

        if ($raw === false) {
            return null;
        }

        $matched = preg_match(
            '/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:[+-]\d{2}(?::?\d{2})?)?)\|([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/',
            $raw,
            $parts,
        );

        return $matched === 1 ? new self($parts[1], $parts[2]) : null;
    }

    public function encode(): string
    {
        return rtrim(strtr(base64_encode($this->at.'|'.$this->id), '+/', '-_'), '=');
    }
}
