<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * A merchant refund's state. A succeeded refund can still come back failed
 * (the guest's bank returned it — the HUMAN-QUEUE #37 case); nothing else
 * moves once settled.
 */
enum MerchantRefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'pending' => ['succeeded', 'failed', 'canceled'],
        'succeeded' => ['failed'],
        'failed' => [],
        'canceled' => [],
    ];

    public function canMoveTo(self $to): bool
    {
        return in_array($to->value, self::ALLOWED[$this->value], true);
    }

    /**
     * Whether the refund's money counts as given back: a pending refund
     * already has, as far as the payment's refundable remainder goes.
     */
    public function counts(): bool
    {
        return $this === self::Pending || $this === self::Succeeded;
    }
}
