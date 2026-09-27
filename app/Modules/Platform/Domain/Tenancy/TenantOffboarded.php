<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

use RuntimeException;

/**
 * The tenant has left (M6.6c). Its records are kept; nobody new comes in.
 */
final class TenantOffboarded extends RuntimeException {}
