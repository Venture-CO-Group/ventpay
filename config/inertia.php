<?php

declare(strict_types=1);

return [
    /*
     * OFF, EXPLICITLY. Its default is "on in local", and it writes page props
     * and request headers to disk and then serves them over HTTP — on a
     * surface whose props are every customer's billing figures. The contract
     * test `NoLocalIdentityTest` is what noticed that publishing this file at
     * all removed the package default that had been keeping it false.
     */
    'devtools' => [
        'enabled' => false,
    ],

    /*
     * OFF, EXPLICITLY — and the default is the reason this line exists.
     * `config('inertia.ssr.enabled', true)` is what the package reads, so
     * publishing this file WITHOUT the key turns server-side rendering on.
     *
     * In production that is inert: there is no SSR bundle, so the gateway
     * returns null without a request. In development it is not. With
     * `npm run dev` running, `public/hot` exists, the hot branch SKIPS the
     * bundle check, and the ENTIRE page payload — every revenue figure and
     * the signed-in subject, name and email — is POSTed to whatever address
     * that file contains.
     *
     * The same risk this file already names for devtools, arriving through
     * an absent key instead of a present one.
     */
    'ssr' => [
        'enabled' => false,
    ],

    'testing' => [
        /*
         * Where the page components live, so `assertInertia(...)->component()`
         * checks a name against reality instead of trusting it.
         *
         * Worth having rather than switching off: a test that asserts a page
         * name the application never renders passes happily, and the screen it
         * claims to cover does not exist. That is a green test over a blank
         * page — the failure the money rail's own tests will be most exposed
         * to later.
         */
        'ensure_pages_exist' => true,

    ],

    'pages' => [
        /*
         * Where the page components live, so `assertInertia(...)->component()`
         * checks a name against reality instead of trusting it.
         *
         * `js/admin/Pages`, not the package default `js/pages`: this
         * application has one Inertia surface and it is the admin interface,
         * kept apart from the marketing entry point that shares none of its
         * JavaScript.
         */
        'paths' => [
            resource_path('js/admin/Pages'),
        ],

        'extensions' => ['vue'],
    ],
];
