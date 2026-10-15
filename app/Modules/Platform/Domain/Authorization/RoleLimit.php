<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Authorization;

/**
 * What one role may move in a single admin action, and in a day (ADR 0005).
 *
 * Whole minor units of HUF — the reference currency every amount is
 * converted to before it is compared. Never a float: HUF has no minor part,
 * so these are forints.
 */
final readonly class RoleLimit
{
    public const CURRENCY = 'HUF';

    public function __construct(
        public string $role,
        public int $perTransactionMinor,
        public int $dailyMinor,
        /** False when no row exists: the limit is then 0 — "may not", never "unlimited". */
        public bool $configured = true,
    ) {}

    /** A role with no row: nothing is allowed. */
    public static function none(string $role): self
    {
        return new self($role, 0, 0, false);
    }
}
