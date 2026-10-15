<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Billing\Domain\Contracts\SearchDocuments;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Invoicing\Domain\Contracts\SearchFiscalDocuments;
use App\Modules\Payments\Domain\Contracts\SearchPayments;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/**
 * The admin search (ADR 0010): classify once, ask each module's Domain Query,
 * merge. Touches no other module's table.
 *
 * WHAT A ROLE SEES is what the list screens show it: customers are `support`
 * and above (personal data), payments and documents `finance` and above
 * (money). A `readonly` administrator searches and finds nothing — the same
 * door the lists have.
 *
 * Runs in one explicit transaction because `SET LOCAL statement_timeout`
 * only holds inside one. A query the timeout kills is reported as `timedOut`,
 * never as a 500 and never as a half result that looks complete.
 *
 * The caller has bound the tenant and mode; row level security is the scope.
 */
final readonly class SearchAggregator
{
    public const PER_TYPE = 5;

    public const TOTAL = 25;

    private const STATEMENT_TIMEOUT_SQLSTATE = '57014';

    public function __construct(
        private DatabaseManager $database,
        private SearchCustomers $customers,
        private SearchPayments $payments,
        private SearchDocuments $documents,
        private SearchFiscalDocuments $fiscal,
    ) {}

    /**
     * @return array{hits: list<SearchHit>, timedOut: bool}
     */
    public function search(SearchTerm $term, SsoIdentity $identity): array
    {
        $seesCustomers = AdminRole::named('support')->satisfiedBy($identity);
        $seesMoney = AdminRole::named('finance')->satisfiedBy($identity);

        if (! $seesCustomers) {
            return ['hits' => [], 'timedOut' => false];
        }

        try {
            /** @var list<SearchHit> $found */
            $found = $this->database->connection()->transaction(function () use ($term, $seesMoney): array {
                $this->database->connection()->statement("set local statement_timeout = '500ms'");

                $hits = $this->customers->search($term, self::PER_TYPE);
                $payments = $this->payments->search($term, self::PER_TYPE);

                // Payments and documents are money: a `support` role gets the
                // customer a card leads to, not the payment itself.
                $hits = array_merge($hits, array_values(array_filter(
                    $payments,
                    fn (SearchHit $hit): bool => $hit->type === 'customer' || $seesMoney,
                )));

                if ($seesMoney) {
                    $hits = array_merge($hits, $this->documents->search($term, self::PER_TYPE), $this->fiscal->search($term, self::PER_TYPE));
                }

                return $hits;
            });
        } catch (QueryException $e) {
            if ($e->getCode() !== self::STATEMENT_TIMEOUT_SQLSTATE) {
                throw $e;
            }

            return ['hits' => [], 'timedOut' => true];
        }

        return ['hits' => $this->merge($found), 'timedOut' => false];
    }

    /**
     * One hit per (type, id), at most PER_TYPE of a type and TOTAL overall,
     * in the order the sources found them.
     *
     * @param  list<SearchHit>  $hits
     * @return list<SearchHit>
     */
    private function merge(array $hits): array
    {
        $seen = [];
        $perType = [];
        $merged = [];

        foreach ($hits as $hit) {
            $key = $hit->type.':'.$hit->id;

            if (isset($seen[$key]) || ($perType[$hit->type] ?? 0) >= self::PER_TYPE) {
                continue;
            }

            $seen[$key] = true;
            $perType[$hit->type] = ($perType[$hit->type] ?? 0) + 1;
            $merged[] = $hit;

            if (count($merged) >= self::TOTAL) {
                break;
            }
        }

        return $merged;
    }
}
