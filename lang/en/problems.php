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
    'tenant_offboarded' => [
        'title' => 'Tenant offboarded',
        'detail' => 'This tenant has been offboarded. No action that moves money or changes billing state is allowed on it.',
    ],
];
