<?php

declare(strict_types=1);

namespace App\Support\Eloquent;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Scopes a model to the bound tenant, and fills tenant_id on write from the
 * context rather than from the caller.
 *
 * Row level security is the real boundary; this trait is the second lock, and
 * the one that turns a missing tenant into a loud error instead of an empty
 * result.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder): void {
            $context = app(TenantContext::class);

            if (! $context->has()) {
                throw TenantContextMissing::forQuery(static::class);
            }

            $builder->where($builder->getModel()->qualifyColumn('tenant_id'), $context->id());
        });

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);

            if (! $context->has()) {
                throw TenantContextMissing::forWrite(static::class);
            }

            // The caller does not get to choose the tenant.
            $model->setAttribute('tenant_id', $context->id());
        });
    }
}
