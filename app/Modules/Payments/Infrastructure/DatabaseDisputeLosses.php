<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\DisputeLosses;
use App\Modules\Payments\Domain\Payment\DisputeState;
use Illuminate\Database\DatabaseManager;

/**
 * Lost disputes per document, inside the bound tenant and world (RLS).
 */
final readonly class DatabaseDisputeLosses implements DisputeLosses
{
    public function __construct(private DatabaseManager $database) {}

    public function lostOn(string $billingDocumentId): int
    {
        return (int) $this->database->connection()->table('disputes')
            ->join('payments', 'payments.id', '=', 'disputes.payment_id')
            ->where('payments.billing_document_id', $billingDocumentId)
            ->where('disputes.state', DisputeState::Lost->value)
            // In the payment's (= the document's) currency only; another is not this figure.
            ->whereColumn('disputes.currency', 'payments.currency')
            ->sum('disputes.amount_minor');
    }
}
