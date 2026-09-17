<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use Illuminate\Support\Carbon;

/**
 * Where a family application wants to be told, and about what.
 */
final readonly class WebhookEndpoint
{
    /**
     * @param  list<string>  $eventNames
     */
    public function __construct(
        public string $id,
        public string $url,
        public array $eventNames,
        public int $secretVersion,
        public bool $active,
        public ?string $description = null,
        /**
         * When the key last changed, so the overlap window has a start. Null
         * for an endpoint that has never rotated.
         */
        public ?Carbon $rotatedAt = null,
    ) {}

    public function wants(string $eventName): bool
    {
        return in_array($eventName, $this->eventNames, true);
    }
}
