<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\SsoIdentity;

interface SsoTokenVerifier
{
    /**
     * @throws InvalidSsoToken
     */
    public function verify(string $idToken): SsoIdentity;
}
