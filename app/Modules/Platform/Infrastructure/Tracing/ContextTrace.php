<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Tracing;

use App\Modules\Platform\Domain\Contracts\Trace;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Str;

/**
 * The trace id, carried in Laravel's context so every log line picks it up.
 */
final class ContextTrace implements Trace
{
    private const KEY = 'trace_id';

    public function __construct(private readonly Repository $context) {}

    public function id(): string
    {
        $traceId = $this->context->get(self::KEY);

        return is_string($traceId) && $traceId !== '' ? $traceId : $this->start();
    }

    public function start(): string
    {
        $traceId = (string) Str::uuid();

        // Server-generated, never read from a header: a caller-supplied trace
        // id would let one request's failures be filed under another's.
        $this->context->add(self::KEY, $traceId);

        return $traceId;
    }
}
