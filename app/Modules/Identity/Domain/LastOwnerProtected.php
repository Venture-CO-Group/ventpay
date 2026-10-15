<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/** The change would leave the platform with no `owner`. */
final class LastOwnerProtected extends RuntimeException {}
