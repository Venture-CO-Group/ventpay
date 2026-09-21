<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Support\Facades\Config;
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
        if (! in_array($name, self::ranked(), true)) {
            // A screen asking for a role that does not exist would otherwise
            // be unreachable for everybody, which looks like a permission
            // problem and is a typo.
            throw new InvalidArgumentException(
                "'{$name}' is not a ventPay role; the configured ones are: ".implode(', ', self::ranked())
            );
        }

        return new self($name);
    }

    /**
     * Does this identity carry at least this much authority?
     */
    public function satisfiedBy(SsoIdentity $identity): bool
    {
        $ranked = self::ranked();
        $needed = array_search($this->name, $ranked, true);

        foreach ($identity->roles as $role) {
            $held = array_search($role, $ranked, true);

            // A LOWER INDEX IS MORE AUTHORITY. Not a set membership test: an
            // `owner` who is not also listed as `readonly` still reads every
            // screen, and nobody should have to enumerate that.
            if ($held !== false && $held <= $needed) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function ranked(): array
    {
        /** @var list<string> $roles */
        $roles = Config::get('ventpay.identity.roles', []);

        return $roles;
    }
}
