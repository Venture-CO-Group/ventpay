<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

use InvalidArgumentException;

/**
 * A paid token order with no unspent tokens left to credit: all used, or the
 * lot has lapsed (and its remainder was revenue on its day).
 */
final class TokenOrderNothingUnspent extends InvalidArgumentException {}
