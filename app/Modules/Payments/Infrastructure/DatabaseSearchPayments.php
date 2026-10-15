<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\SearchPayments;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Database\DatabaseManager;

/**
 * The gateway reference is compared WITH THE STORED VALUE, no pattern
 * recognition (ADR 0010): whatever a PSP's id looks like stays in the adapter.
 * A hit never carries it back out — the label is the payment's own id.
 *
 * A card's last four find the CUSTOMER (the screen that shows the card); the
 * hit says brand and last four, nothing else about the card.
 */
final readonly class DatabaseSearchPayments implements SearchPayments
{
    public function __construct(private DatabaseManager $database) {}

    public function search(SearchTerm $term, int $limit): array
    {
        return match ($term->kind) {
            SearchTerm::KIND_UUID => $this->payments($term, $limit, byId: true),
            SearchTerm::KIND_LAST_FOUR => $this->cards($term, $limit),
            SearchTerm::KIND_TEXT => $this->payments($term, $limit, byId: false),
            default => [],
        };
    }

    /**
     * @return list<SearchHit>
     */
    private function payments(SearchTerm $term, int $limit, bool $byId): array
    {
        $query = $this->database->connection()->table('payments')->select(['id', 'state', 'created_at']);

        $byId ? $query->where('id', $term->lower()) : $query->where('gateway_reference', $term->raw);

        return $query->orderByDesc('created_at')->orderBy('id')->limit($limit)->get()
            ->map(fn (object $row): SearchHit => new SearchHit(
                type: 'payment',
                id: (string) $row->id,
                label: (string) $row->id,
                sublabel: (string) $row->state,
            ))
            ->all();
    }

    /**
     * @return list<SearchHit>
     */
    private function cards(SearchTerm $term, int $limit): array
    {
        return $this->database->connection()->table('payment_methods')
            ->select(['customer_id', 'brand', 'last_four'])
            ->where('last_four', $term->raw)
            ->whereNull('detached_at')
            ->orderByDesc('created_at')->orderBy('id')
            ->limit($limit)->get()
            ->map(fn (object $row): SearchHit => new SearchHit(
                type: 'customer',
                id: (string) $row->customer_id,
                label: trim(((string) $row->brand).' •••• '.((string) $row->last_four)),
            ))
            ->all();
    }
}
