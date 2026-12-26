<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A request for an accounting report file: a month and a format, both from a
 * closed set. The role is the route's (`finance`).
 */
final class ReportExportRequest extends FormRequest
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
            'format' => ['required', 'string', Rule::enum(ReportFormat::class)],
        ];
    }

    public function period(): ReportPeriod
    {
        return ReportPeriod::parse((string) $this->validated()['period'], app(Tenants::class)->timezone())
            ?? abort(422);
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
