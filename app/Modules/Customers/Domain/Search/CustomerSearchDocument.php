<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Search;

use App\Modules\Platform\Domain\Tenancy\Mode;
use InvalidArgumentException;

/**
 * What the search index knows about one customer (ADR 0013).
 *
 * The index lives outside row level security, so this class is the whole of
 * what may leave the database for it — and its shape is the safeguard. A card
 * enters as a brand and FOUR digits and as nothing else: there is no field
 * for a number, an expiry, a token or a country, so none can be added by
 * forgetting to leave one out. Anything but exactly four digits is refused
 * here, before it is a document.
 *
 * `tenantId` and `mode` ride in the document as well as in the name of the
 * index it goes to, so the filter every search carries has something to hold
 * against — and so a document that landed in the wrong index is visible.
 */
final readonly class CustomerSearchDocument
{
    /**
     * @param  list<array{brand: ?string, last_four: string}>  $cards  live (not detached) cards
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public Mode $mode,
        public string $name,
        public ?string $email,
        public ?string $externalRef,
        public array $cards = [],
    ) {
        foreach ($cards as $card) {
            if (preg_match('/^\d{4}$/', $card['last_four']) !== 1) {
                throw new InvalidArgumentException('A search document carries a card\'s last four digits, exactly four digits.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenantId,
            'livemode' => $this->mode->isLive(),
            'name' => $this->name,
            'email' => $this->email,
            'external_ref' => $this->externalRef,
            'card_last_fours' => array_values(array_unique(array_map(fn (array $card): string => $card['last_four'], $this->cards))),
            'cards' => array_map(fn (array $card): array => ['brand' => $card['brand'], 'last_four' => $card['last_four']], $this->cards),
        ];
    }
}
