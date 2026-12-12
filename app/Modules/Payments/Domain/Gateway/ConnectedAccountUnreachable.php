<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use RuntimeException;

/**
 * The provider refused to show the platform a connected account — what a read
 * returns once the merchant has disconnected the platform (ADR 0012 3.4, 11.).
 *
 * Distinct from GatewayCallFailed: on an `account.application.deauthorized`
 * event this is the provider's own word that the account is gone (final
 * `disconnected`), while a refused platform key or a timeout is not.
 */
final class ConnectedAccountUnreachable extends RuntimeException
{
    public static function make(): self
    {
        return new self('The provider no longer lets the platform read this connected account.');
    }
}
