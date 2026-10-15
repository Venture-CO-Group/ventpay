<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentSource;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A `billing_documents` row, read as a `DocumentRef` — in ONE place.
 *
 * It was a private method of `DatabaseBillingDocuments`, and the admin browse
 * needed the same mapping. A second copy would agree with the first until the
 * day a column was added to one of them — and the column most likely to be
 * added is exactly the kind that was forgotten once already: `credited`,
 * which the collection path lacked and so charged the original total after a
 * credit note had been issued.
 */
final readonly class DocumentRows
{
    public function __construct(private Currencies $currencies) {}

    public function toRef(object $row): DocumentRef
    {
        $currency = $this->currencies->get((string) $row->currency);

        return new DocumentRef(
            id: (string) $row->id,
            subscriptionId: $row->subscription_id === null ? null : (string) $row->subscription_id,
            customerId: (string) $row->customer_id,
            status: DocumentStatus::from((string) $row->status),
            periodStart: Carbon::parse((string) $row->period_start),
            periodEnd: Carbon::parse((string) $row->period_end),
            subtotal: Money::of((int) $row->subtotal_minor, $currency),
            discount: Money::of((int) $row->discount_minor, $currency),
            tax: Money::of((int) $row->tax_minor, $currency),
            total: Money::of((int) $row->total_minor, $currency),
            credited: Money::of((int) $row->credited_total_minor, $currency),
            creditedTax: Money::of((int) $row->credited_tax_minor, $currency),
            finalizedAt: $row->finalized_at === null ? null : Carbon::parse((string) $row->finalized_at),
            voidedAt: $row->voided_at === null ? null : Carbon::parse((string) $row->voided_at),
            writtenOffAt: $row->written_off_at === null ? null : Carbon::parse((string) $row->written_off_at),
            // Read directly, like every other column: a narrowed select that
            // left it out must fail, not read as "never reversed".
            vatReversedAt: $row->vat_reversed_at === null ? null : Carbon::parse((string) $row->vat_reversed_at),
            // Read directly too: a select that left it out must fail, not
            // read a token document as a subscription's.
            source: DocumentSource::from((string) $row->source),
            // Null stays null — `Carbon::parse('')` would read it as "now" and
            // quietly date the supply today. The fiscal side refuses it.
            raisedAt: $row->created_at === null ? null : Carbon::parse((string) $row->created_at),
            creditApplied: Money::of((int) $row->credit_applied_minor, $currency),
        );
    }
}
