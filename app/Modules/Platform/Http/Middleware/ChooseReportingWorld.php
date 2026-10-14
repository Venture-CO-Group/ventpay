<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The world a report reads (ADR 0004 §8), within what the credential may see
 * (§7, U2c review):
 *  - a LIVE credential reads live by default and may ask for test with
 *    `?livemode=false` — reporting reads the real numbers unless told not to;
 *  - a TEST credential reads test, and asking for live is a 403: a test key —
 *    the one handed to development and CI — never reads real revenue, as a
 *    Stripe test key never reads live data. Without the parameter it gets
 *    what it got before, its own world, so no existing caller changes.
 *
 * Reading only: anything but GET/HEAD is refused here, whatever the routes
 * behind it register. The bound world is restored after the response, and the
 * answer names its world in a header.
 */
final class ChooseReportingWorld
{
    public const HEADER = 'Ventpay-Livemode';

    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            abort(405);
        }

        $credentialIsLive = $this->tenants->mode()->isLive();
        $asked = $request->query('livemode');
        $live = match (true) {
            $asked === null => $credentialIsLive,
            in_array($asked, ['true', '1'], true) => true,
            in_array($asked, ['false', '0'], true) => false,
            default => throw ValidationException::withMessages(['livemode' => 'livemode must be true or false.']),
        };

        if ($live && ! $credentialIsLive) {
            abort(403, 'A test credential reads the test world only.');
        }

        /** @var Response $response */
        $response = $this->tenants->runFor($this->tenants->id(), fn () => $next($request), Mode::fromLivemode($live));
        $response->headers->set(self::HEADER, $live ? 'true' : 'false');

        return $response;
    }
}
