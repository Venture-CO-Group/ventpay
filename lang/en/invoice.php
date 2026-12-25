<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). The base for the
// product locales; every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – invoice',
    'test_mode' => 'Test mode: this is not a real invoice and no real money is involved.',
    'heading' => 'Invoice',
    'number' => 'Invoice number',
    'issued_on' => 'Issue date',
    'due_on' => 'Due date',
    'status_label' => 'Status',
    'not_issued' => 'This document is being issued. The invoice number and the PDF appear here once it is issued.',
    'items' => 'Items',
    'net' => 'Net',
    'tax' => 'VAT',
    'gross' => 'Gross',
    'net_total' => 'Net total',
    'tax_total' => 'VAT total',
    'gross_total' => 'Total (gross)',
    'download' => 'Download the invoice (PDF)',
    'pdf_not_ready' => 'The invoice PDF is being prepared. Please check back a little later with the same link.',
    'buyer_note' => 'This page shows only what is needed to identify the document. The buyer and seller details are on the PDF.',
    'status' => [
        'open' => 'Awaiting payment',
        'paid' => 'Paid',
        'void' => 'Voided',
        'uncollectible' => 'Uncollectible',
        'credited' => 'Credited',
        'draft' => 'Being prepared',
    ],
    'kind' => [
        'subscription' => 'Subscription',
        'proration_credit' => 'Proration credit',
        'proration_debit' => 'Proration charge',
        'usage' => 'Usage',
        'one_time' => 'One-time charge',
        'discount' => 'Discount',
        'token_package' => 'Token package',
    ],
    'states' => [
        'not_found' => ['title' => 'Link not found', 'body' => 'Check the link, or ask the provider for a new one. Links are valid for 90 days.'],
        'pdf_unavailable' => ['title' => 'The PDF is not available yet', 'body' => 'The invoice has not been issued or filed yet. Nothing is wrong: please try again a little later with the same link.'],
    ],
];
