<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Audit;

use Illuminate\Support\Carbon;

/**
 * One recorded write: who, when, to what, and what changed.
 *
 * `actorId` is the pseudonymous ventSSO subject (specifikáció 21.4) —
 * `AuditActor::member()` refuses an e-mail address — and the country is a
 * country, never an address (the twelfth prohibition).
 */
final readonly class AuditEntry
{
    /**
     * @param  array<string, mixed>|null  $changes  already redacted
     */
    public function __construct(
        public string $id,
        public Carbon $at,
        public string $actorType,
        public ?string $actorId,
        public ?string $actorCountry,
        public string $action,
        public string $resourceType,
        public ?string $resourceId,
        public ?array $changes,
        public ?string $traceId,
    ) {}
}
