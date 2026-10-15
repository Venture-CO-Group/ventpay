<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use App\Modules\Identity\Domain\MembershipAdminUnavailable;

/**
 * TODO: ventSSO — the `organizations/{org}/members` (or client-role) API with
 * service authentication, an Idempotency-Key and an audit line (HUMAN-QUEUE
 * #126). Until then every write refuses — including a demotion of the last
 * owner, which therefore cannot happen from here.
 */
final class UnavailableMembershipAdmin implements MembershipAdmin
{
    public function invite(string $email, array $roles): void
    {
        throw $this->unavailable();
    }

    public function changeRole(string $subject, array $roles): void
    {
        throw $this->unavailable();
    }

    public function deactivate(string $subject): void
    {
        throw $this->unavailable();
    }

    private function unavailable(): MembershipAdminUnavailable
    {
        return new MembershipAdminUnavailable('Membership is managed in ventSSO; ventPay cannot write it yet (HUMAN-QUEUE #126).');
    }
}
