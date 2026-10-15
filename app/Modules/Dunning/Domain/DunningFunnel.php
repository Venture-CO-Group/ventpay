<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

/**
 * What became of the dunning processes that STARTED inside a window.
 *
 * Counts only, and states as they are NOW — a cohort view: of the processes
 * that began in the window, how many have since been recovered, are still
 * running, or ran out of road. `retried` is the ones that had at least one
 * attempt row, which is what separates "entered dunning" from "dunning
 * actually tried to collect".
 */
final readonly class DunningFunnel
{
    public function __construct(
        public int $entered,
        public int $retried,
        public int $recovered,
        public int $inProgress,
        public int $exhausted,
        public int $stopped,
    ) {}

    /**
     * Whole percent of the cohort that was recovered, or null for an empty
     * cohort (a rate of nothing is not zero). Integer arithmetic, half up.
     */
    public function recoveryPercent(): ?int
    {
        if ($this->entered === 0) {
            return null;
        }

        return intdiv($this->recovered * 200 + $this->entered, $this->entered * 2);
    }
}
