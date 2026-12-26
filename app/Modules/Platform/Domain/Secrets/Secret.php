<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use InvalidArgumentException;
use LogicException;
use WeakMap;

/**
 * A secret in transit: a provider's API key on its way into, or out of, a
 * sealed column (ADR 0014).
 *
 * Built so the usual leaks show nothing. There is no string or JSON form; a
 * dump, an export or a log context prints a placeholder; serialization (a
 * queue payload, a cache, a session) throws; and the constructor parameter is
 * #[\SensitiveParameter], so a stack trace does not carry the value either.
 *
 * The value does not live in a property: var_export() prints properties and
 * ignores __debugInfo(), and json_encode() prints the public ones. It sits in
 * a WeakMap keyed by the object, which no export reaches and which forgets it
 * with the object.
 *
 * PHP strings cannot be wiped: keep a Secret short-lived, and reveal() it only
 * at the one place that needs the bytes (the sealer, an outbound header).
 */
final class Secret
{
    public const REDACTED = '[redacted]';

    /** @var WeakMap<Secret, string>|null */
    private static ?WeakMap $values = null;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        if ($value === '') {
            throw new InvalidArgumentException('A secret is not empty.');
        }

        self::$values ??= new WeakMap;
        self::$values[$this] = $value;
    }

    public function reveal(): string
    {
        return self::$values[$this] ?? throw new LogicException('The secret is gone.');
    }

    /** Whether two secrets hold the same value, in constant time, without revealing either. */
    public function equals(self $other): bool
    {
        return hash_equals($this->reveal(), $other->reveal());
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }

    public function __serialize(): array
    {
        throw new LogicException('A secret is never serialized.');
    }

    /** @param  array<array-key, mixed>  $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A secret is never unserialized.');
    }
}
