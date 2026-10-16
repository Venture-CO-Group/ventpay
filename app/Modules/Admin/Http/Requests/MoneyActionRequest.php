<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Application\CanonicalBody;
use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Platform\Domain\Money\Currency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An admin money action: an amount typed as DECIMAL TEXT, a CODED reason, and
 * the person's own words — by reference, never in the audit (`Reasons`).
 *
 * The browser sends "12" or "12.50", never a number and never minor units: a
 * field that asks for cents makes "12" mean twelve cents. The text is read
 * here, by digits, with the exponent of the currency of the payment or document
 * the action is on (`amountIn`) — the same `DecimalAmount` the catalogue
 * wizards use. No float holds it, and anything the currency cannot express
 * exactly is refused, not rounded.
 */
abstract class MoneyActionRequest extends FormRequest
{
    /** What a bigint column and the daily counter can hold. */
    private const MAX_MINOR = 900_000_000_000;

    /** Each form its own error bag (the screen passes `errorBag`). */
    protected $errorBag = 'money';

    /**
     * The closed list of codes the Domain is given; the person's words go to `Reasons`.
     *
     * @return list<string>
     */
    abstract protected function reasonCodes(): array;

    public function authorize(): bool
    {
        // The route's `admin.session:finance` decides who; the limit decides how much.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^\s*\d{1,16}(?:[.,]\d+)?\s*$/'],
            'reason_code' => ['required', 'string', Rule::in($this->reasonCodes())],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    /**
     * The typed amount in the minor units of THIS currency. Not a positive
     * whole amount the currency can hold, or beyond what a bigint column and the
     * daily counter can carry: a 422 on the `amount` field, in this form's bag.
     */
    public function amountIn(Currency $currency): int
    {
        $minor = DecimalAmount::toMinor($this->validated('amount'), $currency);

        if ($minor === null || $minor < 1 || $minor > self::MAX_MINOR) {
            throw ValidationException::withMessages(['amount' => 'The amount is not valid for this currency.'])->errorBag($this->errorBag);
        }

        return $minor;
    }

    public function reasonCode(): string
    {
        return (string) $this->validated('reason_code');
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }

    /**
     * The binding hash of the step-up: the validated body, canonical.
     */
    public function bodyHash(): string
    {
        return CanonicalBody::hash($this->validated());
    }

    /**
     * The key the Domain deduplicates on. Derived from the Idempotency-Key, so
     * the same intention is the same operation however it arrives — and short,
     * and safe for the Domain's reference pattern.
     */
    public function reference(): string
    {
        return 'adm-'.substr(hash('sha256', $this->idempotencyKey()), 0, 40);
    }
}
