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
        'challenge' => ['title' => 'Verification with your bank', 'body' => 'Your bank wants to verify this payment. Nothing has been charged yet. Continue to complete the verification.', 'button' => 'Continue to your bank\'s verification'],
        'not_found' => ['title' => 'Payment link not found', 'body' => 'Please check the link, or ask the merchant for a new one.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Pay with a saved card',
    'cards_intro' => 'Use a card you saved with us. It is shared with :merchant only if you agree below.',
    'card_label' => ':brand ending :last4, expires :expiry',
    'card_label_no_expiry' => ':brand ending :last4',
    'card_button' => 'Pay :amount with this card',
    'card_accept' => 'I agree that :merchant may use this card to charge me later, as described in the card-saving terms above.',
    'card_errors' => [
        'mandate_not_accepted' => 'Please tick the box to agree to the terms before paying.',
        'card_not_available' => 'That card cannot be used for this payment. Please choose another.',
        'card_declined' => 'The card was declined. Nothing was charged. Please try another card.',
    ],
];
