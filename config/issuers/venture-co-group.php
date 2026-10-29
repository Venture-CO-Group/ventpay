<?php

declare(strict_types=1);

/*
 * Számlakibocsátó: Venture CO Group Kft. — the default issuer since
 * 2026-10-28 (owner decision D4, HUMAN-QUEUE #141, #111): one Számlázz.hu
 * account, Vemoa's provider plans invoiced from it. Venture CO Scribers Kft.
 * (config/issuers/venture-co-scribers.php) was the earlier default.
 *
 * Company facts only — no secret belongs here. The data is the one Vemoa
 * already publishes as its operator (vemlo `config/vemoa.php` `operator`,
 * its ÁSZF and privacy notice); the bank account and the EU VAT number came
 * from the owner on 2026-10-28. A field left as <KITÖLTENDŐ> is listed by the
 * Null invoicer's preview and fails `ventpay:verify-deployment` once
 * INVOICING_LIVE is on. The Számlázz.hu invoicer does NOT read this file: its
 * seller block comes from the account behind the agent key, so the two must
 * match — a person checks it before INVOICING_LIVE (#110, #111).
 */
return [
    'name' => 'Venture CO Group Kft.',
    'address' => [
        'postal_code' => '1036',
        'city' => 'Budapest',
        'street' => 'Pacsirtamező utca 65. VI. em. 4. ajtó',
        'country' => 'HU',
    ],
    // Adószám
    'tax_number' => '32687062-1-41',
    // Közösségi adószám — given by the owner, 2026-10-28 (HUMAN-QUEUE #111).
    'eu_vat_number' => 'HU32687062',
    // Cégjegyzékszám
    'company_registration_number' => '01-09-437392',
    // Bankszámlaszám — given by the owner, 2026-10-28 (HUMAN-QUEUE #111).
    'bank_account' => '12072552-02017439-00100003',
];
