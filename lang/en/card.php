<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). The base for the
// product locales; every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':merchant – update your card',
    'test_mode' => 'Test mode: no real card or money is affected.',
    'plan' => 'Subscription: :plan',
    'heading' => 'Update your payment card',
    'amount_due' => 'is due and has not been paid yet. With a new card we will try the payment again.',
    'intro' => 'The button takes you to the card page of our payment provider. You enter the card details there, not on this page; :merchant never sees your full card number.',
    'button' => 'Continue to the secure card page',
    'secure' => 'This link can be used once and is valid for 72 hours.',
    'states' => [
        'used' => ['title' => 'Your card has already been updated', 'body' => 'This link has already been used. If you need to change the card again, ask the provider for a new link.'],
        'expired' => ['title' => 'This link has expired', 'body' => 'For security, the link is valid only for a limited time. Ask the provider for a new link.'],
        'not_found' => ['title' => 'Link not found', 'body' => 'Check the link, or ask the provider for a new one.'],
        'unavailable' => ['title' => 'The card page is not available right now', 'body' => 'Nothing has changed. Please try again a little later with the same link.'],
        'done' => ['title' => 'Thank you', 'body' => 'If you saved a card, the payment provider confirms it to us shortly, and we will try any outstanding payment again. You can close this page.'],
        'canceled' => ['title' => 'No change was made', 'body' => 'Your card was not changed. You can start again with the link from your e-mail while it is valid.'],
    ],
];
