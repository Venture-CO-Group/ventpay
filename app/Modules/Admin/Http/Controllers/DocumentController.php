<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentLine;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRecord;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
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
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $found = $scope->forTenant($tenantId, function () use ($document, $documents, $customers, $taxes, $fiscal): ?array {
            $ref = $documents->detail($document);

            if ($ref === null) {
                return null;
            }

            return [
                'ref' => $ref,
                'lines' => $documents->lines($ref->id),
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'tax' => $taxes->forDocument($ref->id),
                'fiscal' => $fiscal->forBillingDocument($ref->id),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];
        $tax = $found['tax'];

        return Inertia::render('Document', [
            'tenant' => $tenantId,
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
                'subtotal' => $ref->subtotal->formatted(),
                'discount' => $ref->discount->formatted(),
                'tax' => $ref->tax->formatted(),
                'total' => $ref->total->formatted(),
                'credited' => $ref->credited->formatted(),
                'outstanding' => $ref->outstanding()->formatted(),
            ],
            'lines' => array_map(fn (DocumentLine $line): array => [
                'lineNumber' => $line->lineNumber,
                'kind' => $line->kind->value,
                'quantity' => $line->quantity,
                'unitAmount' => $line->unitAmount->formatted(),
                'amount' => $line->amount->formatted(),
                'taxAmount' => $line->taxAmount->formatted(),
                'periodStart' => $line->periodStart->toDateString(),
                'periodEnd' => $line->periodEnd->toDateString(),
            ], $found['lines']),
            // Null until the tax engine has decided — a draft often has not,
            // and "not decided yet" must not read as "no tax".
            'tax' => $tax === null ? null : [
                'treatment' => $tax->treatment->value,
                'rate' => $tax->rateLabel(),
                'reference' => $tax->reference,
            ],
            'fiscal' => array_map(fn (FiscalRecord $record): array => [
                'kind' => $record->kind->value,
                'state' => $record->state->value,
                'number' => $record->number,
                'issuedAt' => $record->issuedAt?->toDateString(),
                'attempts' => $record->attempts,
                'lastErrorCode' => $record->lastErrorCode,
            ], $found['fiscal']),
        ]);
    }
}
