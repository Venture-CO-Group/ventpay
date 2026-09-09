<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
|
| ventPay owns no identities. Login, MFA, tokens and role mapping belong to
| ventSSO; this application only consumes them. There is therefore no user
| table, no password broker and no Eloquent user provider here.
|
| TODO ventSSO: the Identity module registers the OIDC guard and the service
| token guard in M0.2. Until then no guard is configured and any attempt to
| authenticate fails loudly instead of falling back to a local password.
|
*/

return [

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'ventsso'),
        'passwords' => null,
    ],

    'guards' => [
        // TODO ventSSO: 'ventsso' => ['driver' => 'ventsso'] — M0.2, Identity module.
    ],

    'providers' => [
        // TODO ventSSO: no local user provider, ever.
    ],

    'passwords' => [
        // Password resets are ventSSO's business. Nothing here by design.
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
