<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Which world a command works in (ADR 0004). A command declares
 * `{--mode= : …}` in its signature and asks here.
 *
 * Two shapes. A SWEEP (billing, dunning, delivery) goes through every world
 * the deployment serves — test always, live once `PAYMENTS_LIVE` is on — or
 * the one `--mode` names. A single OPERATOR ACTION on a named record works in
 * one world: test by default while there is no other, and with live served
 * the operator must say which, because a document id does not say it.
 */
trait ChoosesMode
{
    /** @return list<Mode> */
    protected function modesToSweep(): array
    {
        $named = $this->namedMode();

        // A sweep WRITES (bills, retries, books): the live world only while
        // real money may move, named or not (ADR 0004 §10, U2b review).
        if ($named !== null && $named->isLive() && ! $this->paymentsLive()) {
            throw LiveModeUnavailable::make();
        }

        return $named === null ? Mode::served($this->paymentsLive()) : [$named];
    }

    /**
     * Every world, whatever the switch says: for work that delivers what was
     * already written. Turning live payments off must not strand the live
     * deliveries queued before it.
     *
     * @return list<Mode>
     */
    protected function modesToDrain(): array
    {
        $named = $this->namedMode();

        return $named === null ? Mode::cases() : [$named];
    }

    protected function chosenMode(): Mode
    {
        $named = $this->namedMode();

        if ($named === null) {
            if ($this->paymentsLive()) {
                throw new InvalidArgumentException('Live payments are on: say which world with --mode=test or --mode=live.');
            }

            return Mode::Test;
        }

        if ($named->isLive() && ! $this->paymentsLive()) {
            throw LiveModeUnavailable::make();
        }

        return $named;
    }

    /** "alpha", or "alpha (live)": the test world reads as it always did. */
    protected function inMode(string $label, Mode $mode): string
    {
        return $mode->isLive() ? $label.' (live)' : $label;
    }

    private function namedMode(): ?Mode
    {
        $value = $this->option('mode');

        if ($value === null || $value === '') {
            return null;
        }

        return Mode::tryFrom((string) $value)
            ?? throw new InvalidArgumentException("--mode must be 'test' or 'live', not '{$value}'.");
    }

    private function paymentsLive(): bool
    {
        return Config::get('ventpay.live.payments') === true;
    }
}
