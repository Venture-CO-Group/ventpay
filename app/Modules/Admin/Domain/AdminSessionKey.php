<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

/**
 * Where the signed-in admin identity lives in the session.
 *
 * In the Domain layer because another module reads it (Platform's rate
 * limiters key a signed-in person by it): a module boundary is crossed only
 * through a Domain layer (CLAUDE.md 3.).
 */
final class AdminSessionKey
{
    public const IDENTITY = 'ventpay.admin.identity';
}
