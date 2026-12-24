<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Providers;

use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\CancellationStatistics;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Infrastructure\DatabaseCancellationFlow;
use App\Modules\Subscriptions\Infrastructure\DatabaseCancellationStatistics;
use App\Modules\Subscriptions\Infrastructure\DatabaseSaveOffers;
use App\Modules\Subscriptions\Infrastructure\DatabaseSubscriptionBrowse;
use App\Modules\Subscriptions\Infrastructure\DatabaseSubscriptions;
use App\Modules\Subscriptions\Infrastructure\Query\DatabaseSubscriptionReportQuery;
use App\Providers\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Subscriptions module — Subscription state machine, phases, scheduled changes and proration.
 */
final class SubscriptionsServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            CancellationFlow::class => DatabaseCancellationFlow::class,
            CancellationStatistics::class => DatabaseCancellationStatistics::class,
            SaveOffers::class => DatabaseSaveOffers::class,
            SubscriptionBrowse::class => DatabaseSubscriptionBrowse::class,
            SubscriptionReportQuery::class => DatabaseSubscriptionReportQuery::class,
            Subscriptions::class => DatabaseSubscriptions::class,
        ];
    }

    public function boot(): void
    {
        parent::boot();

        // The hosted cancellation page (ADR 0007): per token and per address,
        // both keyed by an HMAC — never the raw address (12th prohibition).
        RateLimiter::for('ventpay-cancel-page', function (Request $request): array {
            $secret = hash_hmac('sha256', 'cancel-page-throttle', (string) Config::get('app.key'));
            $perMinute = (int) Config::get('ventpay.cancellation.rate_limit_per_minute', 30);
            $token = $request->route('token');

            return array_values(array_filter([
                is_string($token) ? Limit::perMinute($perMinute)->by('cancel-page:'.hash_hmac('sha256', $token, $secret)) : null,
                Limit::perMinute($perMinute * 2)->by('cancel-page-address:'.hash_hmac('sha256', (string) $request->ip(), $secret)),
            ]));
        });
    }
}
