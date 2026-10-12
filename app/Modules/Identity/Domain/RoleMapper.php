<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use InvalidArgumentException;

/**
 * Maps ventSSO claims onto ventPay roles.
 *
 * Only this application's own client roles count, and only roles ventPay
 * knows: a role invented in ventSSO must not become a permission here by
 * accident. The two inputs are injected rather than read from config, because
 * the Domain layer reaches out to nothing.
 */
final readonly class RoleMapper
{
    /**
     * @param  list<string>  $knownRoles  in order of decreasing authority
     * @param  array<string, string>  $aliases  ventSSO role name => ventPay role (e.g. superadmin => owner)
     */
    public function __construct(
        private string $clientKey,
        private array $knownRoles,
        private array $aliases = [],
    ) {
        foreach ($aliases as $from => $to) {
            // An alias onto an unknown role would be a permission nobody can
            // see in the role list. A configuration error, loudly.
            if (! in_array($to, $knownRoles, true)) {
                throw new InvalidArgumentException("Role alias '{$from}' points at '{$to}', which is not a ventPay role.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return list<string>
     */
    public function map(array $claims): array
    {
        // Plain indexing, not data_get: a client id containing a dot would
        // make data_get walk a different path and silently return no roles.
        $access = $claims['resource_access'] ?? null;
        $roles = is_array($access) ? ($access[$this->clientKey]['roles'] ?? null) : null;

        if (! is_array($roles)) {
            return [];
        }

        $translated = array_map(
            fn (mixed $role): mixed => is_string($role) ? ($this->aliases[$role] ?? $role) : $role,
            $roles
        );

        $mapped = array_values(array_unique(array_filter(
            $translated,
            fn (mixed $role): bool => is_string($role) && in_array($role, $this->knownRoles, true)
        )));

        // Fixed order, so one login's permission set is comparable to the next.
        usort(
            $mapped,
            fn (string $a, string $b): int => array_search($a, $this->knownRoles, true)
                <=> array_search($b, $this->knownRoles, true)
        );

        return $mapped;
    }
}
