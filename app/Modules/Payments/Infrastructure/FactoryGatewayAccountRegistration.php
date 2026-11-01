<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Payments\Infrastructure\Elavon\ElavonAccountRegistration;
use App\Modules\Payments\Infrastructure\Stripe\StripeAccountRegistration;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * Picks the provider's own registration. The provider-specific call (which
 * endpoint names the account, what a key says about live mode) lives in the
 * adapter; this only routes by driver name.
 */
final class FactoryGatewayAccountRegistration implements GatewayAccountRegistration
{
    /** @var array<string, class-string<GatewayAccountRegistration>> */
    public const REGISTRATIONS = [
        'stripe' => StripeAccountRegistration::class,
        'elavon' => ElavonAccountRegistration::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function register(string $provider, bool $replace = false): string
    {
        $class = self::REGISTRATIONS[$provider] ?? null;

        if ($class === null) {
            throw new RuntimeException("Registering a '{$provider}' account is not supported.");
        }

        return $this->container->make($class)->register($provider, $replace);
    }
}
