<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Authorization\NotAllowed;

/**
 * Whether the current caller holds a ventPay role (HUMAN-QUEUE #58).
 *
 * The system — a console command, a scheduled job, the relay — is allowed:
 * whoever runs a command already holds the platform's secrets in its
 * environment, so a role check there would be ceremony. A person holds the
 * roles their ventSSO identity carries (`ventpay.identity.roles`, highest
 * first), bound with them. A service client holds none: the consumer apps
 * reach no operation guarded here.
 */
interface Authorization
{
    /**
     * @throws NotAllowed when the caller does not hold `$role` or a higher one
     */
    public function require(string $role, string $operation): void;
}
