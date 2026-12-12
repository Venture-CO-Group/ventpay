<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — payment account setup',
    'intro' => ':merchant sets up its payment account here: business details, representative, bank account. It takes a few minutes.',
    'start' => 'Start setup',
    'back' => 'Back to the app',
    'webview_title' => 'Open this page in your browser',
    'webview_body' => 'This page cannot run inside the app. Open it in the system browser (Safari or Chrome) — the app does this when you start the setup from it again.',
    'test_mode' => 'Test mode: no real account is created.',
    'page' => [
        'loading' => 'Loading…',
        'failed' => 'The setup could not load. Check your connection and try again.',
        'gone' => 'This setup page has expired. Start again from the app.',
        'retry' => 'Try again',
        'back' => 'Back to the app',
        'done' => 'Done — back to the app',
        'test_mode' => 'Test mode: no real account is created.',
        'no_component' => 'Test driver: there is no setup form to show.',
    ],
    'messages' => [
        'gone' => ['title' => 'Setup link no longer valid', 'body' => 'This link was already used or has expired. Start the setup again from the app.'],
        'unavailable' => ['title' => 'Setup is not available now', 'body' => 'Please try again later, or contact the app\'s support.'],
        'not_found' => ['title' => 'Setup link not found', 'body' => 'Please start the setup again from the app.'],
        'webview' => ['title' => 'Open this page in your browser', 'body' => 'This page cannot run inside the app. Start the setup from the app again.'],
    ],
];
