<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * The last `owner` is never removed or demoted (ADR 0006, 5).
 *
 * The count comes from the LIVE ventSSO answer, never from the
 * `workspace_members` mirror, which goes stale — a deactivated person can
 * still look like an owner there. Roles are platform-wide, so this is a
 * platform-wide rule.
 *
 * FAIL-CLOSED: an empty list of live owners means the caller does not know who
 * the owners are, and that refuses too.
 */
final class LastOwnerGuard
{
    /**
     * @param  list<string>  $liveOwnerSubjects  the subjects ventSSO says are owners right now
     * @param  list<string>  $rolesAfter  the roles the target would hold after the change ([] = removed)
     *
     * @throws LastOwnerProtected
     */
    public function assertDemotable(array $liveOwnerSubjects, string $target, array $rolesAfter): void
    {
        if ($liveOwnerSubjects === []) {
            throw new LastOwnerProtected('The live list of owners is unknown or empty; no change to an owner is allowed.');
        }

        if (! in_array($target, $liveOwnerSubjects, true) || in_array('owner', $rolesAfter, true)) {
            return;
        }

        $others = array_filter($liveOwnerSubjects, fn (string $subject): bool => $subject !== $target);

        if ($others === []) {
            throw new LastOwnerProtected('This is the last owner; it cannot be removed or demoted.');
        }
    }
}
