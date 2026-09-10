<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use stdClass;

/**
 * Cursor pagination, never offset.
 *
 * An offset shifts under you: a row inserted while a client walks pages makes
 * it see one twice or miss one entirely, and for a list of payments that is
 * not a cosmetic problem. A cursor names the last row seen, so the next page
 * starts exactly after it.
 *
 * @template TValue
 */
final readonly class CursorPage
{
    public const MAX_LIMIT = 200;

    /**
     * @param  Collection<int, TValue>  $items
     */
    private function __construct(
        public Collection $items,
        public ?string $nextCursor,
        public int $limit,
    ) {}

    /**
     * @param  Builder  $query  ordered by the cursor column already
     * @return self<stdClass>
     */
    public static function from(
        Builder $query,
        ?string $cursor,
        int $limit = 50,
        string $column = 'id',
    ): self {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('A page limit must be between 1 and '.self::MAX_LIMIT.'.');
        }

        if ($cursor !== null && $cursor !== '') {
            $query = $query->where($column, '>', $cursor);
        }

        // One extra row answers "is there a next page?" without a count query.
        $rows = $query->orderBy($column)->limit($limit + 1)->get();

        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit);

        $last = $items->last();

        return new self(
            items: $items->values(),
            nextCursor: $hasMore && is_object($last) ? (string) $last->{$column} : null,
            limit: $limit,
        );
    }

    /**
     * @return array{data: array<int, mixed>, next_cursor: string|null, limit: int}
     */
    public function toArray(): array
    {
        return [
            'data' => $this->items->all(),
            'next_cursor' => $this->nextCursor,
            'limit' => $this->limit,
        ];
    }
}
