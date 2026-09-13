<?php

declare(strict_types=1);

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Infrastructure\DatabasePayments;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Providers\ModuleServiceProvider;

/**
 * Payments module — Gateway abstraction, payment intents, refunds, disputes and mandates.
 */
final class PaymentsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Through the factory, never directly: which adapter answers is a
        // configuration question with a human gate in front of it, and a
        // direct binding would route around that gate.
        $this->app->scoped(
            PaymentGateway::class,
            fn ($app): PaymentGateway => $app->make(GatewayFactory::class)->make()
        );

        $this->app->scoped(Payments::class, DatabasePayments::class);
    }
}
