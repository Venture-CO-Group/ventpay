<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Outbox;

use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * A domain event on its way out.
 *
 * The name is the contract other modules and the family applications listen
 * for (`subscription.created`, `payment.succeeded`), and the payload is plain
 * data: no models, no closures, nothing that cannot survive a round trip
 * through the database.
 */
final readonly class OutboxEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $name,
        public array $payload,
        public ?string $id = null,
        public ?string $tenantId = null,
        /**
         * When the thing happened, as opposed to when it is delivered.
         *
         * The relay fills this in from the row it publishes, so a consumer
         * that cares about the moment — the ledger, whose currency conversion
         * is dated — does not have to fall back on "now". After an outage that
         * difference is days, and days are a different exchange rate.
         */
        public ?string $occurredAt = null,
        /**
         * The world the event happened in (ADR 0004). The relay fills it from
         * the row, as it does the tenant; a producer leaves it null — the
         * row takes the bound mode from the session.
         */
        public ?Mode $mode = null,
    ) {}
}
