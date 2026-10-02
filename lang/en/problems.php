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
];
