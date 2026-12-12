<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * The charge is outside what the guest agreed to: another purpose, more than
 * the ceiling, another currency, more charges in a day than it allows
 * (`reason: daily_charges`, HUMAN-QUEUE #161), or too many declined attempts
 * today (`reason: failed_attempts`, HUMAN-QUEUE #168) (ADR 0012 14. (a), 7.).
 */
final class MandateExceeded extends DomainException implements Unprocessable
{
    private ?string $reason = null;

    public static function make(): self
    {
        return new self('The charge is outside the guest\'s mandate.');
    }

    /** The mandate's own daily charge count is used up (#161). */
    public static function dailyCharges(): self
    {
        $e = new self('The mandate allows no more charges today.');
        $e->reason = 'daily_charges';

        return $e;
    }

    /** Today's declined attempts on the mandate reached the cap (#168). */
    public static function failedAttempts(): self
    {
        $e = new self('Too many declined attempts on the mandate today.');
        $e->reason = 'failed_attempts';

        return $e;
    }

    public function problemType(): string
    {
        return 'mandate-exceeded';
    }

    public function problemParameters(): array
    {
        return $this->reason === null ? [] : ['reason' => $this->reason];
    }
}
