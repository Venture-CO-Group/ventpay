<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberReason;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\OrganizationMember;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The ventPay operator team (ventSSO service member API, HUMAN-QUEUE #126): who
 * is in the operator organization, read from ventSSO on every view — nothing is
 * copied here, and no local user exists for any of them.
 *
 * Not the tenant members mirror (`MembersController`): that one lists who has
 * signed in to a TENANT; this one is the people who run ventPay.
 *
 * Without the member API wired, the page still renders and says so; with
 * ventSSO down it renders empty and says THAT — neither is a 500.
 */
final class TeamController
{
    public function __invoke(MembershipAdmin $team): Response
    {
        $unavailable = false;
        $members = [];

        try {
            $members = $team->members();
        } catch (MembershipAdminUnavailable) {
            $unavailable = true;
        }

        return Inertia::render('Team', [
            'configured' => $team->isConfigured(),
            // What the last write did, for one view: the screen has the words.
            'written' => session('teamWritten'),
            // After a deactivation or a demotion: the person's current ventPay admin session lasts up to this long.
            'notice' => session('teamNotice'),
            'sessionHours' => (int) config('ventpay.identity.oidc.max_session_hours'),
            'unavailable' => $unavailable,
            'roles' => array_map(fn (MemberRole $r): string => $r->value, MemberRole::cases()),
            'reasons' => array_map(fn (MemberReason $r): array => ['code' => $r->value], MemberReason::cases()),
            'members' => array_map(fn (OrganizationMember $m): array => [
                // ventSSO's numeric user id: the handle the write routes need. Not the OIDC subject of a session.
                'id' => $m->userId,
                'name' => $m->name,
                'email' => $m->email,
                'role' => $m->role,
                'status' => $m->status,
                // Owners are people's: ventSSO refuses every service write on them.
                'canManage' => ! $m->isOwner(),
            ], $members),
        ]);
    }
}
