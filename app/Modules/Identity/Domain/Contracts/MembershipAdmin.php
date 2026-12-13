<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\MemberChange;
use App\Modules\Identity\Domain\MemberInvitation;
use App\Modules\Identity\Domain\MemberRole;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\MembershipRefused;
use App\Modules\Identity\Domain\OrganizationMember;

/**
 * The members of the ventPay operator organization — written in ventSSO, not
 * here (ADR 0006): ventPay initiates, ventSSO materialises. ventPay creates no
 * local user and keeps no copy: the list is read from ventSSO.
 *
 * Every write names the person behind it (`MemberChange::actorSubject`) and a
 * closed reason. The last-owner rule lives in ventSSO and is stronger than any
 * check here: a service key can neither make nor touch an owner
 * (`MembershipRefusal::OwnerProtected`).
 *
 * @throws MembershipAdminUnavailable on every method when the member API is not wired or not reachable
 */
interface MembershipAdmin
{
    /** False for the null driver: the screen says "not connected" instead of failing. */
    public function isConfigured(): bool;

    /**
     * @return list<OrganizationMember>
     */
    public function members(): array;

    /** @throws MembershipRefused */
    public function invite(#[\SensitiveParameter] string $email, MemberRole $role, MemberChange $change): MemberInvitation;

    /** @throws MembershipRefused */
    public function changeRole(string $userId, MemberRole $role, MemberChange $change): OrganizationMember;

    /** @throws MembershipRefused */
    public function deactivate(string $userId, MemberChange $change): OrganizationMember;

    /** @throws MembershipRefused */
    public function reactivate(string $userId, MemberChange $change): OrganizationMember;
}
