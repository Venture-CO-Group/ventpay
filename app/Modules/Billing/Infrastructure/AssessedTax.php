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
        /** @var list<int> each line's NET; empty while no decision was taken (the lines stay as listed) */
        public array $lineNets = [],
    ) {}

    /**
     * @param  list<int>  $lineTaxes
     * @param  list<int>  $lineNets  the lines' amounts net of the tax inside them (M7.4); a line priced net is its own net
     */
    public static function decided(TaxDecision $decision, array $lineTaxes, array $lineNets): self
    {
        return new self($decision, null, $decision->taxAmount, $lineTaxes, $lineNets);
    }

    public static function review(string $reason, Money $subtotal): self
    {
        return new self(null, $reason, Money::zero($subtotal->currency), []);
    }

    /**
     * The line's net: what the document states for it. Without a decision the
     * line is left as it was listed — for a gross-priced line that is its gross,
     * parked with the document until the tax is decided.
     */
    public function lineNet(int $index, Money $listed): Money
    {
        if ($this->decision === null) {
            return $listed;
        }

        return Money::of($this->lineNets[$index] ?? throw new \LogicException("No net was computed for line {$index}."), $listed->currency);
    }

    /**
     * The document's net: the sum of its lines' nets; `$listed` (the sum of the
     * lines as listed) while the tax is undecided.
     */
    public function subtotal(Money $listed): Money
    {
        return $this->decision === null
            ? $listed
            : Money::of(array_sum($this->lineNets), $listed->currency);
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
