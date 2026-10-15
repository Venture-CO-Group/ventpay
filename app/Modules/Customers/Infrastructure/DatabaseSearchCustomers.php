<?php

declare(strict_types=1);

namespace App\Modules\Customers\Infrastructure;

use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * No tenant or mode predicate, as in `DatabaseCustomerBrowse`: the application
 * role runs under row level security. Every branch is an indexed prefix or
 * exact read (`customers_search_*`, the unique `external_ref`).
 */
final readonly class DatabaseSearchCustomers implements SearchCustomers
{
    public function __construct(private DatabaseManager $database) {}

    public function search(SearchTerm $term, int $limit): array
    {
        $query = $this->database->connection()->table('customers')
            ->select(['id', 'name', 'email'])
            ->whereNull('forgotten_at');

        $this->match($query, $term);

        if ($term->is(SearchTerm::KIND_LAST_FOUR)) {
            return [];
        }

        return $query->orderBy('name')->orderBy('id')->limit($limit)->get()
            ->map(fn (object $row): SearchHit => new SearchHit(
                type: 'customer',
                id: (string) $row->id,
                label: (string) $row->name,
                sublabel: $row->email === null ? null : (string) $row->email,
            ))
            ->all();
    }

    private function match(Builder $query, SearchTerm $term): void
    {
        match ($term->kind) {
            SearchTerm::KIND_UUID => $query->where('id', $term->lower()),
            SearchTerm::KIND_EMAIL => $query->whereRaw("lower(email) like ? escape '\\'", [$term->lowerPrefixPattern()]),
            SearchTerm::KIND_TEXT => $query->where(function (Builder $any) use ($term): void {
                $any->whereRaw("lower(name) like ? escape '\\'", [$term->lowerPrefixPattern()])
                    ->orWhereRaw("lower(email) like ? escape '\\'", [$term->lowerPrefixPattern()])
                    ->orWhere('external_ref', $term->raw);
            }),
            default => null,
        };
    }
}
