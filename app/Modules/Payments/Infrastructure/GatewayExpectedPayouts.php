<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ExpectedPayouts;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Domain\Gateway\ExpectedPayout;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Asks the payment's own gateway when it will be paid out (M7.12) — the live
 * reader of the `payout_reporting` capability.
 *
 * The answer comes from the provider's API, never from a webhook payload and
 * never from a delay of ours. It is cached briefly (the schedule and a
 * transaction's availability change rarely, and an admin page must not wait
 * on the provider at every open); what could not be answered is remembered
 * for a minute only, so an outage neither hammers the provider nor hides the
 * field for long.
 */
final readonly class GatewayExpectedPayouts implements ExpectedPayouts
{
    /** How long "could not tell" is remembered. */
    private const UNANSWERED_SECONDS = 60;

    public function __construct(
        private GatewayProviders $providers,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private Repository $cache,
    ) {}

    public function forPayment(PaymentRef $payment): ?ExpectedPayout
    {
        if ($payment->state !== PaymentState::Succeeded || $payment->gatewayReference === null) {
            return null;
        }

        $key = 'expected-payout:'.$this->tenants->id().':'.$this->tenants->mode()->value.':'.$payment->id;
        $cached = $this->cache->get($key);

        if ($cached === 'none') {
            return null;
        }

        if (is_string($cached)) {
            return new ExpectedPayout(Carbon::parse($cached, 'UTC'));
        }

        $found = $this->ask($payment->gatewayReference);

        $found === null
            ? $this->cache->put($key, 'none', self::UNANSWERED_SECONDS)
            : $this->cache->put($key, $found->on->toDateString(), max(1, (int) Config::get('ventpay.payments.expected_payout_cache_seconds', 3600)));

        return $found;
    }

    /**
     * The capability gate and the call, on one gateway. Public so the gate
     * itself is measurable without a provider behind it.
     */
    public function through(PaymentGateway $gateway, string $reference): ?ExpectedPayout
    {
        if (! $gateway->capabilities()->supports('payout_reporting')) {
            return null;
        }

        if (! $gateway instanceof PayoutReporting) {
            // Declared and not implemented: a lying declaration. Hidden, and
            // said loudly, because nobody else will notice a field that
            // never appears.
            Log::error('A gateway declares payout_reporting but does not implement it; no expected payout shown.', [
                'gateway' => GatewayFactory::nameOf($gateway),
            ]);

            return null;
        }

        return $gateway->expectedPayout($reference);
    }

    private function ask(string $reference): ?ExpectedPayout
    {
        try {
            // The provider that OWNS the reference, not the tenant's active one.
            $gateway = $this->gateways->make($this->providers->ofReference($reference));

            return $this->through($gateway, $reference);
        } catch (RuntimeException) {
            // No adapter, no account on record, the live switch: the field is
            // hidden, the page still renders.
            return null;
        }
    }
}
