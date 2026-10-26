<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Alerts;

/**
 * Something an operator has to look at (owner decision D3, 2026-10-26).
 *
 * Identifiers only — the alarm's name, the outbox row or the exception class
 * it points at, the tenant and the world — never a payload, a message or a
 * person: an alert mail is read in an inbox, forwarded and kept, and none of
 * that is a place for personal data or a secret.
 */
final readonly class OperatorAlert
{
    public const OUTBOX_ALARM = 'outbox_alarm';

    public const SCHEDULED_TASK_FAILED = 'scheduled_task_failed';

    public function __construct(
        public string $kind,
        public string $name,
        public ?string $reference = null,
        public ?string $tenantId = null,
        public ?string $mode = null,
    ) {}
}
