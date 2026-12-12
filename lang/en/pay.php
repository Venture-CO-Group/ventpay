<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — payment',
    'button' => 'Pay :amount',
    'test_mode' => 'Test mode: no real money moves.',
    'mandate_heading' => 'Saving your card',
    'mandate_accept' => 'I agree that :merchant may charge this card later, as described above.',
    'mandate_checkout' => 'I agree that :merchant may save this card and later charge it for :purposes, at most :cap per charge and :per_day, under the card-saving terms (version :version) shown in full on the previous page.',
    'mandate_daily_limit' => 'at most :count charge a day|at most :count charges a day',
    'purposes' => [
        'deposit' => 'Deposit',
        'balance' => 'Balance',
        'full' => 'Full payment',
        'pass' => 'Pass',
    ],
    'states' => [
        'paid' => 'This payment has been made. Thank you.',
        'processing' => 'A payment on this link is being processed. Please do not pay again.',
        'expired' => 'This payment link has expired. Please ask the merchant for a new one.',
        'revoked' => 'This payment link is no longer valid. Please ask the merchant for a new one.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'Payment link used up', 'body' => 'This link opened as many payment pages as it may. Please ask the merchant for a new one.'],
        'done' => ['title' => 'Payment received', 'body' => 'Thank you. You can close this page.'],
        'canceled' => ['title' => 'Payment not completed', 'body' => 'Nothing was charged. Open the link you received again to pay.'],
        'unavailable' => ['title' => 'Payment cannot start now', 'body' => 'Nothing was charged. Please try again in a few minutes.'],
        'not_found' => ['title' => 'Payment link not found', 'body' => 'Please check the link, or ask the merchant for a new one.'],
    ],
];
