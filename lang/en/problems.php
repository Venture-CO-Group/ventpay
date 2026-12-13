<?php

declare(strict_types=1);

/*
 * English base text for RFC 7807 problems that need more than the generic
 * per-interface message (HUMAN-QUEUE #80 a).
 *
 * `ProblemRenderer` never echoes an exception's own message (it may carry an
 * id or other detail that does not belong in a response) — so a problem that
 * needs a specific, meaningful sentence gets one here, translated the same
 * way `lang/hu/validation.php` sits beside the framework's English messages.
 */
return [
    // NEUTRAL, on purpose (HUMAN-QUEUE #80 review, PR #100): this refusal
    // answers more than one path — every money-moving admin write
    // (`RequireActiveTenant`), but also a login the tenant's own people
    // can no longer complete (`ProvisionWorkspaceMember`). A "no money-
    // moving write" sentence would be a wrong explanation on the second
    // path — a login moves no money either way.
    'tenant_offboarded' => [
        'title' => 'Tenant offboarded',
        'detail' => 'This tenant has been offboarded. Nothing that depends on it being active can proceed.',
    ],

    // The operator team's refusals (ventSSO service member API, HUMAN-QUEUE #126): one title and
    // one sentence per code, in `MembershipRefusal` — plus `unavailable`.
    'membership' => [
        'not_found' => [
            'title' => 'Member not found',
            'detail' => 'There is no such member in the operator team, or the team is not available to this key.',
        ],
        'owner_protected' => [
            'title' => 'Owner is protected',
            'detail' => 'Owners are managed by people in ventSSO; this key cannot change, deactivate or reactivate one.',
        ],
        'member_suspended' => [
            'title' => 'Member is suspended',
            'detail' => 'This person is suspended; reactivate them instead of inviting again.',
        ],
        'already_member' => [
            'title' => 'Already a member',
            'detail' => 'This address already has a membership (active, invited or requested).',
        ],
        'invitation_pending' => [
            'title' => 'Invitation pending',
            'detail' => 'An invitation for this address is already pending with another role.',
        ],
        'organization_suspended' => [
            'title' => 'Organization suspended',
            'detail' => 'The organization is suspended in ventSSO; its team can only be changed by people there.',
        ],
        'not_active' => [
            'title' => 'Member is not active',
            'detail' => 'Only an active member can have the role changed.',
        ],
        'not_suspended' => [
            'title' => 'Member is not suspended',
            'detail' => 'Only a suspended member can be reactivated.',
        ],
        'busy' => [
            'title' => 'Try again',
            'detail' => 'ventSSO was busy with this member. Nothing was changed; try again.',
        ],
        'conflict' => [
            'title' => 'Change refused',
            'detail' => 'ventSSO refused the change because of the current state of the member.',
        ],
        'actor_not_authorised' => [
            'title' => 'You are not an administrator there',
            'detail' => 'Your ventSSO account is not an active admin or owner of the operator organization, so ventSSO does not accept changes on your behalf.',
        ],
        'actor_unknown' => [
            'title' => 'Your ventSSO identity cannot be named',
            'detail' => 'The change needs your ventSSO user id, and this session has none. Nothing was sent.',
        ],
        'idempotency_key_reused' => [
            'title' => 'Request replayed',
            'detail' => 'ventSSO saw this request before with other details. Reload and try again.',
        ],
        'last_owner' => [
            'title' => 'Last owner',
            'detail' => 'The last owner of an organization cannot be removed.',
        ],
        'invalid' => [
            'title' => 'Change not valid',
            'detail' => 'ventSSO did not accept the change as sent.',
        ],
        'rate_limited' => [
            'title' => 'Too many changes',
            'detail' => 'ventSSO is limiting changes from ventPay right now. Try again later.',
        ],
        'unavailable' => [
            'title' => 'Team management unavailable',
            'detail' => 'ventPay is not connected to the ventSSO member API, or ventSSO cannot be reached right now.',
        ],
    ],
];
