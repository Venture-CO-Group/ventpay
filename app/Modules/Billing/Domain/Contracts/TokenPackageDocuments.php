<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\TokenPackageNotSellable;
use App\Modules\Catalog\Domain\TokenPackageRef;

/**
 * One-off billing documents for token packages (M6.4b PR 3).
 *
 * The document is raised as a draft with its tax decided by the Tax module at
 * the package's rate kind — or parked for a review, exactly like a
 * subscription's document. Finalising, collecting and voiding go through
 * `BillingDocuments` like any other document.
 */
interface TokenPackageDocuments
{
    /**
     * A draft document selling one package to one customer, at the package's
     * current price, supplied now.
     *
     * IDEMPOTENT ON THE ID: the caller derives it from its own operation (an
     * order), and a second call with the same id returns the same document. The
     * same id for a different customer or package is refused, not merged.
     *
     * @throws TokenPackageNotSellable when the package is a draft or off sale
     * @throws \InvalidArgumentException when the customer was forgotten, or the id is taken by another sale
     */
    public function open(string $documentId, string $customerId, TokenPackageRef $package): DocumentRef;
}
