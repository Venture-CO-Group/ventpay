<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\DunningOverrideRequest;
use App\Modules\Admin\Http\Requests\DunningRescheduleRequest;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Domain\DunningAttemptInFlight;
use App\Modules\Dunning\Domain\DunningNotOverridable;
use App\Modules\Dunning\Domain\DunningProcessNotFound;
use App\Modules\Dunning\Domain\DunningTooSoon;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Closure;
use Illuminate\Http\RedirectResponse;

/**
 * The dunning override (specifikáció 20.1, 7): the admin's first write with
 * money behind it. `finance`, a reason, an audit line, an Idempotency-Key —
 * the owner's decision of 2026-09-24.
 *
 * Neither action charges. A reschedule moves the next attempt and leaves the
 * charge to the scheduled run and its claim, with every guard that carries;
 * a stop ends the chase with our reason.
 *
 * A refusal comes back to the form, in its own error bag, as a code the
 * screen translates — not as a raw error page. It carries errors, so the
 * idempotency middleware gives the key back.
 */
final class DunningOverrideController
{
    public function __construct(
        private readonly DunningProcesses $processes,
        private readonly CurrentActor $actors,
    ) {}

    public function reschedule(string $process, DunningRescheduleRequest $request): RedirectResponse
    {
        $asked = $request->moment();
        $set = null;

        $response = $this->asTheAdministrator($request, $process, 'reschedule', function () use ($process, $request, $asked, &$set): void {
            $set = $this->processes->reschedule($process, $asked, $request->reason());
        });

        // What was ACTUALLY set, for the screen to say — the weekend rule may
        // have moved it, and "now" on a Saturday is Monday morning.
        return $set === null ? $response : $response->with('overridden', [
            'action' => 'reschedule',
            'at' => $set->toIso8601String(),
            'moved' => ! $set->equalTo($asked),
        ]);
    }

    public function stop(string $process, DunningOverrideRequest $request): RedirectResponse
    {
        return $this->asTheAdministrator($request, $process, 'stop', function () use ($process, $request): void {
            $this->processes->stopByAdmin($process, $request->reason());
        });
    }

    private function asTheAdministrator(DunningOverrideRequest $request, string $process, string $bag, Closure $write): RedirectResponse
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $back = redirect("/admin/dunning/{$process}");

        // The audit's actor is the person, by the pseudonymous ventSSO
        // subject — never the e-mail address.
        $this->actors->bind(AuditActor::member($identity->subject), $identity->roles);

        try {
            $write();
        } catch (DunningProcessNotFound) {
            abort(404);
        } catch (DunningAttemptInFlight) {
            return $back->withErrors(['override' => 'in_flight'], $bag);
        } catch (DunningNotOverridable) {
            return $back->withErrors(['override' => 'not_overridable'], $bag);
        } catch (DunningTooSoon) {
            return $back->withErrors(['override' => 'too_soon'], $bag);
        } finally {
            $this->actors->forget();
        }

        return $bag === 'stop' ? $back->with('overridden', ['action' => 'stop', 'at' => null, 'moved' => false]) : $back;
    }
}
