<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\TokenWallet;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Token wallets (specifikáció 20.1, 9). `finance` and above: a token balance
 * is the 2300 liability. Tokens are units, not money, and go out as integers.
 */
final class TokensController
{
    public function __invoke(ListQueryRequest $request, AdminScope $scope, TokenBrowse $tokens, CustomerBrowse $customers, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Tokens', ['tenant' => null, 'wallets' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();

        [$page, $names] = $scope->forTenant($tenantId, function () use ($tokens, $customers, $criteria): array {
            $page = $tokens->page(
                cursor: $criteria->cursor,
                limit: $criteria->limit,
                filter: $criteria->filter,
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
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
