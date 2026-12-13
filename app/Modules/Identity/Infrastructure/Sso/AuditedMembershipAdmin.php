<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberInvitation;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\OrganizationMember;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;

/**
 * Every membership write goes into ventPay's audit trail — whichever driver
 * sent it — AFTER ventSSO accepted it: a refused change wrote nothing and
 * leaves nothing. The line names the person (the ventSSO subject), the
 * target (ventSSO's user or invitation id), the role and the reason CODE.
 * Never an address and never free text: the trail is append-only for years.
 *
 * ventSSO keeps its own hash-chained audit of the same call, with the key as
 * actor and `on_behalf_of` naming this person; the two together are the record.
 */
final class AuditedMembershipAdmin implements MembershipAdmin
{
    private const RESOURCE = 'operator_member';

    public function __construct(private readonly MembershipAdmin $inner, private readonly AuditLog $audit) {}

    public function isConfigured(): bool
    {
        return $this->inner->isConfigured();
    }

    public function members(): array
    {
        return $this->inner->members();
    }

    public function invite(#[\SensitiveParameter] string $email, MemberRole $role, MemberChange $change): MemberInvitation
    {
        $invitation = $this->inner->invite($email, $role, $change);

        $this->record('invited', $invitation->id, $change, ['role' => $role->value]);

        return $invitation;
    }

    public function changeRole(string $userId, MemberRole $role, MemberChange $change): OrganizationMember
    {
        $member = $this->inner->changeRole($userId, $role, $change);

        $this->record('role_changed', $member->userId, $change, ['role' => $role->value]);

        return $member;
    }

    public function deactivate(string $userId, MemberChange $change): OrganizationMember
    {
        $member = $this->inner->deactivate($userId, $change);

        $this->record('deactivated', $member->userId, $change);

        return $member;
    }

    public function reactivate(string $userId, MemberChange $change): OrganizationMember
    {
        $member = $this->inner->reactivate($userId, $change);

        $this->record('reactivated', $member->userId, $change);

        return $member;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function record(string $what, string $target, MemberChange $change, array $changes = []): void
    {
        $this->audit->record(
            'operator_member.'.$what,
            self::RESOURCE,
            $target,
            AuditActor::member($change->actorSubject),
            [...$changes, 'reason_code' => $change->reason->value],
        );
    }
}
