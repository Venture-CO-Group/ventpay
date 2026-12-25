<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST /v1/invoices/{invoice}/document-links` (M7.7): the page's language,
 * and whether ventPay should mail the link to the customer itself.
 */
final class StoreDocumentLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The scope middleware and the caller's own reach (`visibleToCaller`) decide.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var list<string> $locales */
        $locales = app(Repository::class)->get('ventpay.locales.supported', ['en']);

        return [
            'locale' => ['sometimes', 'nullable', 'string', Rule::in($locales)],
            'notify' => ['sometimes', 'boolean'],
        ];
    }

    public function locale(): ?string
    {
        $locale = $this->validated('locale');

        return is_string($locale) ? $locale : null;
    }

    public function notify(): bool
    {
        return (bool) $this->validated('notify', false);
    }
}
