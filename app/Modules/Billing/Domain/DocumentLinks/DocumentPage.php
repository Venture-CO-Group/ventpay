<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * What the public document page shows (ADR 0007) — the minimum: the issuer,
 * the invoicer's number and the dates, the lines net / tax / gross, the
 * state, and whether the issuer's PDF can be had. NOT the buyer: name,
 * e-mail, address and payment method are the PDF's business.
 *
 * `number` is null until the invoicer has issued the document; `pdf` is
 * `available`, `not_ready` (issued, not archived yet) or `none` (not issued).
 */
final readonly class DocumentPage
{
    /**
     * @param  list<DocumentPageLine>  $lines
     */
    public function __construct(
        public ?string $issuerName,
        public ?string $number,
        public ?Carbon $issuedOn,
        public ?Carbon $dueOn,
        public DocumentStatus $status,
        public array $lines,
        public Money $net,
        public Money $tax,
        public Money $gross,
        public string $pdf,
        public ?string $locale,
        public bool $livemode,
    ) {}
}
