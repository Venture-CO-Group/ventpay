<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * A fiscal document nobody has moved on, and a person has to
 * (HUMAN-QUEUE #62 (a)).
 *
 * `failed` and `abandoned` are both terminal: the row does not move again on
 * its own, and `reopen()` is the only way back. A `pending` row past its own
 * age limit is the third case — not terminal by itself, but indistinguishable
 * from one without a check, because a week-old `pending` row looks exactly
 * like a minute-old one (`DatabaseFiscalIssuance`'s own words).
 *
 * `ventpay:check-fiscal` reports the SAME row every day until it is resolved:
 * a one-time log line at the moment of abandonment already exists
 * (`DatabaseFiscalIssuance::perform()`) and was not enough — this is the
 * repeat that makes "persistent" true rather than aspirational.
 */
final readonly class StuckFiscalDocument
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public ?string $billingDocumentCreditId,
        public FiscalDocumentKind $kind,
        public FiscalDocumentState $state,
        public int $attempts,
        public ?string $lastErrorCode,
    ) {}

    /**
     * Whether this is the "VAT taken back with no document" case: a
     * correction or a storno stuck on the row a credit note produced. An
     * ordinary invoice stuck the same way has no VAT reversal riding on it —
     * the supply is simply unbilled fiscally, which is bad enough without
     * being confused with the sharper failure.
     */
    public function isCreditDriven(): bool
    {
        return $this->billingDocumentCreditId !== null;
    }
}
