<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Invoicing\MismatchedFiscalDocument;
use App\Modules\Invoicing\Domain\Invoicing\StuckFiscalDocument;

/**
 * Whether this tenant's fiscal documents say what they should
 * (HUMAN-QUEUE #62 (a)(c)).
 *
 * A read model for `ventpay:check-fiscal`, and nothing else: it answers two
 * questions a person has to be told about every day until they act, and one
 * that is merely informational. Behind a contract, like every other cross-
 * cutting read in this codebase, so the console command never learns the
 * table's name.
 */
interface FiscalHealth
{
    /**
     * `failed` or `abandoned` documents of any kind, and `pending` ones older
     * than `$pendingAfterHours` — every one of them, every day, until a person
     * resolves the row. A one-time log at the moment a document is abandoned
     * already exists; this is what makes the alarm persistent rather than a
     * single line that scrolls away.
     *
     * @return list<StuckFiscalDocument>
     */
    public function stuck(int $pendingAfterHours): array;

    /**
     * `issued` documents whose reported total disagrees with what ventPay
     * asked for. ventPay's own figure is the source of truth; this exists to
     * catch the day it and the invoicer's own account of what it issued stop
     * agreeing.
     *
     * @return list<MismatchedFiscalDocument>
     */
    public function mismatched(): array;

    /**
     * `issued` documents that stated an expected total but whose invoicer
     * never reported one back — informational, not a failure: it means
     * nothing was heard to compare against, not that the two disagree.
     */
    public function unreportedCount(): int;

    /**
     * `issued` documents with no expected total at all (HUMAN-QUEUE #62 (c)).
     *
     * Every document issued before the migration that added `expected_*`
     * falls here, permanently — there is no backfill, because the figures
     * would have to be recomputed from a billing document or a credit note
     * that may since have moved on, and a reconstructed "expectation" is not
     * the same fact as one recorded at the moment the request was actually
     * built. Informational, exactly like `unreportedCount()`: these rows are
     * invisible to `mismatched()`, and a person reading only that method's
     * count would believe every issued document had been checked when this
     * count says otherwise.
     */
    public function noExpectedAmountsCount(): int;
}
