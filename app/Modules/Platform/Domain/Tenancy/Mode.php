<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

/**
 * Test or live — which world a row and a request belong to (ADR 0004).
 *
 * Not the live switches: `PAYMENTS_LIVE` says whether real money may move at
 * all; the mode says which data a reader sees and a writer writes. A
 * deployment with payments off has only the test world to work in.
 */
enum Mode: string
{
    case Test = 'test';
    case Live = 'live';

    public static function fromLivemode(bool $livemode): self
    {
        return $livemode ? self::Live : self::Test;
    }

    /**
     * The worlds a scheduled run works through: test always, live only once
     * real money may move (ADR 0004 §7). The switch is the caller's to read —
     * the domain does not know configuration.
     *
     * @return list<self>
     */
    public static function served(bool $paymentsLive): array
    {
        return $paymentsLive ? [self::Test, self::Live] : [self::Test];
    }

    public function isLive(): bool
    {
        return $this === self::Live;
    }
}
