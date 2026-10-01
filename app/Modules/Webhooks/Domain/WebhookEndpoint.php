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
        /**
         * The ONE family app this endpoint belongs to, e.g. `ventcookie`
         * (HUMAN-QUEUE #101). Null means unconfigured — every endpoint had
         * this behaviour before the filter existed, and it stays the
         * default: receive every subscribed event, `customer_ref` and all.
         *
         * Never the `<app-prefix>:<opaque-id>` pair itself — only the prefix
         * half, compared against a payload's `customer_ref` by
         * `HttpWebhookSender::fanOut()`, not by this class.
         */
        public ?string $customerRefPrefix = null,
    ) {}

    public function wants(string $eventName): bool
    {
        return in_array($eventName, $this->eventNames, true);
    }
}
