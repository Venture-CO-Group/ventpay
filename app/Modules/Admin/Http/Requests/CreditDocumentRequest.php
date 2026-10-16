<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

final class CreditDocumentRequest extends MoneyActionRequest
{
    protected $errorBag = 'credit';

    /**
     * What the credit note is given as: it is PRINTED on the fiscal credit note
     * the customer receives, so it is a fixed code — never the person's words.
     */
    public const REASON_CODES = ['goodwill', 'billing_error', 'service_issue', 'customer_request', 'other'];

    /** @return list<string> */
    protected function reasonCodes(): array
    {
        return self::REASON_CODES;
    }
}
