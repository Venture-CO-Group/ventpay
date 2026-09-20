<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;

/** A partial refund or a data fix — never a full reversal (spec 13.3). */
final readonly class CorrectionRequest
{
    public function __construct(
        /** The fiscal number of the invoice being corrected — the provider's, not ours. */
        public string $number,
        public string $reason,
        /**
         * How much is taken OFF the original, gross and positive.
         *
         * Named `correctedTotal` before, which read as "what the invoice now
         * says" — and the two are different numbers on the same document. A
         * correction line goes out negative, so the ambiguity was one sign
         * away from a document claiming the opposite of the truth. The
         * adapter negates it; the caller states an amount to give back.
         */
        public Money $correctedAmount,
        /**
         * The buyer, because a correction is a document in its own right and
         * the provider requires one. Read from the same frozen billing
         * document the original was built from, so the two agree by
         * construction.
         */
        public string $buyerName,
        /** Y-m-d; the provider's own dictionary is the adapter's problem. */
        public string $fulfilmentDate,
        /** Our billing document, so a query-back can find this by our name for it. */
        public string $documentReference,
        /**
         * Two corrections of the same invoice are two different documents, so
         * nothing else in this request distinguishes a retry from a second
         * correction. Only the key does.
         */
        public string $idempotencyKey,
    ) {}
}
