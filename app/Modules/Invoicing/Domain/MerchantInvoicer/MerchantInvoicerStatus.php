<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

/** The `invoicing.status` of a merchant (`/v1`, `MerchantInvoicing`). */
enum MerchantInvoicerStatus: string
{
    case NotConfigured = 'not_configured';
    /** A key is set and has not been tested since. */
    case Configured = 'configured';
    /** The last test was answered with the merchant's key. */
    case Verified = 'verified';
    /**
     * Tested in the live world with the Null driver: nothing was asked, so
     * nothing is proven (V7a review). Additive `/v1` value.
     */
    case NotChecked = 'not_checked';
    /** The last test failed; `last_error_code` says what the merchant can do. */
    case Failing = 'failing';
}
