<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * What kind of fiscal document was issued (specifikáció 13.1).
 *
 * The storno / correction distinction is a rule, not a preference: a full
 * refund is a storno, a partial one or a data fix is a correction.
 */
enum FiscalDocumentKind: string
{
    case Invoice = 'invoice';
    case Storno = 'storno';
    case Correction = 'correction';
    case Proforma = 'proforma';
    case Receipt = 'receipt';
}
