<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Domain\Changelog\ChangelogFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;

/**
 * `GET /changelog.json` — ventPay's public release notes for ventHub (the
 * family's changelog-feed contract). Public product content: no session, no
 * cookie (the route runs without the `web` group), cacheable for five
 * minutes. A missing or unreadable file is an empty feed, not an error: ventHub
 * keeps what it already has.
 */
final class ChangelogController
{
    public function __invoke(): JsonResponse
    {
        $path = (string) Config::get('ventpay.changelog.path');
        $raw = is_file($path) ? file_get_contents($path) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        $host = (string) parse_url((string) Config::get('app.url'), PHP_URL_HOST);

        $response = new JsonResponse(['entries' => ChangelogFeed::entries($decoded, $host)]);
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->headers->set('Cache-Control', 'public, max-age=300');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
