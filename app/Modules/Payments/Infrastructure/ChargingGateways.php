<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use Illuminate\Database\Query\Builder;

/**
 * Which of the tenant's gateway accounts can take its money right now (owner
 * decision, 2026-11-01): the active account of the world (or the configured
 * driver's while none is active), and the account of every gateway that holds
 * one of the tenant's usable cards — a card saved before the tenant moved
 * gateways renews where it was saved.
 *
 * One predicate for the two questions that must agree (HUMAN-QUEUE #71 b,
 * #95 b/e): whether the dunning ladder is held, and which stop intervals
 * shift its clock. Wider than one card's gateway on purpose: a stop on any
 * gateway the tenant charges through holds the ladder for all of its
 * processes — in the customers' favour, never against them.
 */
final class ChargingGateways
{
    public static function scope(Builder $accounts, string $alias, bool $live, string $configured): Builder
    {
        return $accounts
            ->where("{$alias}.livemode", $live)
            ->where(fn (Builder $q) => $q
                ->where("{$alias}.active", true)
                ->orWhere(fn (Builder $q) => $q
                    ->where("{$alias}.provider", $configured)
                    ->whereNotExists(fn (Builder $q) => $q->from('gateway_accounts as chosen')
                        ->where('chosen.livemode', $live)->where('chosen.active', true)))
                ->orWhereIn("{$alias}.provider", fn (Builder $q) => $q->from('payment_methods')
                    ->whereNull('detached_at')->select('provider')));
    }
}
