<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use RuntimeException;

/**
 * We cannot ask for this document yet, and we know why.
 *
 * A type of its own so the issuance path can tell a DELIBERATE refusal — no
 * buyer name, no issued fiscal invoice to correct, a document already
 * stornoed — from anything else that might come out of building a request.
 *
 * The difference is what gets written down. A refusal's message was composed
 * to be read: it names the document and the missing precondition, and it
 * belongs in `fiscal_document_attempts.error_message`, which stands beside the
 * fiscal documents for eight years and is what a tax dispute is answered with.
 * A `QueryException`'s message is the whole statement with its bindings —
 * a buyer's name, an address, a tax number — and this class's own doc-block
 * already says that never goes there. Without a type to separate them, both
 * went.
 *
 * `RuntimeException` rather than a marker on the existing ones, because
 * `QueryException` is itself a `RuntimeException`: only a distinct class
 * actually separates the two.
 *
 * WHERE IT IS SEEN, and where it is not: only refusals raised while BUILDING
 * a request reach the handler that reads this type. The ones raised while
 * OPENING the row — no active invoicer account, a document already stornoed —
 * happen before any row exists to write a code onto, so they travel straight
 * out to the queue. They carry this type anyway, because what they say about
 * themselves should not depend on which side of one line they are thrown from.
 */
final class RequestNotBuildable extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
