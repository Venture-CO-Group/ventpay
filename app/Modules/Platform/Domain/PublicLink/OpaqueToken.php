<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\PublicLink;

/**
 * The credential of a public token page (ADR 0007): 32 random bytes,
 * base64url without padding — 43 characters, nothing derived from an id. Only
 * its SHA-256 is ever stored; the token itself is handed out once.
 */
final readonly class OpaqueToken
{
    private const SHAPE = '/^[A-Za-z0-9_-]{43}\z/';

    private function __construct(public string $value) {}

    public static function generate(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    /** Null for anything that cannot be a token: refused before any lookup. */
    public static function parse(string $value): ?self
    {
        return preg_match(self::SHAPE, $value) === 1 ? new self($value) : null;
    }

    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
