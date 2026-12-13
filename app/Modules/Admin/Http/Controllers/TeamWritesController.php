<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Admin\Http\Requests\ChangeTeamMemberRoleRequest;
use App\Modules\Admin\Http\Requests\InviteTeamMemberRequest;
use App\Modules\Admin\Http\Requests\TeamMemberReasonRequest;
use App\Modules\Admin\Http\Requests\TeamWriteRequest;
use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\MembershipRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * The operator team's writes: invite, change role, deactivate, reactivate —
 * all through `MembershipAdmin`, i.e. through ventSSO. `admin` and `owner`
 * (the route group); an Idempotency-Key (the route); the audit line is
 * written by the contract's decorator once ventSSO accepted the change.
 *
 * A refusal answers in the shape the caller asked for: an RFC 7807 problem
 * for a JSON caller, a code in the `team` error bag for the page — a code the
 * screen translates, never ventSSO's words.
 */
final class TeamWritesController
{
    public function invite(InviteTeamMemberRequest $request, MembershipAdmin $team): RedirectResponse|JsonResponse
    {
        return $this->attempt($request, 'invited', fn () => $team->invite($request->email(), $request->role(), $request->change()));
    }

    public function changeRole(string $user, ChangeTeamMemberRoleRequest $request, MembershipAdmin $team): RedirectResponse|JsonResponse
    {
        // A demotion leaves the person's current admin session standing (see `attempt`).
        return $this->attempt($request, 'role_changed', fn () => $team->changeRole($user, $request->role(), $request->change()), $request->role() === MemberRole::Member);
    }

    public function deactivate(string $user, TeamMemberReasonRequest $request, MembershipAdmin $team): RedirectResponse|JsonResponse
    {
        return $this->attempt($request, 'deactivated', fn () => $team->deactivate($user, $request->change()), true);
    }

    public function reactivate(string $user, TeamMemberReasonRequest $request, MembershipAdmin $team): RedirectResponse|JsonResponse
    {
        return $this->attempt($request, 'reactivated', fn () => $team->reactivate($user, $request->change()));
    }

    /**
     * @param  bool  $sessionLingers  the change takes access away — and ventPay's admin sessions live in the session
     *                                store by session id, not by ventSSO subject, so none can be found and ended:
     *                                the person's CURRENT session lasts up to `max_session_hours`. The screen says so
     *                                (BACKLOG: revoking it).
     */
    private function attempt(TeamWriteRequest $request, string $done, callable $write, bool $sessionLingers = false): RedirectResponse|JsonResponse
    {
        try {
            $write();
        } catch (MembershipRefused $e) {
            return $this->refused($request, $e);
        } catch (MembershipAdminUnavailable) {
            return $this->unavailable($request);
        }

        if ($request->expectsJson()) {
            return new JsonResponse(['status' => $done, 'session_lingers' => $sessionLingers]);
        }

        $back = redirect('/admin/team')->with('teamWritten', $done);

        return $sessionLingers ? $back->with('teamNotice', 'session_lingers') : $back;
    }

    private function refused(TeamWriteRequest $request, MembershipRefused $e): RedirectResponse|JsonResponse
    {
        if (! $request->expectsJson()) {
            return redirect('/admin/team')->withErrors(['team' => $e->refusal->value], 'team');
        }

        return Problem::response(
            $e->refusal->status(),
            $e->refusal->problemType(),
            __('problems.membership.'.$e->refusal->value.'.title'),
            __('problems.membership.'.$e->refusal->value.'.detail'),
            headers: $e->retryAfter === null ? [] : ['Retry-After' => (string) $e->retryAfter],
        );
    }

    private function unavailable(TeamWriteRequest $request): RedirectResponse|JsonResponse
    {
        if (! $request->expectsJson()) {
            return redirect('/admin/team')->withErrors(['team' => 'unavailable'], 'team');
        }

        return Problem::response(503, 'membership-unavailable', __('problems.membership.unavailable.title'), __('problems.membership.unavailable.detail'));
    }
}
