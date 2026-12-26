<?php

declare(strict_types=1);

// The per-currency statements' files (M7.11): CSV and PDF carry these words.
// English is the base; Hungarian is lang/hu/statement.php. Same keys in both.
return [
    'title' => 'Statement :currency :period',
    'section' => 'Account statement in :currency',
    'world' => [
        'live' => 'LIVE data',
        'test' => 'TEST data (not real money)',
    ],
    'period' => [
        'closed' => 'Period :period: closed',
        'open' => 'Period :period: open (not closed)',
    ],
    'sign' => 'Amounts in :currency as booked, never converted; debit minus credit, a credit balance is negative',
    'generated' => 'Generated :at',
    'account' => 'Account',
    'name' => 'Name',
    'opening' => 'Opening balance',
    'debits' => 'Debits',
    'credits' => 'Credits',
    'closing' => 'Closing balance',
    'total' => 'Total',
    'none' => 'No balance and no movement in this currency',
    'balances' => 'The statement balances: opening and closing sum to zero, debits equal credits',
    'unbalanced' => 'WARNING: the statement does not balance',
    'withheld' => 'WARNING: entries in this period are still being settled; request the statement again',
];
