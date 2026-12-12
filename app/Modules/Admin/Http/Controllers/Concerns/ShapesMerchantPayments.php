<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers\Concerns;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;

/**
 * A merchant payment as an admin list row (Connect V6a): money formatted by
 * the backend AND as minor units with its currency — the screen computes
 * nothing. The guest by id only; no provider reference.
 */
trait ShapesMerchantPayments
{
    /**
     * @return array<string, string|int|bool|null>
     */
    private function paymentRow(MerchantPaymentView $p, string $locale): array
    {
        return [
            'id' => $p->id,
            'merchantId' => $p->merchantId,
            'customerId' => $p->customerId,
            'purpose' => $p->purpose->value,
            'status' => $p->status->value,
            'amount' => $p->amount->displayIn($locale),
            'amountMinor' => $p->amount->amountMinor,
            'currency' => $p->amount->currency->code,
            'refunded' => $p->amountRefunded->displayIn($locale),
            'offSession' => $p->offSession,
            'disputed' => $p->disputed,
            'failureCode' => $p->failureCode?->value,
            'createdAt' => $p->createdAt->format('Y-m-d'),
        ];
    }
}
