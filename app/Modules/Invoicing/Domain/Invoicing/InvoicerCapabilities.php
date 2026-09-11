<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use InvalidArgumentException;
use RuntimeException;

final readonly class InvoicerCapabilities
{
    /** @var list<string> */
    public const NAMES = ['storno', 'correction', 'proforma', 'receipt', 'nav_reporting', 'pdf_download'];

    /**
     * @param  list<string>  $supported
     */
    public function __construct(private array $supported)
    {
        foreach ($supported as $capability) {
            if (! in_array($capability, self::NAMES, true)) {
                throw new InvalidArgumentException("'{$capability}' is not an invoicer capability.");
            }
        }
    }

    public function supports(string $capability): bool
    {
        if (! in_array($capability, self::NAMES, true)) {
            throw new InvalidArgumentException("'{$capability}' is not an invoicer capability.");
        }

        return in_array($capability, $this->supported, true);
    }

    public function require(string $capability): void
    {
        if (! $this->supports($capability)) {
            throw new RuntimeException("This invoicer does not support '{$capability}'.");
        }
    }
}
