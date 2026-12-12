<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;

/**
 * An admin refund of a merchant payment (Connect V6a): the `/v1` closed list
 * of reasons — the adapter maps it to the provider's own — and the person's
 * words by reference.
 */
final class RefundMerchantPaymentRequest extends MoneyActionRequest
{
    protected $errorBag = 'refund';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (MerchantRefundReason $r): string => $r->value, MerchantRefundReason::cases());
    }

    /** @return list<string> */
    protected function reasonCodes(): array
    {
        return self::codes();
    }

    /**
     * The key the Domain binds the refund to (`merchant_refunds.request_key`):
     * the Idempotency-Key hashed with WHO sent it, the `/v1` scheme with the
     * admin as the actor — so a retry after a crash finds the same refund,
     * and no service client's key can ever name it.
     */
    public function requestKey(string $subject): string
    {
        return hash('sha256', 'member:'.$subject.'|'.$this->idempotencyKey());
    }
}
