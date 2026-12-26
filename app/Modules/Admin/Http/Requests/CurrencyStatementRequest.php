<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A request for a currency statement file (M7.11): a month, a currency the
 * platform knows and CSV or PDF, all from closed sets. The role is the route's
 * (`finance`).
 */
final class CurrencyStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'format' => ['required', 'string', Rule::in([ReportFormat::Csv->value, ReportFormat::Pdf->value])],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $currency = $this->input('currency');

                if (! is_string($currency) || $validator->errors()->has('currency')) {
                    return;
                }

                try {
                    app(Currencies::class)->get($currency);
                } catch (UnknownCurrency) {
                    $validator->errors()->add('currency', 'Unknown currency.');
                }
            },
        ];
    }

    public function period(): ReportPeriod
    {
        return ReportPeriod::parse((string) $this->validated()['period'], app(Tenants::class)->timezone())
            ?? abort(422);
    }

    public function currencyCode(): string
    {
        return (string) $this->validated()['currency'];
    }

    public function exportFormat(): ReportFormat
    {
        return ReportFormat::from((string) $this->validated()['format']);
    }

    public function subject(): string
    {
        $identity = $this->attributes->get('admin_identity');

        return $identity instanceof SsoIdentity ? $identity->subject : abort(401);
    }
}
