<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

final readonly class ProrationResult
{
    /**
     * @param  list<ProrationLine>  $lines
     */
    public function __construct(
        public array $lines,
        public Currency $currency,
    ) {}

    /**
     * What the change comes to, for a preview to show.
     *
     * A number for a human to read — never a line to put on a document. The
     * document needs both lines: a credit and a charge have different tax
     * points, and a correcting invoice has to reverse what it reverses.
     */
    public function net(): Money
    {
        $net = Money::zero($this->currency);

        foreach ($this->lines as $line) {
            $net = $net->plus($line->amount);
        }

        return $net;
    }
}
