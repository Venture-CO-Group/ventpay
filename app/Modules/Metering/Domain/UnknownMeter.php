<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * Usage reported against a meter nobody defined.
 *
 * Accepted silently, such a report would sit in the table for ever and never
 * reach an invoice: no price refers to that key, so no line is ever made from
 * it. The reporter would believe they were being billed and would find out at
 * the end of the quarter. Refused loudly instead — a typo in a meter key is a
 * five-second fix while somebody is looking at the integration.
 */
final class UnknownMeter extends RuntimeException implements Unprocessable
{
    public function __construct(public readonly string $meterKey)
    {
        parent::__construct("No meter is defined for '{$meterKey}'.");
    }

    public function problemType(): string
    {
        return 'unknown-meter';
    }

    /**
     * The key the caller sent, echoed back.
     *
     * Theirs, not ours: a meter key is a name the integration chose, so
     * repeating it leaks nothing and is the one thing that makes the error
     * fixable without a support ticket.
     *
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return ['meter_key' => $this->meterKey];
    }
}
