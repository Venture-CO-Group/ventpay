<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use App\Modules\Platform\Domain\Tenancy\Mode;
use InvalidArgumentException;

/**
 * What a sealed secret belongs to: the tenant, the world (test or live), the
 * kind of account, the account and the slot (ADR 0014).
 *
 * It decides which key can open the secret (the tenant's, in that world) and
 * what the sealed text is bound to, so a secret copied into another row — a
 * richer tenant's, the live world's, another slot — does not open. Anything
 * that is not exactly one of the five parts is refused here, once, rather than
 * binding a secret to a spelling it will never be opened under: ids are the
 * canonical lower-case uuid, as Postgres and the tenant context both write it.
 */
final readonly class SecretBinding
{
    public const GATEWAY = 'gateway';

    public const INVOICER = 'invoicer';

    /** @var list<string> */
    public const OWNERS = [self::GATEWAY, self::INVOICER];

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private const SLOT = '/\A[a-z][a-z0-9_]{0,31}\z/';

    public function __construct(
        public string $tenantId,
        public Mode $world,
        public string $owner,
        public string $accountId,
        public string $slot,
    ) {
        if (preg_match(self::UUID, $tenantId) !== 1 || preg_match(self::UUID, $accountId) !== 1) {
            throw new InvalidArgumentException('A secret binding names its tenant and account by a lower-case uuid.');
        }

        if (! in_array($owner, self::OWNERS, true)) {
            throw new InvalidArgumentException('A secret binding belongs to a gateway or an invoicer account.');
        }

        if (preg_match(self::SLOT, $slot) !== 1) {
            throw new InvalidArgumentException('A secret slot is a short snake_case word.');
        }
    }
}
