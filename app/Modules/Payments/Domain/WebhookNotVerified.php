<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use RuntimeException;

/**
 * A webhook whose signature did not check out.
 *
 * The fourth prohibition says the payload is a trigger, never truth — and an
 * unverified payload is not even a trigger. Raised rather than returned so
 * that ignoring it takes effort.
 */
final class WebhookNotVerified extends RuntimeException {}
