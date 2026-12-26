<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * `/up`: the process lives and boots. It asks no dependency — that is
 * `/health`'s job — so the edge's blue/green check and the container
 * healthcheck never pull a colour for a database hiccup. A draining colour's
 * 503 is answered by the in-image Caddy before the request gets here.
 */
final class LivenessController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'pass'], 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }
}
