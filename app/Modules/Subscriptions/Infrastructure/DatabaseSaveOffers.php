<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferView;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Save offers on PostgreSQL (ADR 0009). The coupon and the plan are asked of
 * the catalogue, under row level security: another tenant's id is not there.
 */
final readonly class DatabaseSaveOffers implements SaveOffers
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Coupons $coupons,
        private Catalogue $catalogue,
    ) {}

    public function all(): array
    {
        return $this->table()->orderByDesc('created_at')->orderBy('id')->get()
            ->map(fn (object $row): SaveOfferView => $this->view($row))
            ->all();
    }

    public function create(string $couponId, ?string $planId): SaveOfferView
    {
        if (! Str::isUuid($couponId) || ($planId !== null && ! Str::isUuid($planId))) {
            throw new InvalidArgumentException('A save offer names a coupon and, optionally, a plan by id.');
        }

        $id = (string) Str::uuid();
        $now = Carbon::now();

        try {
            $this->database->connection()->transaction(function () use ($id, $couponId, $planId, $now): void {
                // The coupon must be this tenant's (row level security hides
                // any other), and so must the plan.
                // A foreign key alone would not do: it is checked past row
                // level security.
                if ($this->coupons->codeOf($couponId) === null) {
                    throw new InvalidArgumentException('No such coupon.');
                }

                if ($planId !== null) {
                    $this->catalogue->plan($planId);
                }

                // At most one active per plan: the new one replaces it.
                $replaced = $this->table()->where('active', true)
                    ->where(fn (Builder $q) => $planId === null ? $q->whereNull('plan_id') : $q->where('plan_id', $planId))
                    ->pluck('id')->all();

                foreach ($replaced as $old) {
                    $this->deactivateRow((string) $old, $now);
                }

                $this->table()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'coupon_id' => $couponId,
                    'plan_id' => $planId,
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'save_offer.created',
                    resourceType: 'save_offer',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: ['coupon_id' => $couponId, 'plan_id' => $planId],
                );
            });
        } catch (QueryException $invalid) {
            throw new InvalidArgumentException('The save offer could not be stored.', previous: $invalid);
        }

        return $this->view($this->table()->where('id', $id)->first() ?? throw new InvalidArgumentException('No such save offer.'));
    }

    public function deactivate(string $saveOfferId): void
    {
        if (! Str::isUuid($saveOfferId) || ! $this->table()->where('id', $saveOfferId)->where('active', true)->exists()) {
            return;
        }

        $this->deactivateRow($saveOfferId, Carbon::now());
    }

    private function deactivateRow(string $id, Carbon $now): void
    {
        $this->table()->where('id', $id)->update(['active' => false, 'updated_at' => $now]);

        $this->audit->record(
            action: 'save_offer.deactivated',
            resourceType: 'save_offer',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['active' => false],
        );
    }

    private function view(object $row): SaveOfferView
    {
        return new SaveOfferView(
            id: (string) $row->id,
            couponId: (string) $row->coupon_id,
            planId: $row->plan_id === null ? null : (string) $row->plan_id,
            active: (bool) $row->active,
            createdAt: Carbon::parse((string) $row->created_at)->toDateTimeImmutable(),
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('save_offers');
    }
}
