<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Application\CanonicalBody;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An admin money action: a whole amount in minor units, a CODED reason, and the
 * person's own words — by reference, never in the audit (`Reasons`).
 *
 * The amount is `integer` and capped: no float, no "1e3", nothing beyond what a
 * bigint column and the daily counter can hold.
 */
abstract class MoneyActionRequest extends FormRequest
{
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
            'amount_minor' => ['required', 'integer', 'min:1', 'max:900000000000'],
            'reason_code' => ['required', 'string', Rule::in($this->reasonCodes())],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    public function amountMinor(): int
    {
        return (int) $this->validated('amount_minor');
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
