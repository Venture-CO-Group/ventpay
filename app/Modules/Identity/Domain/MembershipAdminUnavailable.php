<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/** Membership is written in ventSSO; ventPay has no way to do it yet (HUMAN-QUEUE #126). */
final class MembershipAdminUnavailable extends RuntimeException {}
