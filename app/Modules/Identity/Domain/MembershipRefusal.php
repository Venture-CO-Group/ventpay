<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * Why ventSSO (or ventPay, before asking) refused a membership write — a closed
 * list of codes the screen translates. The value is ventSSO's own error code
 * where it has one.
 */
enum MembershipRefusal: string
{
    /** A missing or un-granted organization, and a user who is not a member: ventSSO answers all with one 404. */
    case NotFound = 'not_found';
    /** Owners are people's; a key never touches one. */
    case OwnerProtected = 'owner_protected';
    case MemberSuspended = 'member_suspended';
    case AlreadyMember = 'already_member';
    case InvitationPending = 'invitation_pending';
    case OrganizationSuspended = 'organization_suspended';
    case NotActive = 'not_active';
    case NotSuspended = 'not_suspended';
    case Busy = 'busy';
    /** A 409 this version does not know yet — a refusal all the same. */
    case Conflict = 'conflict';
    /** The signed-in administrator is not an active admin or owner of the organization in ventSSO. */
    case ActorNotAuthorised = 'actor_not_authorised';
    /** The signed-in administrator has no ventSSO user id to name; nothing was sent. */
    case ActorUnknown = 'actor_unknown';
    case LastOwner = 'last_owner';
    /** ventSSO saw this Idempotency-Key with another body (or refused its shape). ventPay derives the key, so this is a bug or a race, not the person's mistake. */
    case IdempotencyKeyReused = 'idempotency_key_reused';
    case Invalid = 'invalid';
    case RateLimited = 'rate_limited';

    public function status(): int
    {
        return match ($this) {
            self::NotFound => 404,
            self::ActorNotAuthorised, self::ActorUnknown, self::LastOwner, self::IdempotencyKeyReused, self::Invalid => 422,
            self::RateLimited => 429,
            default => 409,
        };
    }

    /** The problem type's last segment (RFC 7807). */
    public function problemType(): string
    {
        return 'membership-'.str_replace('_', '-', $this->value);
    }
}
