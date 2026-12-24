<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). Written by Claude
// at the owner's request (HUMAN-QUEUE #129, 2026-12-24): plain, neutral, no
// pressure — the offer is one option beside an equally weighted cancel
// button, and the page says when access ends and what happens to money.
// Every product locale carries the same keys and placeholders
// (CancellationFlowTest).
return [
    'title' => ':service – előfizetés lemondása',
    'test_mode' => 'Teszt mód: valódi előfizetés és valódi pénz nem érintett.',
    'heading' => 'Előfizetés lemondása',
    'plan' => 'Csomag: :plan',
    'access' => [
        'default' => 'Ha lemondja, az előfizetése :date napján megszűnik. Addig mindent ugyanúgy használhat.',
        'paused' => 'Az előfizetése most szünetel. Ha lemondja, nem indul újra, és :date napján megszűnik.',
    ],
    'money' => [
        'none' => 'A lemondás után újabb díjat nem számítunk fel. A már kifizetett időszak díját nem térítjük vissza.',
        'period' => 'A folyó időszak díját a periódus végén még kiszámlázzuk; ezután újabb díjat nem számítunk fel.',
        'usage' => 'A folyó időszak használatalapú díját a periódus végén még kiszámlázzuk; ezután újabb díjat nem számítunk fel. A már kifizetett díjat nem térítjük vissza.',
    ],
    'money_past_due' => 'A már esedékes, még ki nem fizetett díjat a lemondás nem törli.',
    'statutory' => 'Ha jogszabály alapján elállási vagy más joga van, azt a lemondás nem érinti.',
    'reason' => [
        'label' => 'Miért mond le? (nem kötelező)',
        'none' => 'Nem adok meg indokot',
        'text_label' => 'Megjegyzés (nem kötelező)',
        'text_hint' => 'Legfeljebb 500 karakter. Kérjük, ne írjon ide személyes adatot. A megjegyzést két évig őrizzük meg, utána töröljük.',
    ],
    'reasons' => [
        'too_expensive' => 'Túl drága',
        'not_using' => 'Nem használom eleget',
        'missing_features' => 'Hiányzik egy funkció, amire szükségem van',
        'switching_service' => 'Másik szolgáltatásra váltok',
        'technical_issues' => 'Technikai problémák',
        'temporary_pause' => 'Csak egy ideig nincs rá szükségem',
        'other' => 'Egyéb',
    ],
    'offer' => [
        'heading' => 'Ajánlat, ha maradna',
        'intro' => 'Ha nem mond le, ezt a kedvezményt adjuk: :discount. Nem kötelező elfogadni: a lemondáshoz továbbra is elég egy kattintás.',
        'discount' => ':benefit :duration',
        'percent' => ':percent kedvezmény',
        'amount' => ':amount kedvezmény',
        'duration' => [
            'once' => 'a következő számlából',
            'repeating' => 'a következő :count számlázási időszakban|a következő :count számlázási időszakban',
            'forever' => 'amíg az előfizetés tart',
        ],
        'accept' => 'Maradok, kérem a kedvezményt',
        'unavailable' => 'Ez az ajánlat már nem érhető el. A lemondás továbbra is lehetséges.',
    ],
    'cancel_button' => 'Lemondom az előfizetést',
    'back' => 'Vissza, nem mondok le',
    'done' => [
        'cancelled' => [
            'title' => 'Lemondta az előfizetést',
            'body' => 'Az előfizetése :date napján megszűnik. Addig mindent ugyanúgy használhat.',
            'resume' => 'Ha meggondolja magát, a lemondás ezen időpont előtt visszavonható. Ehhez keresse a szolgáltatót.',
        ],
        'offer_accepted' => [
            'title' => 'Köszönjük, hogy marad',
            'body' => 'A kedvezményt rögzítettük: :discount. Az előfizetése változatlanul folytatódik.',
        ],
        'close' => 'Az oldalt bezárhatja.',
        'back' => 'Vissza a szolgáltatáshoz',
    ],
    'states' => [
        'used' => ['title' => 'Ezt a linket már felhasználták', 'body' => 'A lemondás vagy az ajánlat elfogadása már megtörtént ezen a linken. Ha valamit módosítana, kérjen új linket a szolgáltatótól.'],
        'expired' => ['title' => 'A link lejárt', 'body' => 'Biztonsági okból a link csak rövid ideig érvényes. Kérjen új linket a szolgáltatótól; a lemondás azzal is egy lépés.'],
        'not_found' => ['title' => 'A link nem található', 'body' => 'Ellenőrizze a linket, vagy kérjen újat a szolgáltatótól.'],
    ],
];
