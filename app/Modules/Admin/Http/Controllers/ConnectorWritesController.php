<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Requests\ConnectorWriteRequest;
use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountSwitch;
use App\Modules\Invoicing\Domain\InvoicerAccountSwitchForbidden;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * The connectors screen's writes (HUMAN-QUEUE #71 b, c; owner decisions of
 * 2026-09-28): a gateway account's switch for new charges, and which invoicer
 * account new fiscal documents start on. Owner only (the route group), with a
 * reason and an Idempotency-Key; the audit line is written by the module.
 *
 * A refusal comes back to the form in its own error bag, as a code the screen
 * translates — not a raw error page.
 */
final class ConnectorWritesController
{
    public function stopGateway(string $account, ConnectorWriteRequest $request, GatewayAccountSwitch $gateways): RedirectResponse
    {
        return $this->attempt($request, 'gateway_stopped', fn () => $gateways->stopNewCharges($account, $request->reason()));
    }

    public function resumeGateway(string $account, ConnectorWriteRequest $request, GatewayAccountSwitch $gateways): RedirectResponse
    {
        return $this->attempt($request, 'gateway_resumed', fn () => $gateways->resumeNewCharges($account, $request->reason()));
    }

    public function activateGateway(string $account, ConnectorWriteRequest $request, GatewayAccountSwitch $gateways): RedirectResponse
    {
        return $this->attempt($request, 'gateway_activated', fn () => $gateways->activate($account, $request->reason()));
    }

    public function activateInvoicer(string $account, ConnectorWriteRequest $request, InvoicerAccountSwitch $invoicers): RedirectResponse
    {
        return $this->attempt($request, 'invoicer_activated', fn () => $invoicers->activate($account, $request->reason()));
    }

    private function attempt(ConnectorWriteRequest $request, string $done, callable $write): RedirectResponse
    {
        $back = redirect('/admin/connectors');

        try {
            $write();
        } catch (InvoicerAccountSwitchForbidden) {
            // HUMAN-QUEUE #95 (a): its own code, not the generic 'refused' —
            // the screen says WHY (one credential per install, until #22),
            // not just that the write did not happen.
            return $back->withErrors(['connector' => 'invoicer_switch_forbidden'], ConnectorWriteRequest::bagFor($request));
        } catch (InvalidArgumentException) {
            return $back->withErrors(['connector' => 'refused'], ConnectorWriteRequest::bagFor($request));
        }

        // What the screen says was done — the words are the screen's.
        return $back->with('connectorWritten', $done);
    }
}
