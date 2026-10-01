<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Where a service client's ventSSO credential stands (ADR 0003 §2 step 4/8).
 *
 * `register()` never issues a credential — ventSSO does, out of band — so a
 * freshly registered client starts `PendingVentsso`: the row exists and the
 * scopes are decided, but nothing can authenticate as it yet. Only an owner's
 * `attestCredential()` moves it to `Active`, so that a half-wired integration
 * cannot be mistaken for a live one.
 *
 * Actually CHECKED, not only aspirational (SHOULD #3, wizard packet 1
 * review): `ServiceTokenVerifier::verify()` (`DevServiceTokenVerifier` today,
 * the real ventSSO introspection once it exists) refuses a token for any
 * client whose `credential_status` is not `Active` — a `PendingVentsso`
 * client holds a permission row and nothing that can use it yet.
 */
enum CredentialStatus: string
{
    case PendingVentsso = 'pending_ventsso';
    case Active = 'active';
}
