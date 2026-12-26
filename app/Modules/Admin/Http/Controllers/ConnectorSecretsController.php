<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Admin\Http\Requests\ConnectorSecretRequest;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The connectors screen's secret entry (ADR 0014): a gateway's or an invoicer's
 * key, written by the owner and never read back. The route group is `owner`; the
 * Domain service asks again. A refusal comes back as a CODE the screen translates
 * (a web form: the account's own error bag) or as a Problem with the status the
 * code means (a JSON client): 422, 409, 503. Never the value, in either.
 */
final class ConnectorSecretsController
{
    private const STATUS = [
        CredentialRejected::LIVE_KEY_IN_TEST_MODE => 422,
        CredentialRejected::WRONG_WORLD_KEY => 422,
        CredentialRejected::INVALID_KEY => 422,
        CredentialRejected::ACCOUNT_MISMATCH => 422,
        CredentialRejected::PROVIDER_UNSUPPORTED => 422,
        CredentialRejected::LIVE_WORLD_DISABLED => 409,
        CredentialRejected::PROVIDER_UNVERIFIABLE => 503,
        CredentialRejected::SEALER_UNAVAILABLE => 503,
    ];

    public function replaceGateway(string $account, ConnectorSecretRequest $request, GatewayCredentials $credentials): SymfonyResponse
    {
        return $this->replace($request, fn (): ConnectionOutcome => $credentials->replace($account, GatewayCredentials::API_KEY, $request->secret(), $request->reason()), 'gateway', $account);
    }

    public function replaceInvoicer(string $account, ConnectorSecretRequest $request, InvoicerCredentials $credentials): SymfonyResponse
    {
        return $this->replace($request, fn (): ConnectionOutcome => $credentials->replace($account, InvoicerCredentials::AGENT_KEY, $request->secret(), $request->reason()), 'invoicer', $account);
    }

    public function removeGateway(string $account, ConnectorSecretRequest $request, GatewayCredentials $credentials): SymfonyResponse
    {
        return $this->remove($request, fn () => $credentials->remove($account, $request->reason()));
    }

    public function removeInvoicer(string $account, ConnectorSecretRequest $request, InvoicerCredentials $credentials): SymfonyResponse
    {
        return $this->remove($request, fn () => $credentials->remove($account, $request->reason()));
    }

    /** @param  callable(): ConnectionOutcome  $write */
    private function replace(ConnectorSecretRequest $request, callable $write, string $kind, string $account): SymfonyResponse
    {
        try {
            $outcome = $write();
        } catch (CredentialRejected $rejected) {
            return $this->refused($request, $rejected->reason, self::STATUS[$rejected->reason] ?? 422);
        } catch (InvalidArgumentException) {
            return $this->notFound($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['outcome' => $outcome->value], 200);
        }

        // An inactive invoicer account is sealed but not tested: the page must not say a test ran.
        if ($outcome === ConnectionOutcome::NotConfigured) {
            return redirect('/admin/connectors')->with('connectorWritten', 'secret_replaced_untested');
        }

        return redirect('/admin/connectors')
            ->with('connectorWritten', 'secret_replaced')
            ->with('connectorTested', ['kind' => $kind, 'id' => $account, 'outcome' => $outcome->value]);
    }

    private function remove(ConnectorSecretRequest $request, callable $write): SymfonyResponse
    {
        try {
            $write();
        } catch (InvalidArgumentException) {
            return $this->notFound($request);
        }

        return $request->expectsJson()
            ? response()->json(['removed' => true])
            : redirect('/admin/connectors')->with('connectorWritten', 'secret_removed');
    }

    private function refused(ConnectorSecretRequest $request, string $code, int $status): SymfonyResponse
    {
        if ($request->expectsJson()) {
            return Problem::response($status, $code, 'Credential refused', 'The credential was not stored ('.$code.').', ['code' => $code]);
        }

        return redirect('/admin/connectors')->withErrors(['connector' => $code], ConnectorSecretRequest::bagFor($request));
    }

    private function notFound(ConnectorSecretRequest $request): SymfonyResponse
    {
        if ($request->expectsJson()) {
            throw new NotFoundHttpException;
        }

        // A web form's account that is not this tenant's: the same word the other connector writes use.
        return redirect('/admin/connectors')->withErrors(['connector' => 'refused'], ConnectorSecretRequest::bagFor($request));
    }
}
