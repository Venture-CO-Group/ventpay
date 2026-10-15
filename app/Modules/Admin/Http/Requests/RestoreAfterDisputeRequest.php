<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The owner's restore after a lost dispute (HUMAN-QUEUE #105 b): a reason, nothing else. */
final class RestoreAfterDisputeRequest extends FormRequest
{
    protected $errorBag = 'restore';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:500']];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
