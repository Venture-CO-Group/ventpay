<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundRefused;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What a settled opening of a payment link means for the link (Connect V4c,
 * ADR 0012 7., 14. (e)). The first payment that succeeds pays the link —
 * under the same row lock the opening takes, so an opening and a payment
 * never both win. A second one, from a hosted page that was paid as the
 * next opening expired it, is given back in full, automatically, with a
 * key derived from the link and the payment: however often its event
 * comes, there is one refund.
 *
 * Called on every settlement of a checkout, not only the first: a refund
 * that got no answer is left pending for the refund sweeper, and a retried
 * event finds the same refund by its key.
 */
final class PaymentLinkOutcomes
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly MerchantRefunds $refunds,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function settled(string $paymentId): void
    {
        $payment = $this->table('merchant_payments')->where('id', $paymentId)->first(['id', 'payment_link_id', 'status']);

        if ($payment === null || $payment->payment_link_id === null) {
            return;
        }

        $status = MerchantPaymentStatus::from((string) $payment->status);

        if ($status !== MerchantPaymentStatus::Succeeded && ! $status->isRefundState()) {
            return;
        }

        $linkId = (string) $payment->payment_link_id;

        $duplicate = $this->database->connection()->transaction(function () use ($linkId, $paymentId): bool {
            $link = $this->table('merchant_payment_links')->where('id', $linkId)->lockForUpdate()->first(['id', 'status', 'merchant_payment_id']);

            if ($link === null) {
                return false;
            }

            if ($link->merchant_payment_id === null) {
                $now = Carbon::now();

                // Whatever the link's state: a page opened before it expired
                // or was revoked can still be paid, and that money is real.
                $this->table('merchant_payment_links')->where('id', $linkId)->update([
                    'status' => 'paid',
                    'merchant_payment_id' => $paymentId,
                    'paid_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'merchant_payment_link.paid',
                    resourceType: 'merchant_payment_link',
                    resourceId: $linkId,
                    actor: $this->actors->actor(),
                    changes: ['from' => (string) $link->status, 'to' => 'paid', 'merchant_payment_id' => $paymentId],
                );

                return false;
            }

            return $link->merchant_payment_id !== $paymentId;
        });

        if (! $duplicate || $status === MerchantPaymentStatus::Refunded) {
            return;
        }

        try {
            $this->refunds->refund(
                $paymentId,
                null,
                MerchantRefundReason::Duplicate,
                hash('sha256', "merchant-payment-link:{$linkId}:duplicate:{$paymentId}"),
            );
        } catch (MerchantRefundRefused|MerchantPaymentNotRefundable|MerchantRefundExceedsPayment $refused) {
            // The provider's word, final — or the payment is no longer ours to
            // refund whole (disputed, refunded in part meanwhile; review SHOULD
            // 10): the merchant must give it back. The event settles; a
            // refused refund is on record (`GET …/refunds`), and a retried
            // event finds it by its key and does not ask again.
            Log::critical('A second payment on a payment link could not be refunded automatically; the merchant must refund it.', [
                'merchant_payment_link_id' => $linkId,
                'merchant_payment_id' => $paymentId,
                'reason' => $refused::class,
            ]);
        }
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
