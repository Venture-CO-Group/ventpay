<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\TokenWallet;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Token wallets (specifikáció 20.1, 9). `finance` and above: a token balance
 * is the 2300 liability. Tokens are units, not money, and go out as integers.
 */
final class TokensController
{
    public function __invoke(Request $request, AdminScope $scope, TokenBrowse $tokens, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Tokens', ['tenant' => null, 'wallets' => []]);
        }

        [$page, $names] = $scope->forTenant($tenantId, function () use ($tokens, $customers, $request): array {
            $page = $tokens->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: PageSize::from($request->query('limit')),
            );

            return [$page, $customers->namesOf(array_map(fn (TokenWallet $w): string => $w->customerId, $page->wallets))];
        });

        return Inertia::render('Tokens', [
            'tenant' => $tenantId,
            'wallets' => array_map(fn (TokenWallet $w): array => [
                'id' => $w->id,
                'customerId' => $w->customerId,
                'customerName' => $names[$w->customerId] ?? null,
                'productKey' => $w->productKey,
                'balance' => $w->balance,
                'overdraftLimit' => $w->overdraftLimit,
                'lowBalanceThreshold' => $w->lowBalanceThreshold,
                // Said by the backend, with the announcement's own `<=`.
                'lowBalance' => $w->isLow(),
            ], $page->wallets),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
