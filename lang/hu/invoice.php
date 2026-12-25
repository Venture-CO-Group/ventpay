<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – számla',
    'test_mode' => 'Teszt mód: ez nem valódi számla, és valódi pénz nem mozog.',
    'heading' => 'Számla',
    'number' => 'Számlaszám',
    'issued_on' => 'Kiállítás dátuma',
    'due_on' => 'Fizetési határidő',
    'status_label' => 'Állapot',
    'not_issued' => 'A bizonylat kiállítása folyamatban van. A számlaszám és a PDF a kiállítás után itt jelenik meg.',
    'items' => 'Tételek',
    'net' => 'Nettó',
    'tax' => 'ÁFA',
    'gross' => 'Bruttó',
    'net_total' => 'Nettó összesen',
    'tax_total' => 'ÁFA összesen',
    'gross_total' => 'Fizetendő (bruttó)',
    'download' => 'A számla letöltése (PDF)',
    'pdf_not_ready' => 'A számla PDF-je még készül. Kérjük, nézzen vissza kicsit később ugyanezzel a linkkel.',
    'buyer_note' => 'Ez az oldal csak a bizonylat azonosításához szükséges adatokat mutatja. A vevő és az eladó adatai a PDF-ben találhatók.',
    'status' => [
        'open' => 'Fizetésre vár',
        'paid' => 'Kifizetve',
        'void' => 'Érvénytelenítve',
        'uncollectible' => 'Behajthatatlan',
        'credited' => 'Jóváírva',
        'draft' => 'Előkészítés alatt',
    ],
    'kind' => [
        'subscription' => 'Előfizetés',
        'proration_credit' => 'Időarányos jóváírás',
        'proration_debit' => 'Időarányos terhelés',
        'usage' => 'Használat',
        'one_time' => 'Egyszeri díj',
        'discount' => 'Kedvezmény',
        'token_package' => 'Tokencsomag',
    ],
    'states' => [
        'not_found' => ['title' => 'A link nem található', 'body' => 'Ellenőrizze a linket, vagy kérjen újat a szolgáltatótól. A linkek 90 napig érvényesek.'],
        'pdf_unavailable' => ['title' => 'A PDF még nem érhető el', 'body' => 'A számla kiállítása vagy archiválása még nem fejeződött be. Nincs hiba: próbálja újra kicsit később ugyanezzel a linkkel.'],
    ],
];
