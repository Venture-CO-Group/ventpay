<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use RuntimeException;

/**
 * The test world was asked to issue with a key the operator has not declared a
 * test account's. A merchant's key put in the test world is the consumer's
 * word; a live account's key there would issue REAL, tax-reported invoices.
 */
final class MerchantKeyNotForTestWorld extends RuntimeException
{
    public static function make(): self
    {
        return new self('The test world issues with the real invoicer only under a key declared a test account\'s (INVOICING_MERCHANT_TEST_KEY_FINGERPRINTS).');
    }
}
