<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The owner's edit of one role's limits: whole HUF, daily at least per transaction. */
final class UpdateRoleLimitRequest extends FormRequest
{
    protected $errorBag = 'limits';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'per_transaction_limit_minor' => ['required', 'integer', 'min:0', 'max:900000000000'],
            'daily_limit_minor' => ['required', 'integer', 'min:0', 'max:900000000000', 'gte:per_transaction_limit_minor'],
        ];
    }

    public function perTransactionMinor(): int
    {
        return (int) $this->validated('per_transaction_limit_minor');
    }

    public function dailyMinor(): int
    {
        return (int) $this->validated('daily_limit_minor');
    }
}
