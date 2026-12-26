<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

use App\Modules\Platform\Domain\Money\Money;

/**
 * The period's net and gross total as the document computation states them.
 */
final readonly class PeriodFigures
{
    /**
     * @param  Money  $net  the TAX-FREE net; the lines as listed while a gross line's tax is undecided
     * @param  bool  $netDetermined  false only when a gross line's tax cannot be decided yet
     * @param  Money|null  $total  the gross the customer pays (net plus tax); null while the tax is undecided
     */
    public function __construct(
        public Money $net,
        public bool $netDetermined,
        public ?Money $total,
    ) {}
}
