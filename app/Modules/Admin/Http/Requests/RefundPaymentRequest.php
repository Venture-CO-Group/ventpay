<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

final class RefundPaymentRequest extends MoneyActionRequest
{
    protected $errorBag = 'refund';

    public const REASON_CODES = ['requested_by_customer', 'duplicate', 'fraudulent', 'billing_error', 'goodwill', 'other'];

    /** @return list<string> */
    protected function reasonCodes(): array
    {
        return self::REASON_CODES;
    }
}
