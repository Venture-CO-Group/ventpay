<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * What a connector's "connection test" found, in the core's own words.
 *
 * Shared by the gateway, the invoicer and the FX source because the connectors
 * screen speaks one vocabulary. Nothing provider-specific, and never a
 * provider's message: those quote requests back and reach logs.
 */
enum ConnectionOutcome: string
{
    /** The authenticated read was answered. */
    case Ok = 'ok';

    /** The provider answered and refused our credential. */
    case AuthFailed = 'auth_failed';

    /** No answer we could read: down, timed out, rate-limited. */
    case Unavailable = 'unavailable';

    /** No account or credential to test with in this world. */
    case NotConfigured = 'not_configured';

    /** Answered, but the data is older than the allowed age (FX). */
    case Stale = 'stale';

    public function isOk(): bool
    {
        return $this === self::Ok;
    }
}
