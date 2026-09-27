<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use RuntimeException;

/**
 * The event is meant to be booked, and cannot be.
 *
 * Deliberately not the same as "this event is not a ledger event" — that
 * answer is null, and most domain events are not. This is the other case: the
 * mapping table names this event, and what arrived cannot be turned into an
 * entry. A missing amount read as zero, a currency guessed at, an unbalanced
 * table taken on trust — each of those produces an entry that balances and
 * states something false, which is worse than no entry at all.
 */
final class UnmappedLedgerEvent extends RuntimeException
{
    public static function missingField(string $event, string $field): self
    {
        return new self(
            "The ledger mapping for '{$event}' needs '{$field}', and the event does not carry it. "
            .'Reading it as zero would book a balanced entry that says something untrue.'
        );
    }

    public static function unknownCurrency(string $event, string $code): self
    {
        return new self("Event '{$event}' carries currency '{$code}', which the registry does not know.");
    }

    public static function unbalanced(string $event, string $debits, string $credits): self
    {
        return new self(
            "The ledger mapping for '{$event}' does not balance: debits {$debits}, credits {$credits}. "
            .'The mapping table is wrong; the database would refuse this too, with a constraint name instead of this sentence.'
        );
    }

    public static function notAnAmount(string $event, string $field, string $type): self
    {
        return new self(
            "Event '{$event}' carries '{$field}' as {$type}, and a ledger amount is an integer of minor units. "
            .'Cast, a null would read as zero and a fraction would be truncated — both of them balanced, and both untrue.'
        );
    }

    public static function malformedMapping(string $event): self
    {
        return new self(
            "The ledger mapping for '{$event}' is not a mapping: it needs a description and a list of lines."
        );
    }

    public static function unknownRole(string $event, string $role): self
    {
        return new self("The ledger mapping for '{$event}' asks for amount role '{$role}', which no event provides.");
    }

    public static function unhandledScope(string $event, string $scope): self
    {
        return new self(
            "Event '{$event}' carries ledger_scope '{$scope}', and its mapping does not step aside for it. "
            .'Booking it as usual would state something untrue about a document another event books.'
        );
    }

    public static function malformedScope(string $event, string $type): self
    {
        return new self("Event '{$event}' carries ledger_scope as {$type}; a scope is a name, and an unreadable one is not a reason to book as usual.");
    }
}
