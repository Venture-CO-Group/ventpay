<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * ventPay's own figure disagrees with what the invoicer says it issued
 * (HUMAN-QUEUE #62 (c)).
 *
 * Both numbers are carried, in minor units, and neither is silently preferred
 * here: ventPay's is the source of truth (the owner's decision this class
 * exists to enforce), but the ALARM has to show both, because the person who
 * resolves it needs to see what the provider actually said.
 *
 * NET RIDES ALONGSIDE GROSS, and the gross agreeing is not enough on its own:
 * the actual worry #62 (c) exists for is the apportioned VAT drifting by a
 * minor unit while the gross happens to still add up — two different splits
 * of the same total, which a gross-only comparison cannot see at all.
 *
 * BOTH reported AND expected gross are nullable: a total the answer carried
 * but this adapter could not read leaves the parsed figure null even though
 * something real disagreed — see `$reportedUnreadable` below — and a row
 * reaching this class through the `reported_unreadable` branch alone (rather
 * than through a numeric disagreement) is not guaranteed to carry an expected
 * gross either. Net and gross, and expected and reported, all fail
 * independently of each other (`SzamlazzHuInvoicer::parseReportedTotal()`
 * parses one element at a time).
 *
 * Minor units and a currency code, not `Money`: both figures come from the
 * SAME row's single `amount_currency`, so they never disagree on currency by
 * construction — but this value object exists to report a comparison, not to
 * repeat one, and a `Money` here would invite exactly the kind of further
 * arithmetic (`minus()`, `equals()`) this class has no business doing.
 */
final readonly class MismatchedFiscalDocument
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public ?string $billingDocumentCreditId,
        public FiscalDocumentKind $kind,
        public ?int $expectedGrossMinor,
        public ?int $reportedGrossMinor,
        public ?int $expectedNetMinor,
        public ?int $reportedNetMinor,
        public string $currency,
        /**
         * The invoicer's answer carried a total in a shape this adapter could
         * not read at all — never verified against a live provider (HUMAN-
         * QUEUE #51), and alarmed on regardless: "we cannot say whether it
         * agrees" is not the same fact as "nothing to compare", and reading
         * it as the latter would let a provider answer with garbage and have
         * the health check stay silent about it.
         */
        public bool $reportedUnreadable = false,
    ) {}
}
