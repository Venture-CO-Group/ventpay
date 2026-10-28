<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * An open invitation to prove a fresh second factor at ventSSO for ONE bound
 * request (ADR 0005). The id travels in a URL; it grants nothing by itself —
 * only the person whose session it was opened for can complete it, and only
 * a verified ventSSO ID token satisfies it.
 */
final readonly class StepUpChallenge
{
    public function __construct(
        public string $id,
        /** ISO 8601, UTC: after this the challenge cannot be completed. */
        public string $expiresAt,
    ) {}

    /** Where the browser goes to complete it (a path on this site). */
    public function path(): string
    {
        return '/admin/step-up/'.$this->id;
    }
}
