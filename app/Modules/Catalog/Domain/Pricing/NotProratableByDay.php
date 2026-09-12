<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use InvalidArgumentException;

/**
 * This plan's price is not a periodic fee, so no part of a period can be cut
 * from it.
 *
 * A metered or package price stores an amount like any other, and it is a
 * unit price: what the customer owes is decided by what they used, at the end
 * of the period. Treated as a monthly fee it produced a full month's credit
 * against a charge of a few forints — money out of the door for moving onto a
 * plan that never had a fee to begin with.
 *
 * Refused rather than approximated, and refused before anything is written:
 * changing onto a usage-priced plan mid-period is a real thing to want, and
 * it needs metering to answer honestly. That is a later packet; BACKLOG
 * carries it.
 */
final class NotProratableByDay extends InvalidArgumentException implements Unprocessable
{
    public function __construct(string $planVersionId, private readonly PricingModel $model)
    {
        parent::__construct(sprintf(
            'Plan version %s is priced %s, which is not a periodic fee and cannot be split by day.',
            $planVersionId,
            $model->value,
        ));
    }

    public function problemType(): string
    {
        return 'not-proratable-by-day';
    }

    /**
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return ['pricing_model' => $this->model->value];
    }
}
