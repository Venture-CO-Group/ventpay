<?php

declare(strict_types=1);

/*
 * Számlakibocsátó: Venture CO Scribers Kft. — NOT the default since 2026-10-28
 * (owner decision D4: Venture CO Group Kft., config/issuers/venture-co-group.php).
 * Kept for the multi-company model: a tenant may still be mapped to it.
 *
 * One file per issuing company (config/issuers/<key>.php); `ventpay.invoicing.
 * default_issuer` names the default, `ventpay.invoicing.tenant_issuers` maps a
 * tenant ID to another one. Company facts only — no secret belongs here.
 *
 * Filled in by the owner on 2026-10-12 (HUMAN-QUEUE #111). A field reset to
 * <KITÖLTENDŐ> or left empty is listed by the Null invoicer's preview. The Számlázz.hu invoicer does NOT read this
 * file: its seller block comes from the account behind the agent key, so these
 * values must match that account - a person checks it before INVOICING_LIVE
 * (HUMAN-QUEUE #110, #111); no code guard enforces it today.
 */
return [
    'name' => 'Venture CO Scribers Kft.',
    'address' => [
        'postal_code' => '2162',
        'city' => 'Őrbottyán',
        'street' => 'Tó utca 113.',
        'country' => 'HU',
    ],
    // Adószám, e.g. 12345678-1-42
    'tax_number' => '28973940-1-13',
    // Közösségi adószám, e.g. HU12345678
    'eu_vat_number' => 'HU28973940',
    // Cégjegyzékszám, e.g. 01-09-123456
    'company_registration_number' => '13-09-231650',
    // Bankszámlaszám (HU IBAN or 3×8 digits)
    'bank_account' => '12072552-01752469-00100001',
];
