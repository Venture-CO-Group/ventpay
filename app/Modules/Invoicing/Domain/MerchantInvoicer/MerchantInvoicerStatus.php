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
    /** The last test failed; `last_error_code` says what the merchant can do. */
    case Failing = 'failing';
}
