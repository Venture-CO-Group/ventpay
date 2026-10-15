<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `/r/{token}` — the customer's way to their payment challenge (HUMAN-QUEUE
 * #25/#90 (a)). A redirect and nothing else: no page, no provider name, no hint
 * of which payment, for a link that expired or never was.
 */
final class ActionRedirectController
{
    public function __invoke(string $token, ActionLinks $links): RedirectResponse|Response
    {
        $url = $links->resolve($token);

        if ($url === null) {
            return response('', 404)->header('Cache-Control', 'no-store');
        }

        if ($url === false) {
            return response('', 410)->header('Cache-Control', 'no-store');
        }

        return redirect()->away($url, 302)->withHeaders([
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
