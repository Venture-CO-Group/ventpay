<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\ListCriteria;
use App\Modules\Admin\Domain\ListKind;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\CustomerSummary;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Generator;

/**
 * A list, row by row, for a file (UI v2 U5).
 *
 * THE SAME READS THE SCREEN USES — the Domain `Browse` contracts, a page of a
 * hundred at a time by keyset cursor — so an export can show nothing the list
 * would not, and a filter means exactly what it means on screen.
 *
 * MUST RUN INSIDE THE BOUND TENANT AND WORLD. `rows()` is a generator and
 * reads lazily: whoever consumes it consumes it where the tenant is bound
 * (`AdminScope::forTenant`, or `TenantContext::runFor` in the job).
 *
 * WHAT A ROW CARRIES, deliberately:
 *  - money as TWO columns, the backend-formatted string and the minor-unit
 *    integer (plus its currency) — no float anywhere, and nothing for a
 *    spreadsheet to re-round;
 *  - no provider reference, no card detail (the list has none), no address
 *    of anybody's connection;
 *  - customer names and e-mail addresses only on lists whose screen already
 *    shows them, at the same role.
 */
final readonly class ListExporter
{
    public const PAGE = 100;

    public function __construct(
        private CustomerBrowse $customers,
        private SubscriptionBrowse $subscriptions,
        private PaymentBrowse $payments,
        private BillingDocumentBrowse $documents,
        private DunningBrowse $dunning,
        private TokenBrowse $tokens,
        private Tenants $tenants,
        private Merchants $merchants,
        private MerchantPayments $merchantPayments,
    ) {}

    /** @return list<string> */
    public function header(ListKind $kind): array
    {
        return match ($kind) {
            ListKind::Customers => ['id', 'name', 'email', 'created_at'],
            ListKind::Subscriptions => ['id', 'state', 'currency', 'interval_count', 'interval_unit', 'period_end', 'cancel_at_period_end', 'ended_at'],
            ListKind::Payments => ['id', 'billing_document_id', 'customer_id', 'customer_name', 'state', 'amount', 'amount_minor', 'currency', 'failure_code', 'settled_at', 'created_at'],
            ListKind::Documents => ['id', 'customer_id', 'customer_name', 'status', 'period_start', 'period_end', 'finalized_at', 'currency', 'total', 'total_minor', 'owed', 'owed_minor'],
            ListKind::Dunning => ['id', 'billing_document_id', 'customer_id', 'customer_name', 'state', 'attempts', 'planned_attempts', 'next_attempt_at', 'last_failure_code', 'started_at', 'ended_at'],
            ListKind::Tokens => ['id', 'customer_id', 'customer_name', 'product_key', 'balance', 'overdraft_limit', 'low_balance_threshold', 'low_balance'],
            // Connect V6a. Requirements as counts (the codes are on the
            // merchant's page); no provider name, no account id.
            ListKind::Merchants => ['id', 'external_ref', 'display_name', 'status', 'charges_enabled', 'payouts_enabled', 'currently_due', 'past_due', 'eventually_due', 'pending_verification', 'disabled_reason', 'country', 'currency', 'created_at'],
            // The guest by id only: their name is the merchant's business.
            ListKind::MerchantPayments => ['id', 'merchant_id', 'customer_id', 'purpose', 'status', 'amount', 'amount_minor', 'currency', 'amount_refunded_minor', 'platform_fee_minor', 'off_session', 'disputed', 'failure_code', 'created_at', 'succeeded_at'],
        };
    }

    /**
     * Every row the criteria selects, oldest first, WITHOUT the header.
     *
     * @return Generator<int, list<string|int|bool|null>>
     */
    public function rows(ListCriteria $criteria, string $locale): Generator
    {
        $cursor = null;

        do {
            [$rows, $cursor] = $this->page($criteria, $cursor, $locale);

            yield from $rows;
        } while ($cursor !== null);
    }

    /**
     * Up to `$max` rows, collected — for the small, synchronous export.
     *
     * @return array{rows: list<list<string|int|bool|null>>, truncated: bool} `truncated` when more than `$max` exist
     */
    public function collect(ListCriteria $criteria, string $locale, int $max): array
    {
        $rows = [];

        foreach ($this->rows($criteria, $locale) as $row) {
            if (count($rows) >= $max) {
                return ['rows' => $rows, 'truncated' => true];
            }

            $rows[] = $row;
        }

        return ['rows' => $rows, 'truncated' => false];
    }

    /**
     * @return array{0: list<list<string|int|bool|null>>, 1: ?string}
     */
    private function page(ListCriteria $c, ?string $cursor, string $locale): array
    {
        $page = self::PAGE;

        switch ($c->kind) {
            case ListKind::Customers:
                $p = $this->customers->page($cursor, $page, $c->filter);

                return [array_map(fn (CustomerSummary $x): array => [$x->id, $x->name, $x->email, $x->createdAt->toDateString()], $p->customers), $p->nextCursor];

            case ListKind::Subscriptions:
                $p = $this->subscriptions->page($cursor, $page, SubscriptionState::tryFrom((string) $c->state), $c->filter);

                // No customer id, as on the screen: an identifier no one reads.
                return [array_map(fn (SubscriptionRef $x): array => [
                    $x->id, $x->state->value, $x->currency, $x->intervalCount, $x->billingInterval,
                    $x->currentPeriodEnd->toDateString(), $x->cancelAtPeriodEnd, $x->endedAt?->toDateString(),
                ], $p->subscriptions), $p->nextCursor];

            case ListKind::Payments:
                $p = $this->payments->page($cursor, $page, PaymentState::tryFrom((string) $c->state), $c->filter);
                $names = $this->customers->namesOf(array_map(fn (PaymentRef $x): string => $x->customerId, $p->payments));

                return [array_map(fn (PaymentRef $x): array => [
                    $x->id, $x->billingDocumentId, $x->customerId, $names[$x->customerId] ?? null, $x->state->value,
                    $x->amount->displayIn($locale), $x->amount->amountMinor, $x->amount->currency->code,
                    $x->failureCode, $x->settledAt?->toDateString(), $x->createdAt?->toDateString(),
                ], $p->payments), $p->nextCursor];

            case ListKind::Documents:
                $p = $this->documents->page($cursor, $page, DocumentStatus::tryFrom((string) $c->state), $c->filter);
                $names = $this->customers->namesOf(array_map(fn (DocumentRef $x): string => $x->customerId, $p->documents));
                $balances = $this->documents->balances($p->documents);

                return [array_map(fn (DocumentRef $x): array => [
                    $x->id, $x->customerId, $names[$x->customerId] ?? null, $x->status->value,
                    $x->periodStart->toDateString(), $x->periodEnd->toDateString(), $x->finalizedAt?->toDateString(),
                    $x->total->currency->code, $x->total->displayIn($locale), $x->total->amountMinor,
                    $this->display($balances[$x->id]->owed, $locale), $balances[$x->id]->owed?->amountMinor,
                ], $p->documents), $p->nextCursor];

            case ListKind::Dunning:
                $p = $this->dunning->page($cursor, $page, DunningState::tryFrom((string) $c->state), $c->filter);
                $names = $this->customers->namesOf(array_map(fn (DunningProcess $x): string => $x->customerId, $p->processes));
                $tz = $this->tenants->timezone();

                return [array_map(fn (DunningProcess $x): array => [
                    $x->id, $x->billingDocumentId, $x->customerId, $names[$x->customerId] ?? null, $x->state,
                    $x->attempts, $this->dunning->plannedAttempts($x),
                    $x->nextAttemptAt?->copy()->setTimezone($tz)->toIso8601String(), $x->lastFailureCode,
                    $x->startedAt->toDateString(), $x->endedAt?->toDateString(),
                ], $p->processes), $p->nextCursor];

            case ListKind::Tokens:
                $p = $this->tokens->page($cursor, $page, $c->filter);
                $names = $this->customers->namesOf(array_map(fn (TokenWallet $x): string => $x->customerId, $p->wallets));

                return [array_map(fn (TokenWallet $x): array => [
                    $x->id, $x->customerId, $names[$x->customerId] ?? null, $x->productKey,
                    $x->balance, $x->overdraftLimit, $x->lowBalanceThreshold, $x->isLow(),
                ], $p->wallets), $p->nextCursor];

            case ListKind::Merchants:
                $p = $this->merchants->page(null, MerchantStatus::tryFrom((string) $c->state), $cursor, $page);

                return [array_map(fn (Merchant $x): array => [
                    $x->id, $x->externalRef, $x->displayName, $x->status->value, $x->chargesEnabled, $x->payoutsEnabled,
                    count($x->currentlyDue), count($x->pastDue), count($x->eventuallyDue), count($x->pendingVerification),
                    $x->disabledReason?->value, $x->country, $x->currency, $x->createdAt->toDateString(),
                ], $p->merchants), $p->nextCursor];

            case ListKind::MerchantPayments:
                $p = $this->merchantPayments->page(null, null, null, $cursor, $page);

                return [array_map(fn (MerchantPaymentView $x): array => [
                    $x->id, $x->merchantId, $x->customerId, $x->purpose->value, $x->status->value,
                    $x->amount->displayIn($locale), $x->amount->amountMinor, $x->amount->currency->code,
                    $x->amountRefunded->amountMinor, $x->platformFee->amountMinor, $x->offSession, $x->disputed,
                    $x->failureCode?->value, $x->createdAt->format('Y-m-d'), $x->succeededAt?->format('Y-m-d'),
                ], $p->payments), $p->nextCursor];
        }
    }

    private function display(?Money $money, string $locale): ?string
    {
        return $money?->displayIn($locale);
    }
}
