<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * Now, or a moment ahead — at most thirty days: further than that is not a
 * reschedule but a pause, and the entitlement ladder keeps walking meanwhile.
 */
final class DunningRescheduleRequest extends DunningOverrideRequest
{
    public const MAX_DAYS_AHEAD = 30;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'when' => ['required', 'in:now,at'],
            'at' => [
                'required_if:when,at',
                'nullable',
                'date',
                'after:now',
                'before_or_equal:'.Date::now()->addDays(self::MAX_DAYS_AHEAD)->toIso8601String(),
            ],
        ];
    }

    public function moment(): Carbon
    {
        return $this->validated('when') === 'now'
            ? Date::now()
            : Carbon::parse((string) $this->validated('at'));
    }
}
