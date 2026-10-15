<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Outbox;

/**
 * An outbox event on the alarm list (`ventpay.outbox.alarms`) was recorded:
 * somebody has a question to answer. Dispatched by the outbox right where it
 * writes the log line, so any module can listen without the outbox knowing it
 * (the admin bell is the first).
 *
 * Carries the event's name and id only — the payload stays in the outbox. The
 * tenant and the mode are the ones bound when it is dispatched.
 */
final readonly class OutboxAlarmRaised
{
    public function __construct(
        public string $name,
        public string $outboxEventId,
    ) {}
}
