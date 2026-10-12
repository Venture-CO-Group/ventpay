<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\LiveSwitches;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * `/health`: what an operator (and the deploy's live check) needs to see at a
 * glance — is the database reachable, and which live switches are on.
 *
 * `/up` stays the bare liveness probe the edge balances on. This one names the
 * switches because they are not secret and because "is this deployment in test
 * mode?" must be answerable without signing in. It names no provider, driver,
 * key or host: `mode` is `test` while PAYMENTS_LIVE is off, nothing more.
 */
final class HealthController
{
    public function __invoke(LiveSwitches $switches, DatabaseManager $db): JsonResponse
    {
        $database = true;

        try {
            $db->connection()->select('select 1');
        } catch (Throwable) {
            $database = false;
        }

        $flags = [];
        foreach ($switches->all() as $switch) {
            $flags[$switch['env']] = $switch['on'];
        }

        return response()->json([
            'status' => $database ? 'ok' : 'degraded',
            'version' => (string) Config::get('ventpay.version', 'dev'),
            'mode' => $flags['PAYMENTS_LIVE'] ? 'live' : 'test',
            'switches' => $flags,
            'checks' => ['database' => $database],
        ], $database ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
