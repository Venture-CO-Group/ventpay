<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use RuntimeException;

/**
 * Nobody can be looking at the admin interface, and why.
 *
 * Two different absences, deliberately told apart. "ventSSO is not
 * configured" is a deployment that cannot authenticate anyone and needs an
 * owner; "nobody is signed in" is an ordinary session that ran out and needs
 * a person to sign in again. Collapsing them into one message would send
 * somebody looking for a login form on a deployment where there is nothing
 * behind it.
 */
final class AdminSessionUnavailable extends RuntimeException
{
    public const NOT_CONFIGURED = 'ventsso_not_configured';

    public const NOT_SIGNED_IN = 'not_signed_in';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function becauseVentSsoIsNotConfigured(): self
    {
        return new self(
            'The admin interface needs ventSSO, and this deployment has no issuer configured. '
            .'ventPay does not authenticate on its own (TODO ventSSO): the owner registers an '
            .'OIDC client and sets VENTSSO_ISSUER before anybody can sign in.',
            self::NOT_CONFIGURED,
        );
    }

    public static function becauseNobodyIsSignedIn(): self
    {
        return new self('This admin session has no ventSSO identity.', self::NOT_SIGNED_IN);
    }
}
