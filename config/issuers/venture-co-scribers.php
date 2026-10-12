<?php

declare(strict_types=1);

/*
 * Számlakibocsátó: Venture CO Scribers Kft. — the default issuer.
 *
 * One file per issuing company (config/issuers/<key>.php); `ventpay.invoicing.
 * default_issuer` names the default, `ventpay.invoicing.tenant_issuers` maps a
 * tenant ID to another one. Company facts only — no secret belongs here.
 *
 * <KITÖLTENDŐ>: the owner fills these in (HUMAN-QUEUE, deploy-test-mode). In
 * test mode a missing value blocks nothing: the Null invoicer's preview lists
 * every field still unfilled. The Számlázz.hu invoicer does NOT read this
 * file: its seller block comes from the account behind the agent key, so these
 * values must match that account - a person checks it before INVOICING_LIVE
 * (HUMAN-QUEUE #110, #111); no code guard enforces it today.
 */
return [
    'name' => 'Venture CO Scribers Kft.',
    'address' => [
        'postal_code' => '<KITÖLTENDŐ>',
        'city' => '<KITÖLTENDŐ>',
        'street' => '<KITÖLTENDŐ>',
        'country' => 'HU',
    ],
    // Adószám, e.g. 12345678-1-42
    'tax_number' => '<KITÖLTENDŐ>',
    // Közösségi adószám, e.g. HU12345678
    'eu_vat_number' => '<KITÖLTENDŐ>',
    // Cégjegyzékszám, e.g. 01-09-123456
    'company_registration_number' => '<KITÖLTENDŐ>',
    // Bankszámlaszám (HU IBAN or 3×8 digits)
    'bank_account' => '<KITÖLTENDŐ>',
];
