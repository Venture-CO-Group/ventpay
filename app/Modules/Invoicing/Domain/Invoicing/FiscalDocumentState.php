<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * Where a fiscal document stands at the invoicer.
 *
 * The same four values as the `fiscal_documents_state_allowed` CHECK — which
 * was, until the admin screen needed words for them, the only place they
 * were listed. A contract test ties this enum to that constraint, so the two
 * cannot drift apart silently.
 */
enum FiscalDocumentState: string
{
    /** Asked for, not yet confirmed — including a request in flight. */
    case Pending = 'pending';

    /** The invoicer issued it: it has a number and a moment. */
    case Issued = 'issued';

    /** The invoicer refused it. Nothing exists at the provider. */
    case Failed = 'failed';

    /** Retries exhausted without an answer; a person has to look. */
    case Abandoned = 'abandoned';
}
