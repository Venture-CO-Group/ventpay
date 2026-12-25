<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Application\SubscriptionCheckouts;
use App\Modules\Billing\Application\TakeBackTokensOfLostDispute;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\CustomerCredits;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Contracts\SearchDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\DocumentLinks\DocumentCustomerNotice;
use App\Modules\Billing\Infrastructure\DatabaseBillingCycleDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocumentBrowse;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingRun;
use App\Modules\Billing\Infrastructure\DatabaseCustomerCredits;
use App\Modules\Billing\Infrastructure\DatabaseDocumentLinks;
use App\Modules\Billing\Infrastructure\DatabaseSearchDocuments;
use App\Modules\Billing\Infrastructure\DatabaseTokenPackageDocuments;
use App\Modules\Billing\Infrastructure\PhaseProrationPlanner;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Billing module — Billing runs, billing documents, lines and discount application.
 */
final class BillingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            SearchDocuments::class => DatabaseSearchDocuments::class,
            ProrationPlanner::class => PhaseProrationPlanner::class,
            BillingRun::class => DatabaseBillingRun::class,
            BillingDocumentBrowse::class => DatabaseBillingDocumentBrowse::class,
            BillingDocuments::class => DatabaseBillingDocuments::class,
            TokenPackageDocuments::class => DatabaseTokenPackageDocuments::class,
            BillingCycleDocuments::class => DatabaseBillingCycleDocuments::class,
            CustomerCredits::class => DatabaseCustomerCredits::class,
            DocumentLinks::class => DatabaseDocumentLinks::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        // Its customer notification goes into Platform's catalogue (U10).
        $this->app->singleton(DocumentCustomerNotice::class);
        $this->app->tag([DocumentCustomerNotice::class], 'ventpay.notifications');
    }

    public function boot(): void
    {
        parent::boot();

        // M7.7 (ADR 0007): the public document page — per token and per
        // address, both keyed by an HMAC, never the raw values (12th prohibition).
        RateLimiter::for('ventpay-document-page', function (Request $request): array {
            $secret = hash_hmac('sha256', 'document-page-throttle', (string) Config::get('app.key'));
            $perMinute = (int) Config::get('ventpay.documents.rate_limit_per_minute', 30);
            $token = $request->route('token');

            return array_values(array_filter([
                is_string($token) ? Limit::perMinute($perMinute)->by('document-page:'.hash_hmac('sha256', $token, $secret)) : null,
                Limit::perMinute($perMinute * 2)->by('document-page-address:'.hash_hmac('sha256', (string) $request->ip(), $secret)),
            ]));
        });

        $this->creditPaidTokenOrders();
        $this->takeBackTokensOfLostDisputes();
        $this->activateCheckedOutSubscriptions();
        $this->openCreditsForReturnedRefunds();
        $this->alarmOnRefundsOfRecoveries();
    }

    /**
     * A refund of money that was booked as a recovery of a written-off claim
     * (#91): the ordinary refund mapping takes it from 2400, where only the
     * excess sits, while the income and the restored VAT stay. Not guessed
     * at — said loudly, for a person to book the offset.
     */
    private function alarmOnRefundsOfRecoveries(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'payment.refunded' || ! is_string($event->tenantId)) {
                return;
            }

            $paymentId = $event->payload['payment_id'] ?? null;

            if (! is_string($paymentId)) {
                return;
            }

            $recovered = $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn (): bool => $this->app->make(BillingDocuments::class)->wasRecovery($paymentId),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );

            if ($recovered) {
                Log::error('A payment booked as the recovery of a written-off claim was refunded; book the offset of its income and VAT by hand.', [
                    'payment_id' => $paymentId,
                    'refund_id' => $event->payload['refund_id'] ?? null,
                ]);
            }
        });
    }

    /**
     * A refund that came back becomes the customer's credit (HUMAN-QUEUE #93
     * (b)), settled on their next document. Synchronous and idempotent on the
     * refund, like the listeners below: a throw leaves the event undelivered
     * and the relay retries it.
     */
    private function openCreditsForReturnedRefunds(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'payment.refund_reversed' || ! is_string($event->tenantId)) {
                return;
            }

            $customerId = $event->payload['customer_id'] ?? null;
            $refundId = $event->payload['refund_id'] ?? null;
            $amount = $event->payload['amount_minor'] ?? null;
            $currency = $event->payload['currency'] ?? null;

            if (! is_string($customerId) || ! is_string($refundId) || ! is_int($amount) || ! is_string($currency)) {
                return;
            }

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(CustomerCredits::class)->open(
                    $customerId,
                    Money::of($amount, $this->app->make(Currencies::class)->get($currency)),
                    $refundId,
                ),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }

    /**
     * A subscription started on the hosted card page becomes active when the
     * provider confirms the card (HUMAN-QUEUE #119). Synchronous for the same
     * reason as the credit below: a throw leaves the event undelivered and
     * the relay retries it, and the activation is idempotent.
     */
    private function activateCheckedOutSubscriptions(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'checkout.completed' || ! is_string($event->tenantId)) {
                return;
            }

            $checkoutId = $event->payload['checkout_id'] ?? null;
            $clientReference = $event->payload['client_reference'] ?? null;

            if (! is_string($checkoutId) || ! is_string($clientReference)) {
                return;
            }

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(SubscriptionCheckouts::class)->complete($checkoutId, $clientReference),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }

    /**
     * A lost chargeback on a token order (HUMAN-QUEUE #87; owner decision D8,
     * 2026-10-28): the unspent tokens go back with the money — revoked and
     * credited for exactly their value, the credit relieving the claim the
     * dispute re-opened (golden fixture 37). Only for a WHOLE chargeback; a
     * partial one is a person's call (`TokenPackageOrders::takeBackAfterLostDispute`).
     *
     * THIS LISTENER NEVER THROWS (reviews, 2026-10-28; the Dunning rule): it
     * only queues `TakeBackTokensOfLostDispute`. Billing boots before the
     * Ledger, Dunning, Entitlements and Webhooks, and a throw here would hold
     * back the chargeback's own booking and every other consequence of it.
     */
    private function takeBackTokensOfLostDisputes(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'dispute.lost' || ! is_string($event->tenantId)) {
                return;
            }

            $documentId = $event->payload['billing_document_id'] ?? null;
            $disputeId = $event->payload['dispute_id'] ?? null;

            if (! is_string($documentId) || ! is_string($disputeId)) {
                return;
            }

            try {
                TakeBackTokensOfLostDispute::dispatch(
                    $event->tenantId,
                    $documentId,
                    $disputeId,
                    $event->mode ?? $this->app->make(TenantContext::class)->mode(),
                );
            } catch (Throwable $e) {
                Log::error('A lost dispute\'s token consequence could not be queued.', [
                    'billing_document_id' => $documentId,
                    'dispute_id' => $disputeId,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    /**
     * Tokens reach the wallet when the money does (M6.4b): a token package's
     * document marked paid credits the lot, at its net value.
     *
     * Synchronous, like the ledger's listener: a throw leaves the event
     * undelivered and the relay retries it with the payload intact, and the
     * credit is idempotent on the document — sent to a queue, a failure would
     * live in a failed job with the money taken and no tokens given.
     */
    private function creditPaidTokenOrders(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'billing_document.paid' || ($event->payload['source'] ?? null) !== 'token_package') {
                return;
            }

            $documentId = $event->payload['billing_document_id'] ?? null;

            if (! is_string($documentId) || ! is_string($event->tenantId)) {
                return;
            }

            $paidAt = $event->payload['occurred_at'] ?? $event->occurredAt;

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(TokenPackageOrders::class)->creditTokens(
                    $documentId,
                    is_string($paidAt) ? Carbon::parse($paidAt) : null,
                ),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }
}
