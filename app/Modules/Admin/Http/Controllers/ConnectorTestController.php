<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Fx\Domain\Contracts\FxSourceCheck;
use App\Modules\Invoicing\Domain\Contracts\InvoicerConnectionTest;
use App\Modules\Payments\Domain\Contracts\GatewayConnectionTest;
use App\Modules\Platform\Domain\ConnectionOutcome;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * The connectors screen's "connection test" (UI v2 U8).
 *
 * `finance` or higher (the route group, and again in each Domain service), an
 * Idempotency-Key and a rate limit (the route). Each test is a harmless read,
 * recorded on the account with a timestamp and audited by the module. What
 * comes back to the screen is an outcome CODE the screen translates — never a
 * provider message, never a credential.
 */
final class ConnectorTestController
{
    public function gateway(string $account, GatewayConnectionTest $test): RedirectResponse
    {
        return $this->attempt('gateway', $account, fn (): ConnectionOutcome => $test->run($account));
    }

    public function invoicer(string $account, InvoicerConnectionTest $test): RedirectResponse
    {
        return $this->attempt('invoicer', $account, fn (): ConnectionOutcome => $test->run($account));
    }

    public function fx(FxSourceCheck $test): RedirectResponse
    {
        return $this->attempt('fx', 'fx', fn (): ConnectionOutcome => $test->run());
    }

    /**
     * @param  callable(): ConnectionOutcome  $run
     */
    private function attempt(string $kind, string $id, callable $run): RedirectResponse
    {
        $back = redirect('/admin/connectors');

        try {
            $outcome = $run();
        } catch (InvalidArgumentException) {
            return $back->withErrors(['connector' => 'refused'], "test-{$kind}-{$id}");
        }

        return $back->with('connectorTested', ['kind' => $kind, 'id' => $id, 'outcome' => $outcome->value]);
    }
}
