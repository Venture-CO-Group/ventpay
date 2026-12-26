<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\HealthReport;
use App\Modules\Admin\Application\LiveSwitches;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;

/**
 * `/health` in the family's health format (application/health+json, read by
 * ventHub): `status` pass/warn/fail, the release tag as `version`, and one
 * entry per dependency under `checks` — 200 for pass and warn, 503 for fail.
 *
 * `/up` stays the bare liveness probe the edge balances on. This one also
 * names the live switches, because they are not secret and because "is this
 * deployment in test mode?" must be answerable without signing in
 * (deploy-test-mode). It names no provider, driver, key, host or error:
 * `mode` is `test` while PAYMENTS_LIVE is off, nothing more.
 */
final class HealthController
{
    public function __invoke(HealthReport $report, LiveSwitches $switches): JsonResponse
    {
        $verdict = $report->current();

        $flags = [];
        foreach ($switches->all() as $switch) {
            $flags[$switch['env']] = $switch['on'];
        }

        // `dev` is what an image built without a tag says: no release.
        $version = (string) Config::get('ventpay.version', 'dev');

        return new JsonResponse([
            'status' => $verdict['status'],
            'version' => $version === '' || $version === 'dev' ? null : $version,
            'checks' => $verdict['checks'],
            'mode' => $flags['PAYMENTS_LIVE'] ? 'live' : 'test',
            'switches' => $flags,
        ], $verdict['status'] === 'fail' ? 503 : 200, [
            'Content-Type' => 'application/health+json',
            'Cache-Control' => 'no-store',
        ]);
    }
}
