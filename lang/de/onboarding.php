<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — Zahlungskonto einrichten',
    'intro' => ':merchant richtet hier sein Zahlungskonto ein: Unternehmensdaten, Vertreter, Bankkonto. Es dauert einige Minuten.',
    'start' => 'Einrichtung starten',
    'back' => 'Zurück zur App',
    'webview_title' => 'Öffnen Sie diese Seite im Browser',
    'webview_body' => 'Diese Seite läuft nicht innerhalb der App. Öffnen Sie sie im Systembrowser (Safari oder Chrome) — die App tut das, wenn Sie die Einrichtung dort erneut starten.',
    'test_mode' => 'Testmodus: Es wird kein echtes Konto erstellt.',
    'page' => [
        'loading' => 'Wird geladen…',
        'failed' => 'Die Einrichtung konnte nicht geladen werden. Prüfen Sie Ihre Verbindung und versuchen Sie es erneut.',
        'gone' => 'Diese Einrichtungsseite ist abgelaufen. Starten Sie erneut aus der App.',
        'retry' => 'Erneut versuchen',
        'back' => 'Zurück zur App',
        'done' => 'Fertig — zurück zur App',
        'test_mode' => 'Testmodus: Es wird kein echtes Konto erstellt.',
        'no_component' => 'Testtreiber: Es gibt kein Einrichtungsformular.',
    ],
    'messages' => [
        'gone' => ['title' => 'Einrichtungslink nicht mehr gültig', 'body' => 'Dieser Link wurde bereits verwendet oder ist abgelaufen. Starten Sie die Einrichtung erneut aus der App.'],
        'unavailable' => ['title' => 'Einrichtung derzeit nicht verfügbar', 'body' => 'Bitte versuchen Sie es später erneut oder wenden Sie sich an den Support der App.'],
        'not_found' => ['title' => 'Einrichtungslink nicht gefunden', 'body' => 'Bitte starten Sie die Einrichtung erneut aus der App.'],
        'webview' => ['title' => 'Öffnen Sie diese Seite im Browser', 'body' => 'Diese Seite läuft nicht innerhalb der App. Starten Sie die Einrichtung erneut aus der App.'],
    ],
];
