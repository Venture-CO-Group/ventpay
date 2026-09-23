<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Paging;

use InvalidArgumentException;

/**
 * The position in a list ordered by a monotonic sequence number.
 *
 * FOR THE APPEND-ONLY TRAILS, whose order is their `sequence` and not their
 * `created_at`: a request writes all its rows at one frozen clock reading, so
 * `(created_at, id)` would page one request's writes in random order — on the
 * screen whose one job is to say what happened in what order.
 * (`add_audit_log_sequence` tells the rest.)
 *
 * THE TOKEN IS THE DECIMAL NUMBER, not dressed up as anything opaque. It is
 * a position, not a secret — the sequence is global across tenants, and the
 * people who see these screens are the back office that already sees every
 * tenant (owner decision, 2026-09-22). What matters is that nothing but a
 * canonical positive integer that fits a bigint gets through; it is then
 * bound as an integer, so Postgres never casts a string a stranger wrote.
 */
final readonly class SequenceCursor
{
    private function __construct(public int $sequence) {}

    public static function at(int $sequence): self
    {
        if ($sequence < 1) {
            throw new InvalidArgumentException('A sequence cursor needs a positive sequence number.');
        }

        return new self($sequence);
    }

    public static function decode(?string $token): ?self
    {
        // Canonical digits only: no sign, no leading zero, no whitespace, no
        // exponent — and at most nineteen of them, which is where a bigint
        // ends. `filter_var` would accept '+5' and ' 5'; a cursor has one
        // spelling.
        if ($token === null || preg_match('/\A[1-9][0-9]{0,18}\z/', $token) !== 1) {
            return null;
        }

        $sequence = filter_var($token, FILTER_VALIDATE_INT);

        // Nineteen digits can still exceed PHP_INT_MAX (9 223 372 036 854 775 807).
        if ($sequence === false || (string) $sequence !== $token) {
            return null;
        }

        return new self($sequence);
    }

    public function encode(): string
    {
        return (string) $this->sequence;
    }
}
