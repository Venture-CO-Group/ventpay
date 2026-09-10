<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Money;

use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Maps a Money onto an `<attribute>_minor` BIGINT and a `<attribute:currency>`
 * CHAR(3) pair.
 *
 * Two columns, never one: a "127.00 EUR" string has to be parsed back, and
 * that parse is where a rounding error hides. The exponent comes from the
 * currency table on the way out, so a forint cannot return as a hundredth of
 * itself.
 *
 * @implements CastsAttributes<Money|null, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    public function __construct(
        private readonly ?string $amountColumn = null,
        private readonly ?string $currencyColumn = null,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $minor = $attributes[$this->amountColumn($key)] ?? null;
        $code = $attributes[$this->currencyColumn($key)] ?? null;

        if ($minor === null || $code === null) {
            return null;
        }

        return Money::of((int) $minor, app(Currencies::class)->get((string) $code));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [
                $this->amountColumn($key) => null,
                $this->currencyColumn($key) => null,
            ];
        }

        if (! $value instanceof Money) {
            // A float or a "127.00" string is exactly what this cast exists to
            // keep out of the database.
            throw new InvalidArgumentException(
                'A money attribute takes a Money instance, got '.get_debug_type($value).'.'
            );
        }

        return [
            $this->amountColumn($key) => $value->amountMinor,
            $this->currencyColumn($key) => $value->currency->code,
        ];
    }

    private function amountColumn(string $key): string
    {
        return $this->amountColumn ?? $key.'_minor';
    }

    private function currencyColumn(string $key): string
    {
        return $this->currencyColumn ?? 'currency';
    }
}
