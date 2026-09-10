<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Problem;

use App\Modules\Platform\Domain\Contracts\Trace;
use Illuminate\Http\JsonResponse;

/**
 * RFC 7807 problem responses, with a trace id.
 *
 * One formatter, in one place: a caller debugging a failed payment should find
 * the same shape and the same trace id whichever endpoint answered.
 */
final class Problem
{
    public const CONTENT_TYPE = 'application/problem+json';

    /**
     * @param  array<string, mixed>  $extensions
     */
    public static function response(
        int $status,
        string $type,
        string $title,
        string $detail,
        array $extensions = [],
    ): JsonResponse {
        return new JsonResponse(
            [
                'type' => 'https://ventpay.app/problems/'.$type,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
                'trace_id' => self::traceId(),
            ] + $extensions,
            $status,
            ['Content-Type' => self::CONTENT_TYPE]
        );
    }

    /**
     * The request's trace id, from the Platform contract that owns it.
     */
    public static function traceId(): string
    {
        return app(Trace::class)->id();
    }
}
