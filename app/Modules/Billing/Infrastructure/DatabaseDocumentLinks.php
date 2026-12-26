<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkKeyReused;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkUnavailable;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkView;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPage;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPageLine;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPdf;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPdfUnavailable;
use App\Modules\Billing\Domain\DocumentLinks\IssuedDocumentLink;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\CustomerInvoices;
use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The public document links on PostgreSQL (M7.7, ADR 0007). See the contract.
 *
 * Reads, never writes, the document: what the page shows is the frozen
 * billing document (Billing's own) and the invoicer's number and PDF
 * (Invoicing's contract). No number is made here and no authority is called.
 */
final readonly class DatabaseDocumentLinks implements DocumentLinks
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Tenants $tenant,
        private BillingDocumentBrowse $documents,
        private CustomerInvoices $invoices,
        private Customers $customers,
        private PublicLinkRoutes $routes,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Repository $config,
    ) {}

    public function issue(
        string $billingDocumentId,
        DocumentLinkOrigin $origin,
        ?string $locale = null,
        ?string $requestKey = null,
        ?string $requestHash = null,
    ): IssuedDocumentLink {
        if ($requestKey !== null && ($existing = $this->table()->where('request_key', $requestKey)->first()) !== null) {
            if ($existing->request_hash !== $requestHash) {
                throw DocumentLinkKeyReused::make();
            }

            return new IssuedDocumentLink($this->view($existing), null);
        }

        if ($this->tenant->isOffboarded()) {
            throw DocumentLinkUnavailable::make();
        }

        $token = OpaqueToken::generate();
        $id = (string) Str::uuid();
        $now = Carbon::now();
        $expiresAt = $now->copy()->addDays(max(1, (int) $this->config->get('ventpay.documents.link_days', 90)));
        $actor = $this->actors->actor();
        $by = $actor->type.':'.($actor->id ?? '');

        try {
            $this->database->connection()->transaction(function () use ($id, $token, $billingDocumentId, $origin, $locale, $requestKey, $requestHash, $now, $expiresAt, $by): void {
                $document = $this->documents->detail($billingDocumentId);

                if ($document === null || $document->status === DocumentStatus::Draft) {
                    throw DocumentLinkUnavailable::make();
                }

                // Defence in depth: whoever calls, a forgotten customer gets
                // no new address — not left to the caller's visibility check.
                if ($this->customers->isForgotten($document->customerId)) {
                    throw DocumentLinkUnavailable::make();
                }

                // Under the document's lock: two concurrent issues run one
                // after the other, so the second revokes the first and never
                // leaves two live addresses.
                $this->database->connection()->table('billing_documents')->where('id', $document->id)->lockForUpdate()->first();

                // ADR 0007: one live link per document; a new one revokes the
                // old — an expired one too, which is how "a new link can be
                // asked for" after the 90 days.
                $live = $this->table()->where('billing_document_id', $document->id)->whereNull('revoked_at')->pluck('id')->all();

                foreach ($live as $old) {
                    $this->withdraw((string) $old, 'superseded', $by, $now);
                }

                $this->table()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'livemode' => $this->tenants->mode()->isLive(),
                    'billing_document_id' => $document->id,
                    'customer_id' => $document->customerId,
                    'token_hash' => $token->hash(),
                    'origin' => $origin->value,
                    'locale' => $locale,
                    'expires_at' => $expiresAt,
                    'created_by' => $by,
                    'request_key' => $requestKey,
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->routes->register(self::KIND, $token, $id, $expiresAt);

                // No token, no address.
                $this->audit->record(
                    action: 'document_link.created',
                    resourceType: 'document_link',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: [
                        'billing_document_id' => $document->id,
                        'customer_id' => $document->customerId,
                        'origin' => $origin->value,
                        'expires_at' => $expiresAt->toIso8601ZuluString(),
                    ],
                );
            });
        } catch (UniqueConstraintViolationException $race) {
            // The same key, issued concurrently: the first one's link.
            $existing = $requestKey === null ? null : $this->table()->where('request_key', $requestKey)->first();

            if ($existing === null) {
                throw $race;
            }

            return new IssuedDocumentLink($this->view($existing), null);
        }

        return new IssuedDocumentLink(
            $this->view($this->table()->where('id', $id)->first() ?? throw DocumentLinkUnavailable::make()),
            $this->base().'/p/invoice/'.$token->value,
        );
    }

    public function page(string $token): ?DocumentPage
    {
        return $this->onLink($token, function (object $row): DocumentPage {
            // A count, not an audit entry (ADR 0007).
            $this->table()->where('id', $row->id)->update([
                'open_count' => $this->database->connection()->raw('open_count + 1'),
                'last_opened_at' => Carbon::now(),
            ]);

            return $this->pageOf($row);
        });
    }

    public function pdf(string $token): ?DocumentPdf
    {
        return $this->onLink($token, function (object $row): DocumentPdf {
            $invoice = $this->invoices->invoiceOf((string) $row->billing_document_id);

            if ($invoice === null || ! $invoice->pdfAvailable) {
                throw DocumentPdfUnavailable::make();
            }

            try {
                $pdf = $this->invoices->pdf($invoice->id);
            } catch (InvoicePdfNotReady) {
                throw DocumentPdfUnavailable::make();
            }

            return new DocumentPdf($pdf->bytes, $pdf->contentType, $invoice->number);
        });
    }

    public function hasLiveLink(string $billingDocumentId): bool
    {
        if (! Str::isUuid($billingDocumentId)) {
            return false;
        }

        return $this->table()
            ->where('billing_document_id', $billingDocumentId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>=', Carbon::now())
            ->exists();
    }

    public function revokeForDocument(string $billingDocumentId, string $reason): int
    {
        if (! Str::isUuid($billingDocumentId)) {
            return 0;
        }

        return $this->revokeWhere('billing_document_id', $billingDocumentId, $reason);
    }

    public function revokeForCustomer(string $customerId, string $reason): int
    {
        if (! Str::isUuid($customerId)) {
            return 0;
        }

        return $this->revokeWhere('customer_id', $customerId, $reason);
    }

    private function revokeWhere(string $column, string $value, string $reason): int
    {
        return (int) $this->database->connection()->transaction(function () use ($column, $value, $reason): int {
            $actor = $this->actors->actor();
            $by = $actor->type.':'.($actor->id ?? '');
            $now = Carbon::now();
            $live = $this->table()->where($column, $value)->whereNull('revoked_at')->lockForUpdate()->pluck('id')->all();

            foreach ($live as $id) {
                $this->withdraw((string) $id, $reason, $by, $now);
            }

            return count($live);
        });
    }

    private function withdraw(string $id, string $reason, string $by, Carbon $now): void
    {
        $this->table()->where('id', $id)->whereNull('revoked_at')->update([
            'revoked_at' => $now,
            'revoke_reason' => $reason,
            'revoked_by_sub' => $by,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'document_link.revoked',
            resourceType: 'document_link',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['reason' => $reason],
        );
    }

    private function pageOf(object $row): DocumentPage
    {
        $document = $this->documents->detail((string) $row->billing_document_id)
            ?? throw DocumentLinkUnavailable::make();
        $invoice = $this->invoices->invoiceOf($document->id);
        $timezone = $this->tenant->timezone();

        $lines = array_map(fn ($line): DocumentPageLine => new DocumentPageLine(
            kind: $line->kind,
            quantity: $line->quantity,
            net: $line->amount,
            tax: $line->taxAmount,
            gross: $line->amount->plus($line->taxAmount),
            periodStart: $line->periodStart,
            periodEnd: $line->periodEnd,
        ), $this->documents->lines($document->id));

        $issued = $invoice->issuedAt ?? $document->finalizedAt;
        $issuedOn = $issued?->copy()->setTimezone($timezone)->startOfDay();

        return new DocumentPage(
            // Both from the issued invoice itself — never today's config, so
            // the page cannot contradict the fiscal PDF. None while it is not
            // issued, or for a row from before they were kept.
            issuerName: $invoice?->issuerName,
            number: $invoice?->number,
            issuedOn: $issuedOn,
            dueOn: $invoice?->dueOn,
            status: $document->status,
            lines: $lines,
            net: $document->total->minus($document->tax),
            tax: $document->tax,
            gross: $document->total,
            pdf: match (true) {
                $invoice === null => 'none',
                $invoice->pdfAvailable => 'available',
                default => 'not_ready',
            },
            locale: $row->locale === null ? null : (string) $row->locale,
            livemode: (bool) $row->livemode,
        );
    }

    private function view(object $row): DocumentLinkView
    {
        $status = match (true) {
            $row->revoked_at !== null => 'revoked',
            Carbon::parse((string) $row->expires_at)->isPast() => 'expired',
            default => 'active',
        };

        return new DocumentLinkView(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            customerId: (string) $row->customer_id,
            origin: DocumentLinkOrigin::from((string) $row->origin),
            status: $status,
            expiresAt: Carbon::parse((string) $row->expires_at)->toDateTimeImmutable(),
            createdAt: Carbon::parse((string) $row->created_at)->toDateTimeImmutable(),
        );
    }

    /**
     * Resolves the token to its tenant and world and runs inside them. Null
     * for an unknown token, a revoked or an expired link, a tenant that has
     * left, and a live link while live invoicing is off — none of them told
     * apart (ADR 0007, D13).
     *
     * @template T
     *
     * @param  Closure(object): T  $run
     * @return T|null
     */
    private function onLink(string $token, Closure $run): mixed
    {
        $route = $this->routes->resolve(self::KIND, $token);

        if ($route === null || ($route->mode->isLive() && $this->config->get('ventpay.live.invoicing') !== true)) {
            return null;
        }

        return $this->tenants->runFor($route->tenantId, function () use ($route, $run): mixed {
            if ($this->tenant->isOffboarded()) {
                return null;
            }

            $row = $this->table()->where('id', $route->resourceId)->first();

            if ($row === null || $row->revoked_at !== null || Carbon::parse((string) $row->expires_at)->isPast()) {
                return null;
            }

            return $run($row);
        }, $route->mode);
    }

    private function base(): string
    {
        return rtrim((string) $this->config->get('app.url'), '/');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('document_links');
    }
}
