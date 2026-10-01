<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * What a `webhook.test` probe found (ADR 0003 §2 step 7).
 *
 * `SignatureUnverified` is its own outcome, not a kind of failure: the
 * endpoint answered 2xx to BOTH the correctly signed and the deliberately
 * mis-signed event, which is the one outcome the wizard treats as blocking
 * (owner decision) — a consumer that accepts a forged signature is worse than
 * one that cannot be reached at all.
 */
enum ProbeResult: string
{
    /** The valid event got 2xx, and the tampered one did not. */
    case Passed = 'passed';

    /** The tampered event ALSO got 2xx — blocking. */
    case SignatureUnverified = 'signature_unverified';

    /** The valid event did not get 2xx, timed out, or the address was refused. */
    case Failed = 'failed';
}
