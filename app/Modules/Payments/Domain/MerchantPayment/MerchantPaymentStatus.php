<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * A merchant payment's state (ADR 0012, the draft's `MerchantPayment.status`):
 * the spec 12.2 machine, plus the refund and expiry states.
 *
 * The two refund states are never a TARGET of a transition: they follow from
 * the refunds recorded against the payment, and a refund that comes back
 * reopens them — which is why `refunded` is not final.
 */
enum MerchantPaymentStatus: string
{
    case RequiresPaymentMethod = 'requires_payment_method';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'requires_payment_method' => ['requires_action', 'processing', 'succeeded', 'failed', 'canceled', 'expired'],
        // Back to gathering: the guest abandoned the challenge for another card.
        'requires_action' => ['requires_payment_method', 'processing', 'succeeded', 'failed', 'canceled', 'expired'],
        // An issuer may still want the guest after all (a challenged MIT).
        'processing' => ['requires_action', 'succeeded', 'failed', 'canceled'],
        // Money that arrived leaves only by a refund, which is its own record.
        'succeeded' => [],
        'partially_refunded' => [],
        'refunded' => [],
        'failed' => [],
        'canceled' => [],
        'expired' => [],
    ];

    public function canMoveTo(self $to): bool
    {
        return in_array($to->value, self::ALLOWED[$this->value], true);
    }

    public function isRefundState(): bool
    {
        return $this === self::PartiallyRefunded || $this === self::Refunded;
    }

    public function isRefundable(): bool
    {
        return $this === self::Succeeded || $this === self::PartiallyRefunded;
    }

    /**
     * No money arrived and none ever will on this payment.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Failed, self::Canceled, self::Expired], true);
    }
}
