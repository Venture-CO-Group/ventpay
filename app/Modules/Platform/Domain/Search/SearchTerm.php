<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Search;

use Illuminate\Support\Str;

/**
 * What the operator typed, classified once (ADR 0010).
 *
 * The classification is deterministic and every branch has an index behind
 * it: a UUID is an exact id; exactly four digits are a card's last four; an
 * `@` makes an e-mail prefix; anything else is a name prefix and an exact
 * match on the references. `%x%` is never built — only `x%`, with the LIKE
 * wildcards in the input escaped so `%%` is two characters, not "everything".
 */
final readonly class SearchTerm
{
    public const MIN_LENGTH = 2;

    public const KIND_UUID = 'uuid';

    public const KIND_LAST_FOUR = 'last_four';

    public const KIND_EMAIL = 'email';

    public const KIND_TEXT = 'text';

    private function __construct(
        public string $raw,
        public string $kind,
    ) {}

    /**
     * Null when the input is too short to search for (or not text at all).
     */
    public static function parse(mixed $input): ?self
    {
        if (! is_string($input)) {
            return null;
        }

        $raw = trim($input);

        if (mb_strlen($raw) < self::MIN_LENGTH || mb_strlen($raw) > 100) {
            return null;
        }

        $kind = match (true) {
            Str::isUuid($raw) => self::KIND_UUID,
            preg_match('/^\d{4}$/', $raw) === 1 => self::KIND_LAST_FOUR,
            str_contains($raw, '@') => self::KIND_EMAIL,
            default => self::KIND_TEXT,
        };

        return new self($raw, $kind);
    }

    public function is(string $kind): bool
    {
        return $this->kind === $kind;
    }

    /**
     * Lower-cased, for `lower(col) like ?` against a `text_pattern_ops` index.
     * Postgres' `\` is the default LIKE escape.
     */
    public function lowerPrefixPattern(): string
    {
        return addcslashes(mb_strtolower($this->raw), '%_\\').'%';
    }

    public function lower(): string
    {
        return mb_strtolower($this->raw);
    }
}
