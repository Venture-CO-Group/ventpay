<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\MembershipAdminUnavailable;

/**
 * Writing membership — in ventSSO, not here (ADR 0006): ventPay initiates,
 * ventSSO materialises, and the mirror is refreshed from ventSSO's answer.
 *
 * Today the only implementation refuses (HUMAN-QUEUE #126, M7), so the admin
 * UI is read-only. Whatever implements it later must run `LastOwnerGuard`
 * against the live ventSSO owner list BEFORE any demotion or removal.
 */
interface MembershipAdmin
{
    /**
     * @param  list<string>  $roles
     *
     * @throws MembershipAdminUnavailable
     */
    public function invite(string $email, array $roles): void;

    /**
     * @param  list<string>  $roles
     *
     * @throws MembershipAdminUnavailable
     */
    public function changeRole(string $subject, array $roles): void;

    /** @throws MembershipAdminUnavailable */
    public function deactivate(string $subject): void;
}
