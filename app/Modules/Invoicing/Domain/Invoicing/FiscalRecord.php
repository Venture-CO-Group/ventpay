<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use Illuminate\Support\Carbon;

/**
 * A fiscal document, as the admin screen may show it.
 *
 * NOT HERE, on purpose: the provider's own id, the idempotency key, the
 * archive path — internal handles with no use on a screen — and the NAV
 * status. Nothing writes `nav_status`; it holds its default, `not_reported`,
 * on every row, while the invoicer does the reporting (ventPay never calls
 * NAV, the sixth prohibition). Shown, it would tell every reader that no
 * invoice was ever reported.
 */
final readonly class FiscalRecord
{
    public function __construct(
        public FiscalDocumentKind $kind,
        public FiscalDocumentState $state,
        /** The invoicer's serial number. Never generated here. */
        public ?string $number,
        public ?Carbon $issuedAt,
        public int $attempts,
        public ?string $lastErrorCode,
    ) {}
}
