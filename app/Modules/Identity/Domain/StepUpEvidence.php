<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * What ventSSO attested about a fresh authentication (ADR 0005): from a
 * verified ID token, never from anything the browser typed. Carries no token.
 */
final readonly class StepUpEvidence
{
    /**
     * @param  int|null  $authTime  unix time of the authentication; null when the token had none
     * @param  list<string>  $amr  RFC 8176 authentication methods
     */
    public function __construct(
        public string $subject,
        public ?int $authTime,
        public array $amr,
        public ?string $acr = null,
    ) {}
}
