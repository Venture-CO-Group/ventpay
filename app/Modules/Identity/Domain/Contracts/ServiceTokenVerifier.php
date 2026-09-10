<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\ServiceIdentity;

interface ServiceTokenVerifier
{
    /**
     * @throws InvalidServiceToken
     */
    public function verify(string $token): ServiceIdentity;
}
