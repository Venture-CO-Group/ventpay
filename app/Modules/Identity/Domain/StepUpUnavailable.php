<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * ventSSO cannot give a step-up (yet). The caller refuses the operation: this
 * is a closed door, not a retry.
 */
final class StepUpUnavailable extends RuntimeException {}
