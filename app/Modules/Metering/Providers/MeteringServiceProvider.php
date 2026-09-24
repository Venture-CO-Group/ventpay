<?php

declare(strict_types=1);

namespace App\Modules\Metering\Providers;

use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Infrastructure\DatabaseTokenBrowse;
use App\Modules\Metering\Infrastructure\DatabaseTokenWallets;
use App\Modules\Metering\Infrastructure\DatabaseUsageRecords;
use App\Providers\ModuleServiceProvider;

/**
 * Metering module — Usage recording, meters, aggregation and token consumption.
 */
final class MeteringServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            TokenBrowse::class => DatabaseTokenBrowse::class,
            TokenWallets::class => DatabaseTokenWallets::class,
            UsageRecords::class => DatabaseUsageRecords::class,
        ];
    }
}
