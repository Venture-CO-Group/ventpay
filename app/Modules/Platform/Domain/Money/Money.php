<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount of money: integer minor units and a currency, and nothing else.
 *
 * There is no float constructor, because a float cannot hold a cent exactly,
 * and no single-column "127.00 EUR" representation, because parsing money back
 * out of a string is where a rounding error hides. Every operation returns a
 * new instance; an amount is rounded once in its life.
 *
 * Conversion between currencies is deliberately absent — that belongs to the
 * Fx module, which records the rate it used.
 */
/**
 * @implements Arrayable<string, int|string>
 */
final readonly class Money implements Arrayable, JsonSerializable
{
    private function __construct(
        public int $amountMinor,
        public Currency $currency,
    ) {}

    public static function of(int $amountMinor, Currency $currency): self
    {
        return new self($amountMinor, $currency);
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    public function plus(self $addend): self
    {
        $this->assertSameCurrency($addend);

        return new self(Rounding::add($this->amountMinor, $addend->amountMinor), $this->currency);
    }

    public function minus(self $subtrahend): self
    {
        $this->assertSameCurrency($subtrahend);

        return new self(Rounding::subtract($this->amountMinor, $subtrahend->amountMinor), $this->currency);
    }

    /**
     * Multiplication by a whole number needs no rounding, which is why it is
     * the only multiplication here. A fractional factor is a Percentage.
     */
    public function times(int $factor): self
    {
        return new self(Rounding::multiply($this->amountMinor, $factor), $this->currency);
    }

    public function negate(): self
    {
        return new self(Rounding::multiply($this->amountMinor, -1), $this->currency);
    }

    public function absolute(): self
    {
        return $this->isNegative() ? $this->negate() : $this;
    }

    /**
     * A share of this amount, rounded half up — away from zero, so reversing
     * the sign does not change the magnitude.
     */
    public function percentage(Percentage $percentage): self
    {
        return new self(
            Rounding::halfUp($this->amountMinor, $percentage->basisPoints, Percentage::SCALE),
            $this->currency
        );
    }

    /**
     * The net amount inside this gross one, for a given rate: gross * 10000 /
     * (10000 + rate). Taking gross minus net for the tax then always sums back
     * to the gross, which a separately rounded tax line would not.
     */
    public function netOf(Percentage $percentage): self
    {
        return new self(
            Rounding::halfUp($this->amountMinor, Percentage::SCALE, Percentage::SCALE + $percentage->basisPoints),
            $this->currency
        );
    }

    /**
     * The tax inside this gross amount: gross minus net.
     *
     * The other route — net times rate — gives a different number for roughly
     * a fifth of amounts, and one of them does not sum back to the gross. This
     * method exists so a caller does not get to pick the wrong one.
     */
    public function taxOf(Percentage $percentage): self
    {
        return $this->minus($this->netOf($percentage));
    }

    /**
     * Split this amount by the given ratios using the largest remainder
     * method. The parts sum to exactly this amount — not approximately, and
     * not with a lost minor unit.
     *
     * @param  list<int>  $ratios
     * @return list<self>
     */
    public function allocate(array $ratios): array
    {
        return array_map(
            fn (int $minor): self => new self($minor, $this->currency),
            Allocator::largestRemainder($this->amountMinor, $ratios)
        );
    }

    /**
     * @return list<self>
     */
    public function allocateEvenly(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException("Allocation needs at least one part, got {$parts}.");
        }

        return $this->allocate(array_fill(0, $parts, 1));
    }

    public function isZero(): bool
    {
        return $this->amountMinor === 0;
    }

    public function isNegative(): bool
    {
        return $this->amountMinor < 0;
    }

    public function isPositive(): bool
    {
        return $this->amountMinor > 0;
    }

    public function equals(self $other): bool
    {
        return $this->amountMinor === $other->amountMinor && $this->currency->is($other->currency);
    }

    public function compareTo(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->amountMinor <=> $other->amountMinor;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function isLessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    /**
     * A human-readable form for logs and fixtures. The API's formatting is a
     * presentation decision made once, in one place, not here.
     */
    public function formatted(): string
    {
        if ($this->currency->exponent === 0) {
            return $this->amountMinor.' '.$this->currency->code;
        }

        // Not abs(): abs(PHP_INT_MIN) is a float. The digits carry no sign, so
        // stripping it from the string is both exact and cheap.
        $digits = ltrim((string) $this->amountMinor, '-');
        $minorUnits = (string) $this->currency->minorUnits();

        $units = bcdiv($digits, $minorUnits, 0);
        $fraction = bcsub($digits, bcmul($units, $minorUnits, 0), 0);
        $sign = $this->amountMinor < 0 ? '-' : '';

        return $sign.$units.'.'.str_pad($fraction, $this->currency->exponent, '0', STR_PAD_LEFT)
            .' '.$this->currency->code;
    }

    /**
     * @return array{amount_minor: int, currency: string}
     */
    public function toArray(): array
    {
        return [
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency->code,
        ];
    }

    /**
     * A human-readable form in the given locale's own grouping, decimal
     * separator and currency symbol placement (HUMAN-QUEUE #98) — what the
     * `/v1` `display` field carries, never what a client parses back.
     */
    public function displayIn(string $locale): string
    {
        return MoneyDisplay::format($this, $locale);
    }

    /**
     * `toArray()` plus `display`, additively: `toArray()` itself stays
     * exactly what it was, because it has no parameter to carry a locale with
     * and `Arrayable`'s automatic conversion (a `Collection` holding a
     * `Money`) depends on that two-key shape never growing one.
     *
     * @return array{amount_minor: int, currency: string, display: string}
     */
    public function toArrayLocalized(string $locale): array
    {
        return [...$this->toArray(), 'display' => $this->displayIn($locale)];
    }

    /**
     * @return array{amount_minor: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private function assertSameCurrency(self $other): void
    {
        if (! $this->currency->is($other->currency)) {
            throw CurrencyMismatch::between($this->currency, $other->currency);
        }
    }
}
