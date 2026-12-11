<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\UnsupportedCapability;
use InvalidArgumentException;

/**
 * What an adapter can actually do (specifikáció 12.1).
 */
final readonly class GatewayCapabilities
{
    /**
     * The closed list. A capability outside it is a typo, and a typo that
     * reads as false would silently disable a feature.
     *
     * @var list<string>
     */
    public const NAMES = [
        'recurring', 'mit', 'three_ds', 'delayed_capture',
        'partial_refund', 'multi_currency', 'payout_reporting', 'disputes',
        // The provider hosts the card form and keeps customers (HUMAN-QUEUE
        // #119): `HostedCheckoutGateway`.
        'hosted_checkout',
        // Merchants' own provider accounts, direct charges (ADR 0012 10.):
        // `ConnectGateway`.
        'connect',
    ];

    /**
     * @param  list<string>  $supported
     */
    public function __construct(private array $supported)
    {
        foreach ($supported as $capability) {
            if (! in_array($capability, self::NAMES, true)) {
                throw new InvalidArgumentException("'{$capability}' is not a gateway capability.");
            }
        }
    }

    public function supports(string $capability): bool
    {
        if (! in_array($capability, self::NAMES, true)) {
            throw new InvalidArgumentException("'{$capability}' is not a gateway capability.");
        }

        return in_array($capability, $this->supported, true);
    }

    public function require(string $capability): void
    {
        if (! $this->supports($capability)) {
            throw UnsupportedCapability::of($capability);
        }
    }
}
