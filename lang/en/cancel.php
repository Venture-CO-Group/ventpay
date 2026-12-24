<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). The base for the
// product locales; the Hungarian text is the primary one (HUMAN-QUEUE #129).
// Every product locale carries the same keys and placeholders
// (CancellationFlowTest).
return [
    'title' => ':service – cancel subscription',
    'test_mode' => 'Test mode: no real subscription or money is affected.',
    'heading' => 'Cancel your subscription',
    'plan' => 'Plan: :plan',
    'access' => [
        'default' => 'If you cancel, your subscription ends on :date. Until then you can use everything as before.',
        'paused' => 'Your subscription is currently paused. If you cancel, it will not restart, and it ends on :date.',
    ],
    'money' => [
        'none' => 'After you cancel, we will not charge any further fees. Fees for periods already paid are not refunded.',
        'period' => 'The fee for the current period will still be invoiced at the end of the period; after that, no further fees are charged.',
        'usage' => 'Your usage in the current period will still be invoiced at the end of the period; after that, no further fees are charged. Fees already paid are not refunded.',
    ],
    'money_past_due' => 'Cancelling does not remove fees that are already due and still unpaid.',
    'statutory' => 'Any right of withdrawal or other right you have by law is not affected by cancelling.',
    'reason' => [
        'label' => 'Why are you cancelling? (optional)',
        'none' => 'I prefer not to say',
        'text_label' => 'Comment (optional)',
        'text_hint' => 'Up to 500 characters. Please do not include personal data. We keep the comment for two years, then delete it.',
    ],
    'reasons' => [
        'too_expensive' => 'Too expensive',
        'not_using' => 'I do not use it enough',
        'missing_features' => 'A feature I need is missing',
        'switching_service' => 'I am switching to another service',
        'technical_issues' => 'Technical problems',
        'temporary_pause' => 'I only need a break',
        'other' => 'Other',
    ],
    'offer' => [
        'heading' => 'An offer if you stay',
        'intro' => 'If you do not cancel, we offer you this discount: :discount. You do not have to accept it: cancelling is still a single button.',
        'discount' => ':benefit :duration',
        'percent' => ':percent off',
        'amount' => ':amount off',
        'duration' => [
            'once' => 'your next bill',
            'repeating' => 'for the next billing period|for the next :count billing periods',
            'forever' => 'for as long as the subscription lasts',
        ],
        'accept' => 'Stay and take the discount',
        'unavailable' => 'This offer is no longer available. You can still cancel.',
    ],
    'cancel_button' => 'Cancel my subscription',
    'back' => 'Go back without cancelling',
    'done' => [
        'cancelled' => [
            'title' => 'Your subscription is cancelled',
            'body' => 'Your subscription ends on :date. Until then you can use everything as before.',
            'resume' => 'If you change your mind, the cancellation can be withdrawn before that date. Please contact the provider.',
        ],
        'offer_accepted' => [
            'title' => 'Thank you for staying',
            'body' => 'Your discount is recorded: :discount. Your subscription continues unchanged.',
        ],
        'close' => 'You can close this page.',
        'back' => 'Back to the service',
    ],
    'states' => [
        'used' => ['title' => 'This link has already been used', 'body' => 'A cancellation or an accepted offer has already been recorded with this link. To change anything, ask the provider for a new link.'],
        'expired' => ['title' => 'This link has expired', 'body' => 'For security, the link is valid only for a short time. Ask the provider for a new link; cancelling with it is still one step.'],
        'not_found' => ['title' => 'Link not found', 'body' => 'Check the link, or ask the provider for a new one.'],
    ],
];
