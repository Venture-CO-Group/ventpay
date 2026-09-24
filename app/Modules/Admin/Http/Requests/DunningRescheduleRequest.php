<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Platform\Domain\Contracts\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * Now, or a moment ahead — at most thirty days: further than that is not a
 * reschedule but a pause, and the entitlement ladder keeps walking meanwhile.
 *
 * A moment WITHOUT an offset — what a `datetime-local` field sends — is the
 * TENANT's wall clock, which is how the screen shows the schedule. Read in the
 * application's zone (UTC), "Friday 23:00" in Budapest became Saturday 01:00.
 */
final class DunningRescheduleRequest extends DunningOverrideRequest
{
    public const MAX_DAYS_AHEAD = 30;

    protected $errorBag = 'reschedule';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'when' => ['required', 'in:now,at'],
            // A wall-clock moment as the field sends it, optionally with an
            // offset. Nothing relative: `tomorrow` would slip through as a
            // midnight charge the screen never offered.
            'at' => ['required_if:when,at', 'nullable', 'string', 'regex:/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}(:\\d{2})?(Z|[+-]\\d{2}:\\d{2})?$/'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->input('when') !== 'at') {
                return;
            }

            $moment = $this->parsed();

            if ($moment === null) {
                $validator->errors()->add('at', 'The moment is not a date.');
            } elseif ($moment->lessThanOrEqualTo(Date::now())) {
                $validator->errors()->add('at', 'The moment has to be in the future.');
            } elseif ($moment->greaterThan(Date::now()->addDays(self::MAX_DAYS_AHEAD))) {
                $validator->errors()->add('at', 'The moment can be at most '.self::MAX_DAYS_AHEAD.' days ahead.');
            }
        }];
    }

    public function moment(): Carbon
    {
        return $this->validated('when') === 'now' ? Date::now() : ($this->parsed() ?? Date::now());
    }

    private function parsed(): ?Carbon
    {
        $raw = $this->input('at');

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            // The zone applies only when the string carries no offset of its own.
            $moment = Carbon::parse($raw, app(Tenants::class)->timezone());
        } catch (Throwable) {
            return null;
        }

        // A real calendar day: `2026-02-31` would otherwise roll over to
        // March 3rd and quietly schedule a different day.
        return str_starts_with($raw, $moment->format('Y-m-d')) ? $moment : null;
    }
}
