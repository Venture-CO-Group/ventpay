<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Providers;

use App\Modules\Invoicing\Application\CorrectFiscalDocument;
use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\CustomerInvoices;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\FiscalDocumentRegister;
use App\Modules\Invoicing\Domain\Contracts\FiscalHealth;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Contracts\InvoicePreviews;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountBrowse;
use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountSwitch;
use App\Modules\Invoicing\Domain\Contracts\InvoicerConnectionTest;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\Contracts\SearchFiscalDocuments;
use App\Modules\Invoicing\Infrastructure\ConfigIssuers;
use App\Modules\Invoicing\Infrastructure\DatabaseCustomerInvoices;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalDocumentRegister;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalHealth;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalIssuance;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalRecords;
use App\Modules\Invoicing\Infrastructure\DatabaseInvoicePreviews;
use App\Modules\Invoicing\Infrastructure\DatabaseInvoicerAccountBrowse;
use App\Modules\Invoicing\Infrastructure\DatabaseInvoicerAccountSwitch;
use App\Modules\Invoicing\Infrastructure\DatabaseInvoicerConnectionTest;
use App\Modules\Invoicing\Infrastructure\DatabaseInvoicerCredentials;
use App\Modules\Invoicing\Infrastructure\DatabaseMerchantBillingDetails;
use App\Modules\Invoicing\Infrastructure\DatabaseMerchantFiscalDocuments;
use App\Modules\Invoicing\Infrastructure\DatabaseMerchantFiscalIssuance;
use App\Modules\Invoicing\Infrastructure\DatabaseMerchantInvoicers;
use App\Modules\Invoicing\Infrastructure\DatabaseSearchFiscalDocuments;
use App\Modules\Invoicing\Infrastructure\DocumentArchiveFactory;
use App\Modules\Invoicing\Infrastructure\ModeRoutingInvoicer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Secrets\SealedColumn;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

/**
 * Invoicing module — Fiscal documents through an external invoicer, PDF archiving.
 */
final class InvoicingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            SearchFiscalDocuments::class => DatabaseSearchFiscalDocuments::class,
            FiscalIssuance::class => DatabaseFiscalIssuance::class,
            FiscalRecords::class => DatabaseFiscalRecords::class,
            FiscalDocumentRegister::class => DatabaseFiscalDocumentRegister::class,
            FiscalHealth::class => DatabaseFiscalHealth::class,
            InvoicerAccountBrowse::class => DatabaseInvoicerAccountBrowse::class,
            InvoicerAccountSwitch::class => DatabaseInvoicerAccountSwitch::class,
            InvoicerConnectionTest::class => DatabaseInvoicerConnectionTest::class,
            InvoicerCredentials::class => DatabaseInvoicerCredentials::class,
            Issuers::class => ConfigIssuers::class,
            InvoicePreviews::class => DatabaseInvoicePreviews::class,
            // Vemoa M3.4: a consumer app's customer's issued documents.
            CustomerInvoices::class => DatabaseCustomerInvoices::class,
            // Connect V7a (ADR 0012 8.): the merchants' own invoicer accounts.
            MerchantInvoicers::class => DatabaseMerchantInvoicers::class,
            // Connect V7b: the documents issued in a merchant's name, and the guests' details.
            MerchantFiscalIssuance::class => DatabaseMerchantFiscalIssuance::class,
            MerchantFiscalDocuments::class => DatabaseMerchantFiscalDocuments::class,
            MerchantBillingDetails::class => DatabaseMerchantBillingDetails::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        $this->app->scoped(
            Invoicer::class,
            // Per call, per world (ADR 0004 §9): see ModeRoutingInvoicer.
            fn ($app): Invoicer => $app->make(ModeRoutingInvoicer::class)
        );

        $this->app->scoped(
            DocumentArchive::class,
            fn ($app): DocumentArchive => $app->make(DocumentArchiveFactory::class)->make()
        );
    }

    public function boot(): void
    {
        parent::boot();

        // M7.8b (ADR 0014 9.): the rewrap and the key-status walk see this column.
        $this->app->make(SealedColumns::class)->register(new SealedColumn(
            table: 'invoicer_account_secrets',
            column: 'sealed',
            binding: fn (object $row): SecretBinding => new SecretBinding(
                (string) $row->tenant_id,
                Mode::fromLivemode((bool) $row->livemode),
                SecretBinding::INVOICER,
                (string) $row->account_id,
                (string) $row->slot,
            ),
            columns: ['livemode', 'account_id', 'slot'],
            kidColumn: 'kid',
        ));

        // ... and the merchants' agent keys (ADR 0014; HUMAN-QUEUE #155 (a) withdrawn): the row is its own account.
        $this->app->make(SealedColumns::class)->register(new SealedColumn(
            table: 'merchant_invoicer_accounts',
            column: 'key_sealed',
            binding: fn (object $row): SecretBinding => new SecretBinding(
                (string) $row->tenant_id,
                Mode::fromLivemode((bool) $row->livemode),
                SecretBinding::INVOICER,
                (string) $row->id,
                'merchant_agent_key',
            ),
            columns: ['livemode'],
            kidColumn: 'key_kid',
        ));

        $this->issueOnFinalisation();
        $this->correctOnCreditNote();
        $this->invoiceMerchantMoney();
    }

    /**
     * Specifikáció 13.2: finalising a billing document starts fiscal issuance.
     *
     * Through the outbox event, not by calling Invoicing from Billing. The
     * tenth prohibition is the reason — Billing has no business knowing an
     * invoicer exists, and the day issuance is switched off or moved, nothing
     * in Billing changes. What crosses the boundary is a fact that already
     * happened, and this module decides what it means.
     *
     * Dispatching a job rather than doing the work: the relay is publishing to
     * every listener there is, and a third party's timeout must not become the
     * outbox's.
     */
    private function issueOnFinalisation(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'billing_document.finalized') {
                return;
            }

            $documentId = $event->payload['billing_document_id'] ?? null;
            $tenantId = $event->tenantId;

            if (! is_string($documentId) || ! is_string($tenantId)) {
                // Not this listener's business to guess. An event without a
                // document or without a tenant cannot be acted on, and a
                // fabricated id would be a request to the provider for
                // something that does not exist.
                return;
            }

            IssueFiscalDocument::dispatch($tenantId, $documentId, $event->mode ?? $this->app->make(TenantContext::class)->mode());
        });
    }

    /**
     * And a fiscal correction for every credit note (HUMAN-QUEUE #62).
     *
     * A separate listener rather than a branch in the one above, for the same
     * reason the jobs are separate: these two events name different things —
     * one a billing document, the other a credit note — and a single listener
     * would have to know which id it was holding.
     *
     * `.claude/rules/invoicing.md` is what makes this non-optional now that
     * the credit note exists: *partial refund or data fix → corrective
     * invoice*. Until this listener there was a ledger entry taking VAT back
     * with no document behind it, which is the shape HUMAN-QUEUE #62 named.
     */
    private function correctOnCreditNote(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'billing_document.credited') {
                return;
            }

            $creditId = $event->payload['credit_id'] ?? null;
            $tenantId = $event->tenantId;

            if (! is_string($creditId) || ! is_string($tenantId)) {
                return;
            }

            CorrectFiscalDocument::dispatch($tenantId, $creditId, $event->mode ?? $this->app->make(TenantContext::class)->mode());
        });
    }

    /**
     * Connect V7b (ADR 0012 8.): what a merchant's guest paid, and what was
     * given back, is invoiced in the merchant's name — from the events, on the
     * `invoicing` queue. The payment never waits for it (the two lifecycles are
     * separate, 13.2); a payment event is the trigger and the mirror's own
     * record the truth (4th prohibition: the event's payload is not read for
     * anything but the id).
     */
    private function invoiceMerchantMoney(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            $subject = match ($event->name) {
                'merchant_payment.succeeded' => ['payment', $event->payload['merchant_payment_id'] ?? null],
                'merchant_payment.refunded' => ['refund', $event->payload['merchant_refund_id'] ?? null],
                default => null,
            };

            if ($subject === null || ! is_string($subject[1]) || ! is_string($event->tenantId)) {
                return;
            }

            IssueMerchantFiscalDocuments::dispatch($event->tenantId, $event->mode ?? $this->app->make(TenantContext::class)->mode(), $subject[0], $subject[1]);
        });
    }
}
