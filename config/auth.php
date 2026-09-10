<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
|
| ventPay owns no identities. Login, MFA, tokens and role mapping belong to
| ventSSO; this application only consumes them. There is no user table, no
| password broker and no Eloquent user provider here.
|
| This file is not the whole story: LoadConfiguration merges the framework's
| auth defaults over it, which would put a session guard, a "users" provider
| and a password broker back. App\Modules\Identity\Providers\
| IdentityServiceProvider removes them again at runtime, and registers the
| guest guard that stands in until ventSSO (M0.2).
|
| The guard name is fixed on purpose — no env override, so no deployment can
| point the default guard at something that does not exist.
|
*/

return [

    'defaults' => [
        'guard' => 'ventsso',
        'passwords' => null,
    ],

    'guards' => [
        // TODO ventSSO (M0.2): the OIDC guard replaces the guest guard.
        'ventsso' => ['driver' => 'ventsso'],
    ],

    'providers' => [
        // No local user provider, ever.
    ],

    'passwords' => [
        // Password resets are ventSSO's business.
    ],

];
