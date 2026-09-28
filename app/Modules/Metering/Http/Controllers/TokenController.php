<?php

declare(strict_types=1);

namespace App\Modules\Metering\Http\Controllers;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The token API (specifikáció 16).
 *
 * Consumption is a POST with a key the caller chooses and owns. The key is the
 * contract: ventSign sends `ventsign:envelope_9f3a` and may send it as often
 * as its own retries require, because the second one costs nothing.
 */
final class TokenController
{
    public function __construct(
        private readonly TokenWallets $wallets,
        private readonly Customers $customers,
    ) {}

    public function balance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'product' => ['required', 'string', 'max:120'],
        ]);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            return $this->unknownCustomer();
        }

        // A READ does not create. `open()` here meant a GET with a `tokens.read`
        // token could grow the table without limit — one row per mistyped
        // product — and a typo answered `balance: 0` instead of 404, which the
        // calling app reads as "this customer has nothing" and locks them out.
        $wallet = $this->wallets->walletFor($customer->id, $validated['product']);

        if ($wallet === null) {
            return $this->noWallet();
        }

        return response()->json([
            'product' => $wallet->productKey,
            'balance' => $wallet->balance,
            'overdraft_limit' => $wallet->overdraftLimit,
            'low_balance_threshold' => $wallet->lowBalanceThreshold,
        ]);
    }

    public function purchase(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'product' => ['required', 'string', 'max:120'],
            'tokens' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:190'],
            // `after:now`, because a lot that is already expired when it is
            // written is bought and lost in the same day: the 04:30 run writes
            // the whole thing off, the customer's balance is zero, and the
            // event says it expired. One mistyped year is the whole distance
            // between a year's package and nothing.
            'expires_at' => ['sometimes', 'date', 'after:now'],
        ]);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            return $this->unknownCustomer();
        }

        $wallet = $this->wallets->open($customer->id, $validated['product']);

        $this->wallets->purchase(
            $wallet->id,
            (int) $validated['tokens'],
            $validated['reference'],
            isset($validated['expires_at']) ? Carbon::parse($validated['expires_at']) : null,
        );

        return response()->json([
            'product' => $wallet->productKey,
            'balance' => $this->wallets->balance($wallet->id),
        ], 201);
    }

    public function consume(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'product' => ['required', 'string', 'max:120'],
            'tokens' => ['sometimes', 'integer', 'min:1'],
            // The caller's own name for what was paid for. Required, because
            // without it the call is not repeatable — and every caller here
            // repeats.
            'consumption_key' => ['required', 'string', 'max:190', 'not_regex:/^\s*revoke:/'],
        ]);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            return $this->unknownCustomer();
        }

        // A consumption does not open a wallet either. It cannot succeed on a
        // fresh one — an empty wallet has no overdraft — so `open()` here only
        // ever left a row behind for a request that then failed: a
        // `tokens.write` client sending five hundred mistyped product names
        // would get five hundred 409s and five hundred rows.
        $wallet = $this->wallets->walletFor($customer->id, $validated['product']);

        if ($wallet === null) {
            return $this->noWallet();
        }

        $movement = $this->wallets->consume(
            $wallet->id,
            (int) ($validated['tokens'] ?? 1),
            $validated['consumption_key'],
        );

        return response()->json([
            'movement_id' => $movement->id,
            'tokens' => abs($movement->amount),
            // Named for what it is. On an idempotent replay the platform hands
            // back the stored response, and a field called `balance` would then
            // be a number that was true once — which a caller acting on it
            // cannot tell from the current one.
            'balance_after' => $this->wallets->balance($wallet->id),
        ]);
    }

    private function noWallet(): JsonResponse
    {
        return Problem::response(
            status: 404,
            type: 'token-wallet-not-found',
            title: 'No token wallet for that customer and product.',
            detail: 'Nothing has been purchased for this product yet.',
        );
    }

    private function unknownCustomer(): JsonResponse
    {
        return Problem::response(
            status: 404,
            type: 'customer-not-found',
            title: 'No customer carries that reference.',
            detail: 'The customer_ref is unknown in this tenant.',
        );
    }
}
