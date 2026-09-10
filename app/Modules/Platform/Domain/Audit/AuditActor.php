<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Audit;

/**
 * Who performed a write.
 *
 * The country code, never the IP address (CLAUDE.md 4.12): an audit trail
 * needs to say where a request came from, not to keep a personal identifier
 * for eight years.
 */
use InvalidArgumentException;

final readonly class AuditActor
{
    private function __construct(
        public string $type,
        public ?string $id = null,
        public ?string $country = null,
    ) {}

    public static function member(string $ssoSubject, ?string $country = null): self
    {
        // The specification (21.4) says the trail keeps a pseudonymous actor
        // id. An email address in an eight-year, undeletable table is not that.
        if (str_contains($ssoSubject, '@')) {
            throw new InvalidArgumentException(
                'An audit actor id must be the pseudonymous ventSSO subject, not an email address.'
            );
        }

        return new self('member', $ssoSubject, $country);
    }

    public static function serviceClient(string $clientId, ?string $country = null): self
    {
        return new self('service_client', $clientId, $country);
    }

    /**
     * A scheduled job, a relay, a migration — ventPay acting on its own.
     */
    public static function system(): self
    {
        return new self('system');
    }
}
