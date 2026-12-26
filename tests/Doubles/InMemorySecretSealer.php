<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;

/**
 * A {@see SecretSealer} for tests whose subject is NOT the cryptography: it
 * keeps the one property the callers depend on — a sealed text opens only
 * under the binding it was sealed with — without a library, so the feature
 * tests run in the zero-credentials job as well. It is no cipher and it never
 * leaves tests/; the real format and the real primitives are exercised by the
 * known-answer tests (tests/Unit/Platform/Secrets) on the real library.
 */
final class InMemorySecretSealer implements SecretSealer
{
    /** @var array<string, array{kid: string, binding: string, value: string}> */
    private array $store = [];

    private int $counter = 0;

    /** A ring that is usable but refuses to seal (a native-library fault): `available()` stays true. */
    public bool $failSeals = false;

    public function __construct(private string $activeKid = 'k1', private bool $available = true) {}

    /** The ring goes away (or comes back) under a running application: the instance stays the one everything holds. */
    public function setAvailable(bool $available): void
    {
        $this->available = $available;
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function unavailableReason(): ?string
    {
        return $this->available ? null : SecretSealer::UNAVAILABLE_KEY_RING;
    }

    public function seal(Secret $secret, SecretBinding $binding): string
    {
        $this->require();

        if ($this->failSeals) {
            throw new SealRefused;
        }

        $sealed = 'mem.'.++$this->counter.'.'.$this->activeKid;
        $this->store[$sealed] = ['kid' => $this->activeKid, 'binding' => self::describe($binding), 'value' => $secret->reveal()];

        return $sealed;
    }

    public function open(string $sealed, SecretBinding $binding): Secret
    {
        $this->require();
        $entry = $this->store[$sealed] ?? throw new SealRefused;

        if ($entry['binding'] !== self::describe($binding)) {
            throw new SealRefused;
        }

        return new Secret($entry['value']);
    }

    public function needsRewrap(string $sealed): bool
    {
        return isset($this->store[$sealed]) && $this->store[$sealed]['kid'] !== $this->activeKid;
    }

    public function rewrap(string $sealed, SecretBinding $binding): string
    {
        return $this->seal($this->open($sealed, $binding), $binding);
    }

    public function keyIdOf(string $sealed): ?string
    {
        return $this->store[$sealed]['kid'] ?? null;
    }

    public function activeKeyId(): ?string
    {
        return $this->available ? $this->activeKid : null;
    }

    public function keyIds(): array
    {
        return $this->available ? [$this->activeKid] : [];
    }

    /** Forget a sealed text, as a ring that lost its key would: the row stays and no longer opens. */
    public function forget(string $sealed): void
    {
        unset($this->store[$sealed]);
    }

    private function require(): void
    {
        if (! $this->available) {
            throw new SealRefused;
        }
    }

    private static function describe(SecretBinding $b): string
    {
        return implode('|', [$b->tenantId, $b->world->value, $b->owner, $b->accountId, $b->slot]);
    }
}
