<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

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
 */
trait ReadsPayloadDepth
{
    private function maxPayloadDepth(): int
    {
        return (int) Config::get('ventpay.webhooks.max_payload_depth');
    }
}
