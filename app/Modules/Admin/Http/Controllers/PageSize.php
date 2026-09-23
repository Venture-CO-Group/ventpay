<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

/**
 * A page size from a query string: an integer, or the default.
 *
 * `is_numeric` was the first version, and it admits `1e999` — which casts to
 * 0 and was floored to a one-row page, a typo that quietly turned a list into
 * a trickle. Every admin list reads its `limit` through here; the contracts
 * clamp whatever arrives.
 */
final class PageSize
{
    public const DEFAULT = 25;

    public static function from(mixed $wanted): int
    {
        $limit = is_string($wanted) ? filter_var($wanted, FILTER_VALIDATE_INT) : false;

        return $limit === false ? self::DEFAULT : $limit;
    }
}
