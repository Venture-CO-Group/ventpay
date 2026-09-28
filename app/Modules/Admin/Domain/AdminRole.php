<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Authorization\RoleRank;
use InvalidArgumentException;

/**
 * Which role a screen needs, and whether this person has it.
 *
 * ORDERED BY DECREASING AUTHORITY, which `config('ventpay.identity.roles')`
 * already says of itself: `owner`, `admin`, `finance`, `support`, `readonly`.
 * So "needs readonly" is satisfied by every role, and "needs owner" by one —
 * a hierarchy rather than a set, because the alternative is every screen
 * listing four roles and one of the lists being wrong.
 *
 * PER SCREEN, by the owner's decision of 2026-09-21. The alternative offered
 * was a single check at the door, and this is the one that does not have to
 * be tightened later: the connectors screen exchanges secrets and the live
 * switches decide whether real money moves, and a screen that inherits its
 * permission from the front door inherits the loosest one anybody ever
 * needed.
 *
 * A ROLE OUTSIDE THE LIST IS IGNORED, exactly as the configuration says. A
 * ventSSO deployment that starts issuing `billing-admin` does not silently
 * gain access here; somebody has to add it to the list, which is the point.
 */
final readonly class AdminRole
{
    private function __construct(public string $name) {}

    public static function named(string $name): self
    {
        if (! RoleRank::isRole($name)) {
            // A typo in a route is a deploy-time bug, not a 403 for everyone.
            throw new InvalidArgumentException(
                "'{$name}' is not a ventPay role; the configured ones are: ".implode(', ', RoleRank::ranked())
            );
        }

        return new self($name);
    }

    /**
     * The same rule the contracts are guarded by (`RoleRank`), so a screen
     * and the operation behind it cannot disagree about the same person.
     */
    public function satisfiedBy(SsoIdentity $identity): bool
    {
        return RoleRank::satisfies($identity->roles, $this->name);
    }
}
