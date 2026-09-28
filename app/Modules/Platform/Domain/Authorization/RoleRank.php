<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Authorization;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The ventPay roles, highest first (`ventpay.identity.roles`), and the one
 * rule for whether a set of held roles satisfies a needed one — used by the
 * admin screens (`AdminRole`) and behind the contracts (`Authorization`), so
 * the two cannot disagree about the same person.
 *
 * A LOWER INDEX IS MORE AUTHORITY: an `owner` not also listed as `readonly`
 * still has every lower role.
 */
final class RoleRank
{
    /**
     * @param  list<string>  $held
     */
    public static function satisfies(array $held, string $needed): bool
    {
        $ranked = self::ranked();
        $neededRank = array_search($needed, $ranked, true);

        if ($neededRank === false) {
            throw new InvalidArgumentException("'{$needed}' is not a ventPay role; the configured ones are: ".implode(', ', $ranked));
        }

        foreach ($held as $role) {
            $rank = array_search($role, $ranked, true);

            if ($rank !== false && $rank <= $neededRank) {
                return true;
            }
        }

        return false;
    }

    public static function isRole(string $name): bool
    {
        return in_array($name, self::ranked(), true);
    }

    /**
     * @return list<string>
     */
    public static function ranked(): array
    {
        /** @var list<string> $roles */
        $roles = Config::get('ventpay.identity.roles', []);

        return $roles;
    }
}
