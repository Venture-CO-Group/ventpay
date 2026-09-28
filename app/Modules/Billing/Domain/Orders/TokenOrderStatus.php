<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

/**
 * Where a token package order stands, as the consumer app reads it (M6.4b).
 *
 * Derived from the document and its payment — an order is its document, not
 * a second record that could disagree with it.
 */
enum TokenOrderStatus: string
{
    /** Not issued yet: the tax is waiting for a person, or the sale is about to be issued. Finalised the same day, or abandoned. */
    case TaxReview = 'tax_review';

    /** Issued and not yet charged. */
    case AwaitingPayment = 'awaiting_payment';

    /** A charge is under way, or waiting for the customer (strong authentication). */
    case PaymentPending = 'payment_pending';

    case Paid = 'paid';

    /** Given up before it became a document: nothing was issued or charged. */
    case Abandoned = 'abandoned';

    /** Issued and then voided unpaid. */
    case Canceled = 'canceled';
}
