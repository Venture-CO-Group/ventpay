<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

/**
 * What one scheduled attempt did — the `dunning_attempts_outcome_allowed`
 * CHECK's values, tied to it by a contract test.
 */
enum DunningAttemptOutcome: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** No card on file: recorded, and not one of the customer's chances. */
    case Skipped = 'skipped';
    /** Our side broke: retried, and not one of the customer's chances either. */
    case Deferred = 'deferred';
    /** A credit note stood beside an in-flight payment. */
    case Conflicted = 'conflicted';
    /** The gateway account takes no new charges (HUMAN-QUEUE #71 b): held, no rung spent. */
    case Paused = 'paused';
}
