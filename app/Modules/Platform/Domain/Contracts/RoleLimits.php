<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Authorization\RoleLimit;

/**
 * Per-role money limits for the admin's HUMAN actions (ADR 0005, owner
 * decision D14: never for `/v1` machine calls — nothing outside the Admin
 * module asks this, and a contract test holds that).
 *
 * Tenant-scoped through the bound context, as every table here.
 */
interface RoleLimits
{
    /**
     * The limit that applies to somebody holding these roles — the row of the
     * HIGHEST-ranked limited role they hold.
     *
     * NULL means no amount limit: the `owner`. Anything else gets a limit, and
     * a role without a row, an unknown role or no role at all gets 0 — the
     * answer to "which limit?" is never "none" by omission.
     *
     * @param  list<string>  $roles
     */
    public function effective(array $roles): ?RoleLimit;

    /**
     * Every limited role, in rank order, with its row or the zero default.
     *
     * @return list<RoleLimit>
     */
    public function all(): array;

    /**
     * Owner only; audited with the old and the new figures.
     *
     * @throws NotAllowed when the caller is not an owner
     * @throws \InvalidArgumentException for the owner's own role, an unknown role or inconsistent amounts
     */
    public function set(string $role, int $perTransactionMinor, int $dailyMinor): void;

    /** Reserved today by this person (Europe/Budapest day), HUF minor units. */
    public function usedToday(string $subject): int;

    /** The Europe/Budapest day the counters run on, as `Y-m-d`. */
    public function day(): string;

    /**
     * Adds to a day's count if it still fits under `$dailyLimitMinor` — the
     * row is locked for the check, so two parallel calls cannot both pass.
     * A reservation is conservative: it stays even if the provider later
     * refuses the money movement, unless the caller releases it for a refusal
     * that happened before any money could move.
     *
     * `$day` defaults to today. A caller that may release later takes `day()`
     * once and passes it to both calls: midnight can pass between them, and a
     * release that reads the clock again would credit a day that was never
     * charged.
     */
    public function reserve(string $subject, int $amountMinor, int $dailyLimitMinor, ?string $day = null): bool;

    /** Gives a reservation back, on the day it was made (`$day` defaults to today). */
    public function release(string $subject, int $amountMinor, ?string $day = null): void;
}
