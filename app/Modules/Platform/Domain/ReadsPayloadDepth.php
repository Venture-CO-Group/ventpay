<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use Illuminate\Support\Facades\Config;

/**
 * How deep an inbound payload may nest.
 *
 * One number, read by everything that parses one — the adapter, the signature
 * verifier and the redactor that strips the body before storage. It used to be
 * a literal in each of them under a comment claiming they shared it, which is
 * a rule that is stated and never applied: raise the parser's limit and the
 * redactor quietly becomes an `[unreadable]` factory, because it would then be
 * the strictest of the three.
 *
 * In Platform because the number is neither module's idea. It belongs to the
 * inbound-body pipeline that Payments and Webhooks both stand in, and putting
 * it in either one would make the other reach across a boundary for it — which
 * is how the redactor ended up reading the config directly while the adapters
 * used a trait, two mechanisms for one number.
 */
trait ReadsPayloadDepth
{
    /**
     * Static, so the one number is reachable the same way from an instance
     * method and from a static one — the redactor is all static, the adapters
     * are not, and two spellings of one lookup is how they drifted apart the
     * first time.
     */
    private static function maxPayloadDepth(): int
    {
        return (int) Config::get('ventpay.webhooks.max_payload_depth');
    }
}
