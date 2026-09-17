<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Domain;

/**
 * What a customer may do, as the consuming app has to act on it
 * (specifikáció 15.2).
 *
 * Three values rather than a boolean, because the middle one is the whole
 * point: a customer who has not paid keeps their data and loses the ability to
 * add to it. A yes/no entitlement forces every consumer to choose between
 * locking people out of their own work and giving the service away.
 */
enum EntitlementAccess: string
{
    case Full = 'full';

    /** The data is readable; writing is refused. */
    case ReadOnly = 'read_only';

    /** Nothing. The data is kept for the retention period, not served. */
    case Revoked = 'revoked';
}
