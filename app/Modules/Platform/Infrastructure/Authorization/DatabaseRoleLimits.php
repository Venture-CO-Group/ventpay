<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Authorization;

use App\Modules\Platform\Domain\Authorization\RoleLimit;
use App\Modules\Platform\Domain\Authorization\RoleRank;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class DatabaseRoleLimits implements RoleLimits
{
    /** The day is the Budapest day (ADR 0005). */
    private const ZONE = 'Europe/Budapest';

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function effective(array $roles): ?RoleLimit
    {
        if (RoleRank::satisfies($roles, 'owner')) {
            return null;
        }

        // The highest-ranked limited role the person holds. A role outside the
        // configured list is ignored, as everywhere (`AdminRole`).
        foreach ($this->limitedRoles() as $role) {
            if (in_array($role, $roles, true)) {
                return $this->stored()[$role] ?? RoleLimit::none($role);
            }
        }

        return RoleLimit::none($roles[0] ?? 'none');
    }

    public function all(): array
    {
        $stored = $this->stored();

        return array_map(fn (string $role): RoleLimit => $stored[$role] ?? RoleLimit::none($role), $this->limitedRoles());
    }

    public function set(string $role, int $perTransactionMinor, int $dailyMinor): void
    {
        $this->authorization->require('owner', 'role_limit.set');

        if (! in_array($role, $this->limitedRoles(), true)) {
            throw new InvalidArgumentException("'{$role}' has no limit to set: the owner has none, and nothing else is a ventPay role.");
        }

        if ($perTransactionMinor < 0 || $dailyMinor < $perTransactionMinor) {
            throw new InvalidArgumentException('Limits are whole, non-negative, and the daily one is at least the per-transaction one.');
        }

        $this->database->connection()->transaction(function () use ($role, $perTransactionMinor, $dailyMinor): void {
            $before = $this->stored()[$role] ?? RoleLimit::none($role);
            $actor = $this->actors->actor();
            $now = Date::now();

            $this->table('role_limits')->upsert([[
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'role' => $role,
                'per_transaction_limit_minor' => $perTransactionMinor,
                'daily_limit_minor' => $dailyMinor,
                'currency' => RoleLimit::CURRENCY,
                'updated_by_sub' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['tenant_id', 'role'], ['per_transaction_limit_minor', 'daily_limit_minor', 'updated_by_sub', 'updated_at']);

            $this->audit->recordChange(
                'role_limit.changed',
                'role_limit',
                $role,
                $actor,
                ['per_transaction_limit_minor' => $before->perTransactionMinor, 'daily_limit_minor' => $before->dailyMinor],
                ['per_transaction_limit_minor' => $perTransactionMinor, 'daily_limit_minor' => $dailyMinor],
            );
        });
    }

    public function usedToday(string $subject): int
    {
        return (int) $this->usage($subject)->value('used_minor');
    }

    public function day(): string
    {
        return $this->today();
    }

    public function reserve(string $subject, int $amountMinor, int $dailyLimitMinor, ?string $day = null): bool
    {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('A reservation is for a positive amount.');
        }

        return $this->database->connection()->transaction(function () use ($subject, $amountMinor, $dailyLimitMinor, $day): bool {
            $now = Date::now();
            $day ??= $this->today();

            // The row first, so there is something to lock; the lock is what
            // serialises two parallel reservations of the same person.
            $this->table('role_limit_usages')->insertOrIgnore([
                'tenant_id' => $this->tenants->id(),
                'livemode' => $this->tenants->mode()->isLive(),
                'sso_sub' => $subject,
                'day' => $day,
                'used_minor' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $used = (int) $this->usage($subject, $day)->lockForUpdate()->value('used_minor');

            if ($used + $amountMinor > $dailyLimitMinor) {
                return false;
            }

            $this->usage($subject, $day)->update(['used_minor' => $used + $amountMinor, 'updated_at' => $now]);

            return true;
        });
    }

    public function release(string $subject, int $amountMinor, ?string $day = null): void
    {
        $this->database->connection()->transaction(function () use ($subject, $amountMinor, $day): void {
            $used = (int) $this->usage($subject, $day)->lockForUpdate()->value('used_minor');

            $this->usage($subject, $day)->update(['used_minor' => max(0, $used - $amountMinor), 'updated_at' => Date::now()]);
        });
    }

    /**
     * @return array<string, RoleLimit>
     */
    private function stored(): array
    {
        $stored = [];

        foreach ($this->table('role_limits')->get(['role', 'per_transaction_limit_minor', 'daily_limit_minor']) as $row) {
            $stored[(string) $row->role] = new RoleLimit((string) $row->role, (int) $row->per_transaction_limit_minor, (int) $row->daily_limit_minor);
        }

        return $stored;
    }

    /**
     * Every ranked role but the owner, highest rank first.
     *
     * @return list<string>
     */
    private function limitedRoles(): array
    {
        return array_values(array_filter(RoleRank::ranked(), fn (string $role): bool => $role !== 'owner'));
    }

    private function today(): string
    {
        return Date::now()->setTimezone(self::ZONE)->toDateString();
    }

    private function usage(string $subject, ?string $day = null): Builder
    {
        return $this->table('role_limit_usages')
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->isLive())
            ->where('sso_sub', $subject)
            ->where('day', $day ?? $this->today());
    }

    private function table(string $name): Builder
    {
        return $this->database->connection()->table($name);
    }
}
