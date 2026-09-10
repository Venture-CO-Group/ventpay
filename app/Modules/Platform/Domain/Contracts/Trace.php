<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * One identifier per request or job, so a log line, an audit row, an outbox
 * event and the caller's error report can be lined up afterwards.
 *
 * A Domain contract rather than an HTTP helper: the audit trail and the outbox
 * need it, and Infrastructure must not reach into the Http layer to get it.
 */
interface Trace
{
    public function id(): string;

    /**
     * Begins a new trace. Called once per request and once per job — a trace
     * that survives into the next request makes two unrelated failures look
     * like one.
     */
    public function start(): string;
}
