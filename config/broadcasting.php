<?php

declare(strict_types=1);

/*
 * Realtime is OPTIONAL (M7.2). The default connection is `null`: nothing is
 * broadcast, the shell offers no socket, and the notification centre polls —
 * the whole suite and a bare install need no credentials. `reverb` is the
 * owner's choice per deployment (deploy/compose.prod.yml, profile `realtime`).
 * It is not a live switch: no money moves because of it, and nothing here is
 * ever flipped from code.
 */
return [

    // `env()` turns the text `null` into PHP null, which would leave the manager with no
    // connection at all — so the connection NAMED `null` is spelled out here.
    'default' => env('BROADCAST_CONNECTION') ?: 'null',

    'connections' => [

        // Where the application PUBLISHES to (server to server, inside the
        // compose network) — not where a browser connects: that is
        // `ventpay.realtime.public_url`.
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_HOST'),
                'port' => env('REVERB_PORT', 443),
                'scheme' => env('REVERB_SCHEME', 'https'),
                'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
            ],
            'client_options' => [
                // A dead Reverb must cost a queue job a second, not a minute.
                'timeout' => 3,
                'connect_timeout' => 2,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
