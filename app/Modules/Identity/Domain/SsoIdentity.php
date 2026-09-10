<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * A person as ventSSO describes them. ventPay stores no more than this.
 */
final readonly class SsoIdentity
{
    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public string $subject,
        public ?string $email = null,
        public ?string $name = null,
        public array $roles = [],
    ) {}
}
