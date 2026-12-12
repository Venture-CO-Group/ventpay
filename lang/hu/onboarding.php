<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — fizetési fiók beállítása',
    'intro' => ':merchant itt állítja be a fizetési fiókját: vállalkozási adatok, képviselő, bankszámla. Néhány perc.',
    'start' => 'Beállítás indítása',
    'back' => 'Vissza az alkalmazásba',
    'webview_title' => 'Nyisd meg az oldalt a böngészőben',
    'webview_body' => 'Ez az oldal az alkalmazáson belül nem fut. Nyisd meg a rendszerböngészőben (Safari vagy Chrome) — az alkalmazás ezt teszi, ha onnan újra elindítod a beállítást.',
    'test_mode' => 'Teszt mód: valódi fiók nem jön létre.',
    'page' => [
        'loading' => 'Betöltés…',
        'failed' => 'A beállítás nem töltődött be. Ellenőrizd a kapcsolatot, és próbáld újra.',
        'gone' => 'A beállítási oldal lejárt. Indítsd újra az alkalmazásból.',
        'retry' => 'Újra',
        'back' => 'Vissza az alkalmazásba',
        'done' => 'Kész — vissza az alkalmazásba',
        'test_mode' => 'Teszt mód: valódi fiók nem jön létre.',
        'no_component' => 'Teszt-driver: nincs megjeleníthető beállítási űrlap.',
    ],
    'messages' => [
        'gone' => ['title' => 'A beállítási link már nem érvényes', 'body' => 'Ezt a linket már használták, vagy lejárt. Indítsd újra a beállítást az alkalmazásból.'],
        'unavailable' => ['title' => 'A beállítás most nem érhető el', 'body' => 'Próbáld újra később, vagy fordulj az alkalmazás ügyfélszolgálatához.'],
        'not_found' => ['title' => 'A beállítási link nem található', 'body' => 'Indítsd újra a beállítást az alkalmazásból.'],
        'webview' => ['title' => 'Nyisd meg az oldalt a böngészőben', 'body' => 'Ez az oldal az alkalmazáson belül nem fut. Indítsd újra a beállítást az alkalmazásból.'],
    ],
];
