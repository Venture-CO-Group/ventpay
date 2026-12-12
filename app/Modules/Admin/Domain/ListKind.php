<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Subscriptions\Domain\SubscriptionState;

/**
 * The admin lists that share one filter bar, one saved-view menu, one export
 * and one drawer (UI v2 U5) — and for each, which parts of the query string
 * mean something.
 *
 * A TABLE, NOT SCATTERED `if`s: the request validates from it, the saved
 * view re-validates from it, the export reads from it, and a list that is
 * added later is one case here instead of five edits that can disagree.
 */
enum ListKind: string
{
    case Customers = 'customers';
    case Subscriptions = 'subscriptions';
    case Payments = 'payments';
    case Documents = 'documents';
    case Dunning = 'dunning';
    case Tokens = 'tokens';
    // Connect V6a: the merchants and their payments, read-only.
    case Merchants = 'merchants';
    case MerchantPayments = 'merchant_payments';

    /** The role the list's route already needs; export, views and drawer follow it. */
    public function minRole(): string
    {
        return match ($this) {
            self::Customers => 'support',
            self::Subscriptions => 'readonly',
            default => 'finance',
        };
    }

    /** The query key of the state filter — the documents list has always called it `status`. */
    public function stateKey(): ?string
    {
        return match ($this) {
            // The merchant payment read has no status filter yet (V6a).
            self::Customers, self::Tokens, self::MerchantPayments => null,
            self::Documents => 'status',
            default => 'state',
        };
    }

    /** @return list<string> */
    public function stateValues(): array
    {
        return match ($this) {
            self::Subscriptions => array_map(fn (SubscriptionState $s): string => $s->value, SubscriptionState::cases()),
            self::Payments => array_map(fn (PaymentState $s): string => $s->value, PaymentState::cases()),
            self::Documents => array_map(fn (DocumentStatus $s): string => $s->value, DocumentStatus::cases()),
            self::Dunning => array_map(fn (DunningState $s): string => $s->value, DunningState::cases()),
            self::Merchants => array_map(fn (MerchantStatus $s): string => $s->value, MerchantStatus::cases()),
            default => [],
        };
    }

    /**
     * The non-state filters this list understands.
     *
     * @return list<'q'|'from'|'to'|'currency'|'low'>
     */
    public function filterKeys(): array
    {
        return match ($this) {
            self::Customers => ['q', 'from', 'to'],
            self::Subscriptions, self::Payments, self::Documents => ['currency', 'from', 'to'],
            self::Dunning => ['from', 'to'],
            self::Tokens => ['q', 'low', 'from', 'to'],
            // The Domain reads page by status only (merchants) or not at all.
            self::Merchants, self::MerchantPayments => [],
        };
    }

    /** @return list<string> every query key that is a filter on this list */
    public function paramKeys(): array
    {
        $state = $this->stateKey();

        return $state === null ? $this->filterKeys() : [$state, ...$this->filterKeys()];
    }

    public function routeName(): string
    {
        return 'admin.'.str_replace('_', '-', $this->value);
    }
}
