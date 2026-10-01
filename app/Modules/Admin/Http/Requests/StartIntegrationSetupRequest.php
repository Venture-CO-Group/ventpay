<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR 0003 §2 step 1: the app's name and its `customer_ref` prefix.
 */
final class StartIntegrationSetupRequest extends FormRequest
{
    protected $errorBag = 'start';

    public function authorize(): bool
    {
        // The route's `admin.session:admin` decides who; this decides what.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'app_name' => ['required', 'string', 'min:1', 'max:255'],
            'customer_ref_prefix' => ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9-]*$/'],
        ];
    }

    public function appName(): string
    {
        return trim((string) $this->validated('app_name'));
    }

    public function customerRefPrefix(): string
    {
        return (string) $this->validated('customer_ref_prefix');
    }
}
