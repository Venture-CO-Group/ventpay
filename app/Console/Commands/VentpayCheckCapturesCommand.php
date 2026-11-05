<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Payments\Domain\Contracts\CaptureReadback;
use App\Modules\Payments\Domain\Gateway\CaptureReading;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The capture watchdog (owner decision, Tamás 2026-11-05, option A — it
 * replaces HUMAN-QUEUE #142's monthly manual check).
 *
 * A gateway that takes a merchant-initiated renewal as paid on the issuer's
 * approval (`CaptureReadback`) leaves the capture to the merchant's nightly
 * settlement; an approval never captured lapses in about ten days, unseen. So
 * once a day every payment of that provider recorded succeeded 3 to 14 days
 * ago is read back from the provider (a read, nothing else):
 *
 * - taken (captured, settled): nothing;
 * - still only authorised: `payment.mit_uncaptured`;
 * - lost (voided, lapsed, declined) or contradicted (unknown to the provider,
 *   another amount): `payment.mit_charge_lost` — unless our own succeeded
 *   refunds gave the whole payment back (a void of ours).
 *
 * Both are outbox alarms (log, the admin bell, the operator mail through
 * ventMail), each once per payment. Only the alarm: the payment stays
 * succeeded — its invoice exists, and a credit note or a new charge is a
 * person's decision. The whole window is read, oldest first (those lapse
 * first); a provider that does not answer for a payment, a window larger than
 * the ceiling, or a live world that cannot be read while live payments are
 * off make the run fail, so the scheduler's own alert says so — the other
 * payments, tenants and worlds go on.
 */
final class VentpayCheckCapturesCommand extends Command
{
    use ChoosesMode;

    public const AFTER_DAYS = 3;

    public const WATCH_DAYS = 14;

    protected $signature = 'ventpay:check-captures
        {provider=elavon : The gateway whose charges are read back}
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: every world)}';

    protected $description = 'Raise an alarm for renewals taken as paid but not captured after three days, or lost.';

    public function handle(TenantDirectory $tenants, TenantContext $context, GatewayFactory $gateways, Outbox $outbox, Currencies $currencies): int
    {
        $provider = (string) $this->argument('provider');
        $only = $this->option('tenant');
        $totals = ['checked' => 0, 'uncaptured' => 0, 'lost' => 0, 'failed' => 0];
        $found = false;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }
            $found = true;

            // Every world, whatever the switch says: a live renewal taken as
            // paid before live payments were switched off still has to be
            // captured. The live world is only READ from the provider while
            // the switch is on (the factory's guard); off, its payments in the
            // window are counted and the run fails, so somebody looks.
            foreach ($this->modesToDrain() as $mode) {
                try {
                    $counts = $context->runFor($tenant->id, fn (): array => $this->watch($gateways, $outbox, $currencies, $provider, $tenant->id, $mode), $mode);
                } catch (Throwable $e) {
                    $counts = ['checked' => 0, 'uncaptured' => 0, 'lost' => 0, 'failed' => 1];
                    Log::error('The capture watchdog failed for a tenant.', ['provider' => $provider, 'tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);
                }

                foreach ($counts as $key => $count) {
                    $totals[$key] += $count;
                }
            }
        }

        if (is_string($only) && $only !== '' && ! $found) {
            $this->components->error("No tenant {$only}.");

            return self::FAILURE;
        }

        $this->components->info("{$provider}: checked {$totals['checked']} renewal(s): {$totals['uncaptured']} newly not captured, {$totals['lost']} newly lost, {$totals['failed']} unreadable.");

        return $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{checked: int, uncaptured: int, lost: int, failed: int} */
    private function watch(GatewayFactory $gateways, Outbox $outbox, Currencies $currencies, string $provider, string $tenantId, Mode $mode): array
    {
        $counts = ['checked' => 0, 'uncaptured' => 0, 'lost' => 0, 'failed' => 0];
        $now = Carbon::now();
        // Per tenant and world per run: a ceiling, not a page — past it the run fails.
        $ceiling = max(1, (int) Config::get('ventpay.payments.capture_watch_ceiling', 5000));
        $payments = DB::table('payments as p')
            ->join('payment_methods as m', fn ($join) => $join->on('m.tenant_id', '=', 'p.tenant_id')->on('m.id', '=', 'p.payment_method_id'))
            ->where('m.provider', $provider)
            ->where('p.state', 'succeeded')
            ->whereNotNull('p.gateway_reference')
            ->where('p.settled_at', '<=', $now->copy()->subDays(self::AFTER_DAYS))
            ->where('p.settled_at', '>', $now->copy()->subDays(self::WATCH_DAYS))
            ->orderBy('p.settled_at')
            ->orderBy('p.id')
            ->limit($ceiling + 1)
            ->get(['p.id', 'p.billing_document_id', 'p.gateway_reference', 'p.amount_minor', 'p.currency', 'p.settled_at']);
        $ids = ['provider' => $provider, 'tenant_id' => $tenantId, 'mode' => $mode->value];

        if ($payments->isEmpty()) {
            return $counts; // nothing to look at: the adapter is not even built
        }

        if ($payments->count() > $ceiling) {
            $counts['failed']++;
            Log::error('The capture watchdog window is larger than its ceiling; the newest are read tomorrow.', $ids + ['ceiling' => $ceiling]);
            $payments = $payments->take($ceiling);
        }

        if ($mode->isLive() && ! $this->paymentsLive()) {
            $counts['failed']++;
            Log::error('Live renewals taken as paid cannot be read back while live payments are off.', $ids + ['payments' => $payments->count()]);

            return $counts;
        }

        $gateway = $gateways->make($provider);

        if (! $gateway instanceof CaptureReadback) {
            return $counts; // a gateway that never takes an approval as paid has nothing to read back
        }

        foreach ($payments as $payment) {
            $counts['checked']++;

            try {
                $reading = $gateway->captureReading((string) $payment->gateway_reference, Money::of((int) $payment->amount_minor, $currencies->get((string) $payment->currency)));
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('A renewal could not be read back from the provider.', $ids + ['payment_id' => (string) $payment->id, 'exception' => $e::class]);

                continue;
            }

            $name = match ($reading->outcome) {
                CaptureReading::TAKEN => null,
                CaptureReading::UNCAPTURED => 'payment.mit_uncaptured',
                default => $this->givenBackInFull((string) $payment->id, (int) $payment->amount_minor, (string) $payment->currency) ? null : 'payment.mit_charge_lost',
            };

            if ($name === null) {
                continue;
            }

            // Once per payment and alarm: a charge still uncaptured tomorrow is
            // the same news; one that lapses afterwards is new news.
            $new = $outbox->recordOnce(new OutboxEvent($name, [
                'payment_id' => (string) $payment->id,
                'billing_document_id' => (string) $payment->billing_document_id,
                'provider_state' => $reading->providerState,
                'settled_at' => Carbon::parse((string) $payment->settled_at)->toIso8601String(),
            ]), substr($name, strlen('payment.')).':'.$payment->id);

            if ($new) {
                $counts[$name === 'payment.mit_uncaptured' ? 'uncaptured' : 'lost']++;
            }
        }

        return $counts;
    }

    /** Our own refunds gave all of it back (a void of the whole charge is ours). */
    private function givenBackInFull(string $paymentId, int $amountMinor, string $currency): bool
    {
        return (int) DB::table('refunds')->where('payment_id', $paymentId)->where('currency', $currency)
            ->where('state', 'succeeded')->sum('amount_minor') >= $amountMinor;
    }
}
