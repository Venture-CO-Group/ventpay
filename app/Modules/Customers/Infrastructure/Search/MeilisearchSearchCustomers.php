<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure\Search;

use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Customers\Domain\Search\SearchIndexMissing;
use App\Modules\Customers\Domain\Search\SearchIndexUnavailable;
use App\Modules\Customers\Infrastructure\DatabaseSearchCustomers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use App\Support\Security\LuhnCardNumber;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The customer search answered by Meilisearch (M7.1, ADR 0013), with the
 * Postgres search as the floor under it.
 *
 * The index only FINDS: it returns customer ids. Everything shown comes from
 * a read through the bound connection, so row level security and
 * `forgotten_at` have the last word — a customer the index should not have
 * returned (another tenant, the other world, forgotten a moment ago and not
 * yet removed) is dropped here, not trusted away.
 *
 * Postgres answers instead when: the term is an exact id (a primary-key
 * lookup, nothing for an index to add), no tenant is bound, or the index does
 * not answer in time.
 */
final readonly class MeilisearchSearchCustomers implements SearchCustomers
{
    /** Open for this long after a failure. Shared through the cache, so every worker backs off together. */
    private const BREAKER = 'search.breaker.meilisearch';

    private const BREAKER_SECONDS = 30;

    public function __construct(
        private CustomerSearchIndex $index,
        private DatabaseSearchCustomers $fallback,
        private TenantContext $tenants,
        private DatabaseManager $database,
    ) {}

    public function search(SearchTerm $term, int $limit): array
    {
        // A card number typed into the palette does not leave the system —
        // not to Meilisearch, and it finds nothing in Postgres either.
        // Anywhere in the text, not only as the whole of it.
        if (LuhnCardNumber::isValid($term->raw) || LuhnCardNumber::maskValid($term->raw) !== $term->raw) {
            return [];
        }

        // After a failure the index is not asked again for a while: every
        // keystroke would otherwise wait out the timeout before Postgres answers.
        if ($term->is(SearchTerm::KIND_UUID) || ! $this->tenants->has() || Cache::has(self::BREAKER)) {
            return $this->fallback->search($term, $limit);
        }

        try {
            $candidates = $this->index->search($this->tenants->id(), $this->tenants->mode(), $term, $limit);
        } catch (SearchIndexUnavailable $e) {
            // The class and nothing else: never the query.
            if ($e instanceof SearchIndexMissing) {
                // A tenant with no customers has no index: a state, not a fault. It must not
                // send every other tenant to Postgres, and it is not a warning.
                Log::debug('The tenant has no search index yet; the Postgres search answers instead.', ['exception' => $e::class]);
            } else {
                Log::warning('The search index did not answer; the Postgres search answers instead.', ['exception' => $e::class]);
                Cache::put(self::BREAKER, true, self::BREAKER_SECONDS);
            }

            return $this->fallback->search($term, $limit);
        }

        if ($candidates === []) {
            return [];
        }

        // Under row level security: the tenant and the world are the
        // connection's, whatever the index returned.
        $rows = $this->database->connection()->table('customers')
            ->select(['id', 'name', 'email'])
            ->whereIn('id', array_map(fn ($candidate): string => $candidate->id, $candidates))
            ->whereNull('forgotten_at')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->id);

        $hits = [];

        foreach ($candidates as $candidate) {
            $row = $rows->get($candidate->id);

            if ($row === null) {
                continue;
            }

            $hits[] = $candidate->cardLabel !== null
                ? new SearchHit(type: 'customer', id: $candidate->id, label: $candidate->cardLabel)
                : new SearchHit(
                    type: 'customer',
                    id: $candidate->id,
                    label: (string) $row->name,
                    sublabel: $row->email === null ? null : (string) $row->email,
                );
        }

        return array_slice($hits, 0, $limit);
    }
}
