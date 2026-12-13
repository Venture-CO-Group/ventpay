<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberInvitation;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\OrganizationMember;
use Illuminate\Support\Facades\Log;

/**
 * The membership driver of a deployment that is not wired to the ventSSO
 * member API (no organization, client or secret in the environment): the whole
 * system still boots and every test runs with zero credentials.
 *
 * It reads as an empty team and refuses every write — after logging the intent
 * (action, role, reason code; never an address), so an operator can see what
 * was asked.
 *
 * TODO ventSSO: set VENTSSO_MEMBERS_ORGANIZATION_ID, VENTSSO_MEMBERS_CLIENT_ID and
 * VENTSSO_MEMBERS_CLIENT_SECRET once the M2M client holds `members:read` and
 * `members:write` and an organization grant (HUMAN-QUEUE #126).
 */
final class NullMembershipAdmin implements MembershipAdmin
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function members(): array
    {
        return [];
    }

    public function invite(#[\SensitiveParameter] string $email, MemberRole $role, MemberChange $change): MemberInvitation
    {
        throw $this->refuse('invite', $change, $role);
    }

    public function changeRole(string $userId, MemberRole $role, MemberChange $change): OrganizationMember
    {
        throw $this->refuse('change_role', $change, $role);
    }

    public function deactivate(string $userId, MemberChange $change): OrganizationMember
    {
        throw $this->refuse('deactivate', $change);
    }

    public function reactivate(string $userId, MemberChange $change): OrganizationMember
    {
        throw $this->refuse('reactivate', $change);
    }

    private function refuse(string $action, MemberChange $change, ?MemberRole $role = null): MembershipAdminUnavailable
    {
        Log::info('ventSSO membership is not connected; the write was not sent. TODO ventSSO: wire the member API (HUMAN-QUEUE #126).', [
            'action' => $action,
            'role' => $role?->value,
            'reason_code' => $change->reason->value,
        ]);

        return MembershipAdminUnavailable::because('ventPay is not connected to it (VENTSSO_MEMBERS_* is not set)');
    }
}
