<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * `WIZARD_ENABLED` (ADR 0003, owner decision 2026-10-01) — the ninth
 * prohibition in code: nothing here ever sets the switch, only reads it.
 *
 * Off, every `/admin/integrations*` route answers 404 — not 503, and not a
 * screen explaining why (unlike `RequireAdminSession`'s `noSso`): the wizard
 * being off is the ordinary state every environment starts in, not a
 * misconfiguration worth a sentence. The routes stay registered either way,
 * so `RequireWizardEnabled` runs before `admin.session`: an administrator
 * with no role at all gets the same 404 as one with every role, on a
 * deployment where the switch has not been flipped.
 */
final class RequireWizardEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Config::get('ventpay.live.wizard') === true, 404);

        return $next($request);
    }
}
