<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The hosted onboarding has an origin of its own (owner decision, 2026-12-12;
 * ADR 0012 4., 7.): its page loads the provider's script, and no third-party
 * script ever runs on the admin's origin. So `/m/onboarding/*` is answered on
 * `ventpay.connect.hosted_onboarding_url`'s host only, and that host answers
 * nothing else — not the admin, not `/v1`, not `/m/pay`, `/r` or the webhooks.
 * Global, before routing: a 404 either way, with no session started and no
 * cookie set.
 */
final readonly class SeparateHostedOnboardingOrigin
{
    public function __construct(private Repository $config, private Vite $vite) {}

    public function handle(Request $request, Closure $next): Response
    {
        $onboardingHost = self::host((string) $this->config->get('ventpay.connect.hosted_onboarding_url'));
        $onTheOnboardingHost = $onboardingHost !== null && strtolower($request->getHost()) === $onboardingHost;
        $onboardingPath = $request->is('m/onboarding', 'm/onboarding/*');

        if ($onTheOnboardingHost !== $onboardingPath) {
            throw new NotFoundHttpException;
        }

        if (! $onTheOnboardingHost) {
            return $next($request);
        }

        // The page's CSP says 'self', and 'self' is this host. Production
        // forces every URL onto APP_URL (AppServiceProvider), so the built
        // assets would come from the admin's origin and be blocked: here they
        // come from the onboarding origin. Only for this request.
        $origin = self::origin((string) $this->config->get('ventpay.connect.hosted_onboarding_url'));
        $this->vite->createAssetPathsUsing(fn (string $path): string => $origin.'/'.ltrim($path, '/'));

        try {
            return $next($request);
        } finally {
            $this->vite->createAssetPathsUsing(null);
        }
    }

    /** `scheme://host[:port]` of a configured URL. */
    public static function origin(string $url): string
    {
        $parts = parse_url(trim($url));
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')).$port;
    }

    /** The lower-cased host of a configured URL, or null. */
    public static function host(string $url): ?string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
