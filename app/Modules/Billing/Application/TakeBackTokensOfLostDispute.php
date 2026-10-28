<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A lost chargeback's consequence for a token order (HUMAN-QUEUE #87), away
 * from the outbox relay (reviews, 2026-10-28).
 *
 * The relay dispatches every listener of one event in a single call and stops
 * at the first that throws; Billing boots before the Ledger, Dunning,
 * Entitlements and Webhooks. A token credit that failed in-line would hold
 * back the chargeback's own booking, the subscription step and the family
 * apps' webhook. So the listener only queues this, and this retries on its own
 * schedule — keyed on the dispute, so a retry is the same credit note.
 *
 * Scalars only (`QueuedJobConstructorsAreScalarTest`).
 */
final class TakeBackTokensOfLostDispute implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'default';

    public int $tries;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $billingDocumentId,
        public readonly string $disputeId,
        public readonly Mode $mode,
    ) {
        $this->onQueue(self::QUEUE);
        $this->tries = count($this->backoff()) + 1;
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->disputeId;
    }

    public function handle(TokenPackageOrders $orders, TenantContext $tenants, OperatorAlerts $alerts): void
    {
        $outcome = $tenants->runFor(
            $this->tenantId,
            fn (): string => $orders->takeBackAfterLostDispute($this->billingDocumentId, $this->disputeId),
            $this->mode,
        );

        $context = ['billing_document_id' => $this->billingDocumentId, 'dispute_id' => $this->disputeId, 'outcome' => $outcome];

        match ($outcome) {
            'not_a_token_sale' => null,
            'credited' => Log::warning('A lost dispute took back the unspent tokens of a token order.', $context),
            'nothing_unspent' => Log::info('A lost dispute on a token order found nothing unspent to take back.', $context),
            default => $this->askAPerson($alerts, $outcome, $context),
        };
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        /** @var list<int> $schedule */
        $schedule = Config::get('ventpay.dunning.dispute_lost_retry.backoff_seconds', [60, 300, 900, 1800, 3600, 3600]);

        return $schedule;
    }

    public function failed(Throwable $e): void
    {
        Log::error("A lost dispute's token consequence could not be applied and the queue gave up.", [
            'tenant_id' => $this->tenantId,
            'billing_document_id' => $this->billingDocumentId,
            'dispute_id' => $this->disputeId,
            'exception' => $e::class,
        ]);

        app(OperatorAlerts::class)->raise(new OperatorAlert(
            OperatorAlert::TOKEN_ORDER,
            'token_order.dispute_credit_failed',
            $this->billingDocumentId,
            $this->tenantId,
            $this->mode->value,
        ));
    }

    /**
     * A partial chargeback, or a token order not paid: nothing automatic.
     *
     * @param  array<string, string>  $context
     */
    private function askAPerson(OperatorAlerts $alerts, string $outcome, array $context): void
    {
        Log::warning('A lost dispute on a token order needs a person: tokens were NOT taken back.', $context);

        $alerts->raise(new OperatorAlert(
            OperatorAlert::TOKEN_ORDER,
            'token_order.dispute_'.$outcome,
            $this->billingDocumentId,
            $this->tenantId,
            $this->mode->value,
        ));
    }
}
