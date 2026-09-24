<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The reason every override must carry — the owner's decision of 2026-09-24.
 * A reason of a word or two explains nothing a year later, so it has a floor.
 */
class DunningOverrideRequest extends FormRequest
{
    /** Each form its own bag: an error on one must not light up the other. */
    protected $errorBag = 'stop';

    public function authorize(): bool
    {
        // The route's `admin.session:finance` decides who; this decides what.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
