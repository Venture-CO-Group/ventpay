<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Mail;

use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Which mailer the application gets.
 *
 * Through a factory for the same reason as the gateway and the invoicer: the
 * day a ventMail adapter exists, turning it on has to be a decision somebody
 * makes (VENTMAIL_ENABLED), not a binding that changes under everyone.
 */
final class MailerFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): Mailer
    {
        $driver ??= (string) Config::get('ventpay.mail.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.family.ventmail_enabled', 'VENTMAIL_ENABLED');

        return match ($driver) {
            'null' => $this->container->make(NullMailer::class),
            'ventmail' => $this->container->make(VentMailMailer::class),
            default => throw new RuntimeException("No mailer named '{$driver}' exists yet — ventMail is not wired up."),
        };
    }
}
