<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicerProbe;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Platform\Domain\ConnectionOutcome;
use SensitiveParameter;

/**
 * The merchant's Számlázz.hu account, asked the way `DatabaseInvoicerConnectionTest`
 * asks the tenant's: a lookup of a reference no document carries. "No such
 * document" and a document are both answers; a refusal is the key.
 */
final readonly class SzamlazzMerchantInvoicerProbe implements MerchantInvoicerProbe
{
    private const PROBE_KEY = 'ventpay-connection-test';

    public function __construct(private SzamlazzHuInvoicer $invoicer) {}

    public function check(#[SensitiveParameter] string $agentKey): ConnectionOutcome
    {
        try {
            $this->invoicer->forMerchantKey($agentKey)->checkByExternalKey(self::PROBE_KEY);

            return ConnectionOutcome::Ok;
        } catch (InvoicerRejected) {
            return ConnectionOutcome::AuthFailed;
        } catch (InvoicerUnavailable) {
            return ConnectionOutcome::Unavailable;
        }
    }
}
