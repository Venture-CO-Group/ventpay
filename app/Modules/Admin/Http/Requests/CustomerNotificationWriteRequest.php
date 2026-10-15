<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Switching one customer notification on or off: the choice, nothing else —
 * which notification is in the route.
 */
final class CustomerNotificationWriteRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->errorBag = 'notification-'.(string) $this->route('event');
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['enabled' => ['required', 'boolean']];
    }

    public function enabled(): bool
    {
        return $this->boolean('enabled');
    }
}
