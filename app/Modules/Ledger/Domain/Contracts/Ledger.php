<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\PostedEntry;
use App\Modules\Platform\Domain\Money\Money;

/**
 * The one way into the ledger.
 *
 * Every entry goes through here, so the balance rule, the audit row and the
 * append-only guarantee have exactly one place to hold. Mapping a domain event
 * onto accounts is not this module's job — that arrives in M4, with golden
 * fixtures, and it will call this.
 */
interface Ledger
{
    public function post(JournalEntryDraft $draft): PostedEntry;

    /**
     * A manual entry needs two people: the one who made it and the one who
     * approved it, and they cannot be the same person (specifikáció 14.4).
     */
    public function postManual(JournalEntryDraft $draft, string $createdBy, string $approvedBy): PostedEntry;

    /**
     * A correction is a counter-entry, never an edit. The original stays
     * exactly as it was.
     */
    public function reverse(string $entryId, string $description): PostedEntry;

    public function balance(string $accountCode, ?string $currency = null): Money;

    public function balanceInHuf(string $accountCode): Money;

    /**
     * Whether the ledger may be treated as the official source. False until an
     * accountant has reviewed the chart of accounts (HUMAN-QUEUE #1), and every
     * report says so while it is.
     */
    public function isAuthoritative(): bool;
}
