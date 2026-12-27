<?php

declare(strict_types=1);

// A devizánkénti kimutatások fájljai (M7.11): a CSV és a PDF ezeket a szavakat viszi.
// Az angol az alap; ez a magyar változat. Mindkettőben ugyanazok a kulcsok.
return [
    'title' => 'Kimutatás :currency :period',
    'section' => 'Számlakivonat :currency devizában',
    'world' => [
        'live' => 'ÉLŐ adat',
        'test' => 'TESZT adat (nem valódi pénz)',
    ],
    'period' => [
        'closed' => ':period időszak: lezárt',
        'open' => ':period időszak: nyitott (nem lezárt)',
    ],
    'sign' => 'Összegek :currency devizában, ahogy könyvelték, átváltás nélkül; terhelés mínusz jóváírás, a jóváírási egyenleg negatív',
    'generated' => 'Készült: :at',
    'account' => 'Számla',
    'name' => 'Név',
    'opening' => 'Nyitó egyenleg',
    'debits' => 'Terhelés',
    'credits' => 'Jóváírás',
    'closing' => 'Záró egyenleg',
    'total' => 'Összesen',
    'none' => 'Ebben a devizában nincs egyenleg és mozgás',
    'balances' => 'A kimutatás egyensúlyban van: a nyitó és a záró összege nulla, a terhelés egyenlő a jóváírással',
    'unbalanced' => 'FIGYELEM: a kimutatás nincs egyensúlyban',
    'withheld' => 'FIGYELEM: az időszak egyes tételei még rendeződnek; kérd újra a kimutatást',
];
