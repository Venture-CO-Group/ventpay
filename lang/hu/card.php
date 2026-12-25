<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). Written by Claude;
// plain and neutral, like the cancellation page (HUMAN-QUEUE #129). Every
// product locale carries the same keys and placeholders.
return [
    'title' => ':merchant – bankkártya frissítése',
    'test_mode' => 'Teszt mód: valódi kártyát vagy pénzt nem érint.',
    'plan' => 'Előfizetés: :plan',
    'heading' => 'Frissítse a bankkártyáját',
    'amount_due' => 'esedékes, és még nincs kifizetve. Az új kártyával újra megpróbáljuk a terhelést.',
    'intro' => 'A gomb a fizetési szolgáltatónk kártyaoldalára visz. A kártya adatait ott adja meg, nem ezen az oldalon; a teljes kártyaszámot a(z) :merchant nem látja.',
    'button' => 'Tovább a biztonságos kártyaoldalra',
    'secure' => 'A link egyszer használható, és 72 óráig érvényes.',
    'states' => [
        'used' => ['title' => 'A kártyáját már frissítette', 'body' => 'Ezt a linket már felhasználták. Ha ismét kártyát cserélne, kérjen új linket a szolgáltatótól.'],
        'expired' => ['title' => 'A link lejárt', 'body' => 'Biztonsági okból a link csak korlátozott ideig érvényes. Kérjen új linket a szolgáltatótól.'],
        'not_found' => ['title' => 'A link nem található', 'body' => 'Ellenőrizze a linket, vagy kérjen újat a szolgáltatótól.'],
        'unavailable' => ['title' => 'A kártyaoldal most nem érhető el', 'body' => 'Semmi nem változott. Kérjük, próbálja újra kicsit később ugyanezzel a linkkel.'],
        'done' => ['title' => 'Köszönjük', 'body' => 'Ha mentett kártyát, a fizetési szolgáltató hamarosan megerősíti nekünk, és az esetleges tartozást újra megpróbáljuk terhelni. Bezárhatja ezt az oldalt.'],
        'canceled' => ['title' => 'Nem történt változás', 'body' => 'A kártyája nem változott. Amíg érvényes, az e-mailben kapott linkkel újrakezdheti.'],
    ],
];
