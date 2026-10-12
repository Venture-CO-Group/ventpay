<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Honour X-Forwarded-* only from the trust box's edge proxy (TRUSTED_PROXIES).
 *
 * Production terminates TLS at the box-wide edge Caddy, so PHP sees plain HTTP
 * from it. Without this every generated URL — the OIDC redirect URI included —
 * would come out as http://. An empty list trusts no one.
 *
 * Only what the edge actually sets: X-Forwarded-Prefix and -Port pass through
 * Caddy untouched from the client, and a prefix would be appended to every
 * generated URL unvalidated.
 */
final class TrustEdgeProxies extends TrustProxies
{
    /** @var int */
    protected $headers = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PROTO;

    /**
     * @return array<int, string>|null
     */
    protected function proxies()
    {
        $proxies = config('ventpay.trusted_proxies');

        return is_array($proxies) && $proxies !== [] ? $proxies : null;
    }
}
