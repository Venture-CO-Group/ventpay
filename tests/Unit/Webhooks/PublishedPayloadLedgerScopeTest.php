<?php

declare(strict_types=1);

use App\Modules\Webhooks\Domain\PublishedPayload;

/**
 * A `ledger_scope` azt mondja meg, melyik esemény könyveli a bizonylatot
 * (M6.4b) — a könyvelés módja, nem az, ami történt. A /v1 webhookon nem megy
 * ki: a publikált payload tiltólista, és egy fel nem sorolt belső mező kimenne.
 */
it('a webhook nem viszi ki a ledger_scope mezőt', function () {
    $published = (new PublishedPayload)->of('billing_document.finalized', [
        'billing_document_id' => 'bd-1',
        'total_minor' => 63_500,
        'currency' => 'HUF',
        'ledger_scope' => 'token_package',
    ]);

    expect($published)->toBe([
        'billing_document_id' => 'bd-1',
        'total_minor' => 63_500,
        'currency' => 'HUF',
    ]);
});
