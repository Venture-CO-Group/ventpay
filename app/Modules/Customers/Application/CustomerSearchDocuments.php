<?php

declare(strict_types=1);

namespace App\Modules\Customers\Application;

use App\Modules\Customers\Domain\Search\CustomerSearchDocument;
use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;

/**
 * Builds the search documents from Postgres, under the bound tenant and world
 * (M7.1). The one place a document is made, so what goes into the index is
 * decided once: a customer who was forgotten has no document, and a card is a
 * brand and its last four if it is still attached — never anything else.
 */
final readonly class CustomerSearchDocuments
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private PaymentMethodDirectory $cards,
    ) {}

    /**
     * Null when the customer is gone or forgotten: the caller removes it from
     * the index.
     */
    public function for(string $customerId): ?CustomerSearchDocument
    {
        $row = $this->database->connection()->table('customers')
            ->select(['id', 'name', 'email', 'external_ref'])
            ->where('id', $customerId)
            ->whereNull('forgotten_at')
            ->first();

        return $row === null ? null : $this->document($row);
    }

    /**
     * Every live customer of the bound tenant and world, a page at a time.
     * A reindex is an operator's batch: one directory read per customer is
     * the price of asking the Payments module rather than its table.
     *
     * @return \Generator<int, list<CustomerSearchDocument>>
     */
    public function all(int $pageSize): \Generator
    {
        $after = null;

        while (true) {
            $query = $this->database->connection()->table('customers')
                ->select(['id', 'name', 'email', 'external_ref'])
                ->whereNull('forgotten_at')
                ->orderBy('id')
                ->limit($pageSize);

            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            $rows = $query->get();

            if ($rows->isEmpty()) {
                return;
            }

            yield $rows->map(fn (object $row): CustomerSearchDocument => $this->document($row))->all();

            $after = (string) $rows->last()->id;
        }
    }

    /**
     * Of these ids, the ones that are customers now and not forgotten — read
     * from Postgres at THIS moment. A reindex sweeps with it AFTER its writes,
     * so a customer forgotten while the writes were in flight is not kept by a
     * list taken before them.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function stillLive(array $ids): array
    {
        $live = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->database->connection()->table('customers')->whereIn('id', $chunk)->whereNull('forgotten_at')->pluck('id') as $id) {
                $live[] = (string) $id;
            }
        }

        return $live;
    }

    private function document(object $row): CustomerSearchDocument
    {
        $cards = [];

        foreach ($this->cards->of((string) $row->id) as $method) {
            if ($method->detachedAt === null && $method->lastFour !== null && preg_match('/^\d{4}$/', $method->lastFour) === 1) {
                $cards[] = ['brand' => $method->brand, 'last_four' => $method->lastFour];
            }
        }

        return new CustomerSearchDocument(
            id: (string) $row->id,
            tenantId: $this->tenants->id(),
            mode: $this->tenants->mode(),
            name: (string) $row->name,
            email: $row->email === null ? null : (string) $row->email,
            externalRef: $row->external_ref === null ? null : (string) $row->external_ref,
            cards: $cards,
        );
    }
}
