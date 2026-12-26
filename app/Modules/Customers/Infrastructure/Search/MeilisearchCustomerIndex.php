<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure\Search;

use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Customers\Domain\Search\CustomerSearchCandidate;
use App\Modules\Customers\Domain\Search\SearchIndexMissing;
use App\Modules\Customers\Domain\Search\SearchIndexUnavailable;
use App\Modules\Platform\Domain\Search\SearchTerm;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Meilisearch over its REST API (M7.1, ADR 0013).
 *
 * ISOLATION, in the order it bites:
 *
 * 1. ONE INDEX PER TENANT AND WORLD. The uid is built here, from the tenant
 *    and mode the caller passes — which are the bound context's, never a
 *    request's — so a query cannot name another tenant's index: there is no
 *    parameter to name it with.
 * 2. A MANDATORY FILTER on `tenant_id` and `livemode`, built here and sent
 *    with every search, in the same index that already holds only that
 *    tenant's world. The index and the filter would both have to be wrong.
 * 3. EACH HIT IS CHECKED against the tenant and world once more before it is
 *    returned.
 * 4. The caller reads every hit back through row level security
 *    (`MeilisearchSearchCustomers`), which is the boundary that never
 *    depended on this class.
 *
 * The key is the master key, from the environment only. A tenant token
 * (signed search rules) was weighed and not used: the server is the only
 * caller, so a token would sign a request the same server already builds —
 * see ADR 0013.
 *
 * No query text and no document is ever logged or put in an exception
 * message here.
 */
final class MeilisearchCustomerIndex implements CustomerSearchIndex
{
    private const SETTINGS_TTL_SECONDS = 3600;

    public function enabled(): bool
    {
        return Config::get('ventpay.search.driver') === 'meilisearch'
            && $this->host() !== ''
            && $this->key() !== '';
    }

    public function put(string $tenantId, Mode $mode, array $documents): ?int
    {
        if ($documents === []) {
            return null;
        }

        $uid = $this->uid($tenantId, $mode);
        $this->ensure($uid);

        $last = null;

        foreach (array_chunk($documents, max(1, (int) Config::get('ventpay.search.meilisearch.batch', 200))) as $chunk) {
            $rows = [];

            foreach ($chunk as $document) {
                // A document for another tenant or world never reaches this index.
                if ($document->tenantId !== $tenantId || $document->mode !== $mode) {
                    throw new InvalidArgumentException('A search document was offered to another tenant\'s or world\'s index.');
                }

                $rows[] = $document->toArray();
            }

            $task = $this->send('POST', "/indexes/{$uid}/documents", $rows)->json('taskUid');
            $last = is_int($task) ? $task : $last;
        }

        return $last;
    }

    public function awaitTask(int $taskUid): void
    {
        $pollMs = max(0, (int) Config::get('ventpay.search.meilisearch.task_poll_ms', 250));
        $attempts = max(1, (int) ceil(((float) Config::get('ventpay.search.meilisearch.task_wait_seconds', 30)) * 1000 / max(1, $pollMs)));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $status = (string) $this->send('GET', "/tasks/{$taskUid}")->json('status', '');

            if ($status === 'succeeded') {
                return;
            }

            // The status only: a failed task's error can quote the document.
            if ($status === 'failed' || $status === 'canceled') {
                throw new SearchIndexUnavailable("A search index task ended as {$status}.");
            }

            if ($attempt < $attempts) {
                Sleep::usleep($pollMs * 1000);
            }
        }

        throw new SearchIndexUnavailable('A search index task did not finish in time.');
    }

    public function remove(string $tenantId, Mode $mode, string $customerId): void
    {
        if (! Str::isUuid($customerId)) {
            return;
        }

        // 404: no such index or document — already gone, which is the goal.
        $this->send('DELETE', '/indexes/'.$this->uid($tenantId, $mode).'/documents/'.$customerId, null, tolerate: [404]);
    }

    public function search(string $tenantId, Mode $mode, SearchTerm $term, int $limit): array
    {
        $filter = [
            'tenant_id = "'.$this->uuid($tenantId).'"',
            'livemode = '.($mode->isLive() ? 'true' : 'false'),
        ];

        if ($term->is(SearchTerm::KIND_LAST_FOUR)) {
            // Digits only ever reach the index as a filter on the four stored
            // digits, never as text to match.
            $filter[] = 'card_last_fours = "'.$term->raw.'"';
            $q = '';
        } else {
            $q = $term->raw;
        }

        $response = $this->send('POST', '/indexes/'.$this->uid($tenantId, $mode).'/search', [
            'q' => $q,
            'filter' => $filter,
            'limit' => max(1, min(50, $limit * 2)),
            'attributesToRetrieve' => ['id', 'tenant_id', 'livemode', 'cards'],
        ], tolerate: [404]);

        if ($response->status() === 404) {
            // No index yet (a tenant nothing was indexed for, or a lost index): not "no
            // customers". Postgres answers; it is not a sign the service is down.
            throw new SearchIndexMissing('The search index does not exist yet.');
        }

        $candidates = [];

        foreach ((array) $response->json('hits', []) as $hit) {
            if (! is_array($hit) || ! isset($hit['id']) || ! is_string($hit['id'])) {
                continue;
            }

            // Belt and braces: a hit that does not carry this tenant and
            // world is not this search's, whatever the index said.
            if (($hit['tenant_id'] ?? null) !== $tenantId || ($hit['livemode'] ?? null) !== $mode->isLive()) {
                continue;
            }

            $candidates[] = new CustomerSearchCandidate($hit['id'], $term->is(SearchTerm::KIND_LAST_FOUR) ? $this->cardLabel($hit, $term->raw) : null);
        }

        return array_slice($candidates, 0, $limit);
    }

    public function indexedIds(string $tenantId, Mode $mode): array
    {
        $uid = $this->uid($tenantId, $mode);
        $ids = [];
        $offset = 0;

        do {
            $response = $this->send('POST', "/indexes/{$uid}/documents/fetch", ['fields' => ['id'], 'limit' => 1000, 'offset' => $offset], tolerate: [404]);

            if ($response->status() === 404) {
                return [];
            }

            $results = (array) $response->json('results', []);

            foreach ($results as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)) {
                    $ids[] = $row['id'];
                }
            }

            $offset += 1000;
            $total = (int) $response->json('total', 0);
        } while ($results !== [] && $offset < $total);

        return $ids;
    }

    /**
     * The index name: `<prefix>-customers-<tenant uuid>-<test|live>`.
     */
    public function uid(string $tenantId, Mode $mode): string
    {
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) Config::get('ventpay.search.meilisearch.index_prefix', 'ventpay')) ?: 'ventpay';

        return $prefix.'-customers-'.$this->uuid($tenantId).'-'.$mode->value;
    }

    /**
     * @param  array<string, mixed>  $hit
     */
    private function cardLabel(array $hit, string $lastFour): ?string
    {
        foreach ((array) ($hit['cards'] ?? []) as $card) {
            if (is_array($card) && ($card['last_four'] ?? null) === $lastFour) {
                return trim((string) ($card['brand'] ?? '').' •••• '.$lastFour);
            }
        }

        return null;
    }

    private function uuid(string $tenantId): string
    {
        // The id goes into a URL path and a filter: only a uuid may.
        if (! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('A search index is named by a tenant uuid.');
        }

        return strtolower($tenantId);
    }

    /**
     * The index exists and knows its attributes. Creating an index that is
     * there already is answered 202 and fails as a task, harmlessly; the
     * settings call is idempotent. Remembered for an hour, so one document
     * costs one request, not three.
     */
    private function ensure(string $uid): void
    {
        $cacheKey = 'search.index-ready.'.$uid;

        if (Cache::has($cacheKey)) {
            return;
        }

        $this->send('POST', '/indexes', ['uid' => $uid, 'primaryKey' => 'id']);
        $this->send('PATCH', "/indexes/{$uid}/settings", [
            'searchableAttributes' => ['name', 'email', 'external_ref'],
            'filterableAttributes' => ['tenant_id', 'livemode', 'card_last_fours'],
            'displayedAttributes' => ['id', 'tenant_id', 'livemode', 'cards'],
            // A mistyped e-mail address or reference is a different one.
            'typoTolerance' => ['disableOnAttributes' => ['email', 'external_ref']],
        ]);

        Cache::put($cacheKey, true, self::SETTINGS_TTL_SECONDS);
    }

    /**
     * @param  array<array-key, mixed>|null  $body
     * @param  list<int>  $tolerate  statuses that are an answer, not a failure
     */
    private function send(string $method, string $path, ?array $body = null, array $tolerate = []): Response
    {
        try {
            $response = $this->client()->send($method, $path, $body === null ? [] : ['json' => $body]);
        } catch (Throwable $e) {
            // The class only: the message of a transport error can carry the
            // URL, and a body is never in it, but there is nothing here worth
            // the risk of being wrong.
            throw new SearchIndexUnavailable('The search index could not be reached ('.$e::class.').', 0, null);
        }

        if ($response->failed() && ! in_array($response->status(), $tolerate, true)) {
            throw new SearchIndexUnavailable('The search index answered '.$response->status().'.');
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->host(), '/'))
            ->withToken($this->key())
            ->acceptJson()
            ->timeout((float) Config::get('ventpay.search.meilisearch.timeout', 1.5))
            ->connectTimeout(1.0);
    }

    private function host(): string
    {
        return (string) Config::get('ventpay.search.meilisearch.host', '');
    }

    private function key(): string
    {
        return (string) Config::get('ventpay.search.meilisearch.key', '');
    }
}
