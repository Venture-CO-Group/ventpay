<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\TaxDecision;

/**
 * What `DocumentTax` concluded: a decision and its split across the lines, or
 * a reason a person has to look — never both, never neither.
 */
final readonly class AssessedTax
{
    /**
     * @param  list<int>  $lineTaxes
     */
    private function __construct(
        public ?TaxDecision $decision,
        public ?string $reviewReason,
        public Money $tax,
        public array $lineTaxes,
    ) {}

    /**
     * @param  list<int>  $lineTaxes
     */
    public static function decided(TaxDecision $decision, array $lineTaxes): self
    {
        return new self($decision, null, $decision->taxAmount, $lineTaxes);
    }

    public static function review(string $reason, Money $subtotal): self
    {
        return new self(null, $reason, Money::zero($subtotal->currency), []);
    }

    public function lineTax(int $index): int
    {
        if ($this->decision === null) {
            return 0;
        }

        // A decided document whose split does not cover a line is a bug, and
        // a silent zero would leave the lines disagreeing with the head.
        return $this->lineTaxes[$index] ?? throw new \LogicException("No tax share was computed for line {$index}.");
    }
}
