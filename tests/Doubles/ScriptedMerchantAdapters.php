<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Infrastructure\MerchantInvoicerAdapters;
use SensitiveParameter;

/**
 * Hands every merchant's key the one scripted invoicer — the world guard and the
 * driver choice are `MerchantInvoicerAdapters`'s own tests, not the flow's.
 */
final class ScriptedMerchantAdapters extends MerchantInvoicerAdapters
{
    /** @var list<string> the keys the adapter was asked for, in order */
    public array $keys = [];

    public function __construct(public readonly Invoicer $invoicer) {}

    public function for(#[SensitiveParameter] string $agentKey): Invoicer
    {
        $this->keys[] = $agentKey;

        return $this->invoicer;
    }
}
