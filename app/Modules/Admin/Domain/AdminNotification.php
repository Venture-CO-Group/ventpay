<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use Carbon\CarbonImmutable;

/**
 * What the bell shows: which alarm (an outbox event name), when, and whether
 * it was seen. The words are the screen's, never stored.
 */
final readonly class AdminNotification
{
    public function __construct(
        public string $id,
        public string $kind,
        public CarbonImmutable $at,
        public bool $read,
    ) {}
}
