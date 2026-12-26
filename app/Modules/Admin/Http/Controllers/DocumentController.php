<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\MoneyActionLimitView;
use App\Modules\Admin\Http\Requests\CreditDocumentRequest;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\Documents\DocumentLine;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRecord;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One billing document (specifikáció 20.1, 5): its lines, its tax breakdown,
 * and where it stands at the invoicer.
 *
 * THE TAX IS THE RECORDED DETERMINATION, not arithmetic on the amounts: the
 * rate comes from where it was decided (the eleventh prohibition, read in the
 * other direction), and a zero-rated supply has a legal basis where a rate
 * would be — which no division of tax by net could produce.
 *
 * 404 for anything that is not this tenant's document, as everywhere.
 */
final class DocumentController
{
    public function __invoke(
        string $document,
        AdminScope $scope,
        BillingDocumentBrowse $documents,
        CustomerBrowse $customers,
        TaxDeterminations $taxes,
        FiscalRecords $fiscal,
        PaymentBrowse $payments,
        Request $request,
        MoneyActionLimitView $limitView,
        Tenants $tenants,
        DocumentLinks $links,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $identity = $request->attributes->get('admin_identity');
        $locale = MoneyDisplay::requestLocale();

        $found = $scope->forTenant($tenantId, function () use ($document, $documents, $customers, $taxes, $fiscal, $payments, $limitView, $tenants, $links, $identity, $locale): ?array {
            $ref = $documents->detail($document);

            if ($ref === null) {
                return null;
            }

            $creditable = $ref->total->minus($ref->credited);

            return [
                'ref' => $ref,
                // The credit dialog's affordance (UI v2 U9) — a hint; the write
                // asks the Domain and the limits again.
                'credit' => $identity instanceof SsoIdentity && ! $ref->sellsTokens() && $creditable->isPositive()
                    && in_array($ref->status, [DocumentStatus::Open, DocumentStatus::Paid], true) && ! $tenants->isOffboarded()
                    ? [
                        'creditable' => $creditable->displayIn($locale),
                        'creditableMinor' => $creditable->amountMinor,
                        'currency' => $ref->total->currency->code,
                        'reasonCodes' => CreditDocumentRequest::REASON_CODES,
                        'limits' => $limitView->for($identity->roles, $identity->subject, $locale),
                    ]
                    : null,
                // M7.7: the revoke button's affordance. The page and the write are both `finance`
                // (the route's own floor), so a person who sees the page may press it; the write
                // asks again, and stays reachable on an offboarded tenant (it only ends something).
                'publicLink' => ['live' => $links->hasLiveLink($ref->id)],
                'balance' => $documents->balances([$ref])[$ref->id],
                'lines' => $documents->lines($ref->id),
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'tax' => $taxes->forDocument($ref->id),
                'fiscal' => $fiscal->forBillingDocument($ref->id),
                'payments' => (function () use ($payments, $ref): array {
                    $list = $payments->forDocument($ref->id);
                    $outflows = $payments->outflows($list);

                    return array_map(fn (PaymentRef $p): array => [$p, $outflows[$p->id]], $list);
                })(),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];
        $tax = $found['tax'];

        return Inertia::render('Document', [
            'tenant' => $tenantId,
            'credit' => $found['credit'],
            'creditDone' => session('credited'),
            'publicLink' => $found['publicLink'],
            // How many links the last revoke withdrew (the flash of the redirect), read once.
            'linkRevoked' => session('document_link_revoked'),
            'document' => [
                'id' => $ref->id,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'status' => $ref->status->value,
                'periodStart' => $ref->periodStart->toDateString(),
                'periodEnd' => $ref->periodEnd->toDateString(),
                'finalizedAt' => $ref->finalizedAt?->toDateString(),
                'voidedAt' => $ref->voidedAt?->toDateString(),
                'writtenOffAt' => $ref->writtenOffAt?->toDateString(),
                'subtotal' => $ref->subtotal->displayIn($locale),
                'discount' => $ref->discount->displayIn($locale),
                'tax' => $ref->tax->displayIn($locale),
                'total' => $ref->total->displayIn($locale),
                'credited' => $ref->credited->displayIn($locale),
                // Read per status — see `DocumentBalance`. Null means "not a
                // question yet" (a draft owes nothing YET) or "nothing here".
                'owed' => $found['balance']->owed?->displayIn($locale),
                // WHY `owed` is null, said by the server: the page must not
                // guess from the status, or a future null-owed status would
                // silently read as "not a claim yet".
                'owedLabel' => match (true) {
                    $ref->status === DocumentStatus::Draft => 'not_yet',
                    $ref->status === DocumentStatus::Uncollectible => 'written_off',
                    default => null,
                },
                'creditedAfterPayment' => $found['balance']->creditedAfterPayment?->displayIn($locale),
                'writtenOff' => $found['balance']->writtenOff?->displayIn($locale),
                'taxAwaitingReversal' => $found['balance']->taxAwaitingReversal?->displayIn($locale),
            ],
            'lines' => array_map(fn (DocumentLine $line): array => [
                'lineNumber' => $line->lineNumber,
                'kind' => $line->kind->value,
                'quantity' => $line->quantity,
                'unitAmount' => $line->unitAmount->displayIn($locale),
                'amount' => $line->amount->displayIn($locale),
                'taxAmount' => $line->taxAmount->displayIn($locale),
                'periodStart' => $line->periodStart->toDateString(),
                'periodEnd' => $line->periodEnd->toDateString(),
            ], $found['lines']),
            // Null until the tax engine has decided — a draft often has not,
            // and "not decided yet" must not read as "no tax".
            //
            // AND NO RATE WHILE IT AWAITS MANUAL REVIEW. The row holds 0 then,
            // and the invoicing path already refuses to print that 0 as a
            // rate — it would be a positive claim that the supply is taxed at
            // nothing. The screen must not say what the invoicer will not.
            'tax' => $tax === null ? null : [
                'treatment' => $tax->treatment->value,
                'rate' => $tax->treatment->isDecided() ? $tax->rateLabel() : null,
                'reference' => $tax->treatment->isDecided() ? $tax->reference : null,
            ],
            'fiscal' => array_map(fn (FiscalRecord $record): array => [
                'kind' => $record->kind->value,
                'state' => $record->state->value,
                'number' => $record->number,
                'issuedAt' => $record->issuedAt?->toDateString(),
                'attempts' => $record->attempts,
                'lastErrorCode' => $record->lastErrorCode,
            ], $found['fiscal']),
            // What was collected against this document, and what actually went
            // back. The "credited after payment" figure above says how much
            // is owed back; this says how much was paid back — the question
            // that figure's note sent the reader to the payments screen for.
            'payments' => array_map(fn (array $pair): array => [
                'id' => $pair[0]->id,
                'state' => $pair[0]->state->value,
                'amount' => $pair[0]->amount->displayIn($locale),
                'settledAt' => $pair[0]->settledAt?->toDateString(),
                'refunded' => $pair[1]->refunded->displayIn($locale),
                'refundsInFlight' => $pair[1]->refundsInFlight->displayIn($locale),
                'withheld' => $pair[1]->withheld->displayIn($locale),
                'attention' => $pair[1]->needsAttention(),
            ], $found['payments']),
        ]);
    }
}
