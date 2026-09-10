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
 * it see one twice or miss one entirely, and for a list of payments that is not
 * a cosmetic problem. A cursor names the last row seen, so the next page starts
 * exactly after it.
 *
 * The cursor is a pair — the sort column and a unique tiebreak — because a sort
 * column alone is not enough. With six rows sharing a created_at and a limit of
 * three, `where created_at > $last` skips every row with that timestamp: the
 * walk returned three rows out of six and lost the rest in silence.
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
     * @param  Builder  $query  unordered; this applies the cursor's own order
     * @param  string  $column  the sort column
     * @param  string  $tiebreak  a unique column, so the order is total
     * @return self<stdClass>
     */
    public static function from(
        Builder $query,
        ?string $cursor = null,
        int $limit = 50,
        string $column = 'id',
        string $tiebreak = 'id',
    ): self {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('A page limit must be between 1 and '.self::MAX_LIMIT.'.');
        }

        $column = self::column($column);
        $tiebreak = self::column($tiebreak);

        if ($cursor !== null && $cursor !== '') {
            [$lastValue, $lastTiebreak] = self::decode($cursor);

            // Row comparison: everything ordered after the pair, and nothing
            // that shares the sort value gets skipped.
            $query = $query->whereRaw(
                '('.$column.', '.$tiebreak.') > (?, ?)',
                [$lastValue, $lastTiebreak]
            );
        }

        // One extra row answers "is there a next page?" without a count query.
        $rows = $query->orderBy($column)->orderBy($tiebreak)->limit($limit + 1)->get();

        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->values();

        $last = $items->last();

        return new self(
            items: $items,
            nextCursor: $hasMore && is_object($last)
                ? self::encode((string) $last->{$column}, (string) $last->{$tiebreak})
                : null,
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

    private static function encode(string $value, string $tiebreak): string
    {
        return rtrim(strtr(base64_encode($value."\0".$tiebreak), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function decode(string $cursor): array
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! str_contains($decoded, "\0")) {
            // A cursor is opaque to the caller, and a malformed one is a bad
            // request rather than a server error or a silently empty page.
            throw new InvalidArgumentException('The cursor is not usable.');
        }

        [$value, $tiebreak] = explode("\0", $decoded, 2);

        return [$value, $tiebreak];
    }

    /**
     * A column name reaches SQL as an identifier, which cannot be bound. Even
     * though Laravel quotes it, an unchecked name from a `?sort=` parameter
     * turns a typo into a 500 instead of a 400.
     */
    private static function column(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("'{$name}' is not a usable column name.");
        }

        return $name;
    }
}
