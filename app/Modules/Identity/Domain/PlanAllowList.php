<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Whether a plan is one a service client may sell or read (ADR 0003 §2
 * step 3).
 *
 * `null` is "every published plan" — the default, and the backward-compatible
 * reading for every client registered before this existed. A non-null list is
 * closed: a plan not on it is refused to a WRITE and filtered out of a READ,
 * decided per endpoint by the caller of this class.
 *
 * The list holds plan IDS (uuid), never plan KEYS (B1, wizard packet 1
 * review). A plan's key (`Catalog\Domain\PlanRef::$key`, e.g. `pro`) is
 * unique only per PRODUCT — `unique(tenant_id, product_id, key)` — so
 * `['pro']` would open every product's own `pro` plan, not one. The id is
 * the plan itself, and is unique on its own.
 */
final class PlanAllowList
{
    /**
     * @param  list<string>|null  $allowList  plan ids, never plan keys
     */
    public static function allows(?array $allowList, string $planId): bool
    {
        return $allowList === null || in_array($planId, $allowList, true);
    }
}
