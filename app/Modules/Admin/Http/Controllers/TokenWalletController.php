<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\TokenLot;
use App\Modules\Metering\Domain\TokenTransaction;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One wallet: its movements and the lots still holding tokens. No caller
 * reference and no consumption key — named fields only. 404 for anything that
 * is not this tenant's wallet.
 */
final class TokenWalletController
{
    public function __invoke(string $wallet, AdminScope $scope, TokenBrowse $tokens, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $found = $scope->forTenant($tenantId, function () use ($wallet, $tokens, $customers): ?array {
            $ref = $tokens->detail($wallet);

            if ($ref === null) {
                return null;
            }

            return [
                'ref' => $ref,
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'transactions' => $tokens->transactions($ref->id),
                'lots' => $tokens->openLots($ref->id),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];

        return Inertia::render('TokenWallet', [
            'tenant' => $tenantId,
            'wallet' => [
                'id' => $ref->id,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'productKey' => $ref->productKey,
                'balance' => $ref->balance,
                'overdraftLimit' => $ref->overdraftLimit,
                'lowBalanceThreshold' => $ref->lowBalanceThreshold,
            ],
            'transactions' => array_map(fn (TokenTransaction $t): array => [
                'kind' => $t->kind->value,
                'amount' => $t->amount,
                'expiresAt' => $t->expiresAt?->toDateString(),
                'createdAt' => $t->createdAt->toIso8601String(),
            ], $found['transactions']),
            'lots' => array_map(fn (TokenLot $l): array => [
                'purchased' => $l->purchased,
                'remaining' => $l->remaining,
                'expiresAt' => $l->expiresAt?->toDateString(),
                'purchasedAt' => $l->purchasedAt->toDateString(),
            ], $found['lots']),
        ]);
    }
}
