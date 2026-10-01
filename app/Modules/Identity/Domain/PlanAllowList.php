<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Whether a plan key is one a service client may sell or read (ADR 0003 §2
 * step 3).
 *
 * `null` is "every published plan" — the default, and the backward-compatible
 * reading for every client registered before this existed. A non-null list is
 * closed: a plan key not on it is refused to a WRITE and filtered out of a
 * READ, decided per endpoint by the caller of this class.
 */
final class PlanAllowList
{
    /**
     * @param  list<string>|null  $allowList
     */
    public static function allows(?array $allowList, string $planKey): bool
    {
        return $allowList === null || in_array($planKey, $allowList, true);
    }
}
