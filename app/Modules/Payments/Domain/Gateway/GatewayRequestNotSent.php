<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use RuntimeException;

/**
 * The adapter refused to build the request — a reference not of this
 * provider's shape, an amount it cannot express — so NOTHING left for the
 * provider. The only failure a caller may read as "not sent": anything thrown
 * after the request left (an answer the adapter cannot read included) means
 * the money may have moved (Connect V4b review, S2).
 */
final class GatewayRequestNotSent extends RuntimeException {}
