<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). Same keys and
// placeholders as the base locale.
return [
    'title' => ':merchant – Karte aktualisieren',
    'test_mode' => 'Testmodus: Keine echte Karte und kein echtes Geld betroffen.',
    'plan' => 'Abonnement: :plan',
    'heading' => 'Zahlungskarte aktualisieren',
    'amount_due' => 'ist fällig und noch nicht bezahlt. Mit einer neuen Karte versuchen wir die Zahlung erneut.',
    'intro' => 'Die Schaltfläche führt Sie zur Kartenseite unseres Zahlungsdienstleisters. Sie geben die Kartendaten dort ein, nicht auf dieser Seite; :merchant sieht Ihre vollständige Kartennummer nie.',
    'button' => 'Weiter zur sicheren Kartenseite',
    'secure' => 'Dieser Link kann einmal verwendet werden und ist 72 Stunden gültig.',
    'states' => [
        'used' => ['title' => 'Ihre Karte wurde bereits aktualisiert', 'body' => 'Dieser Link wurde bereits verwendet. Wenn Sie die Karte erneut ändern möchten, fordern Sie beim Anbieter einen neuen Link an.'],
        'expired' => ['title' => 'Dieser Link ist abgelaufen', 'body' => 'Aus Sicherheitsgründen ist der Link nur begrenzt gültig. Fordern Sie beim Anbieter einen neuen Link an.'],
        'not_found' => ['title' => 'Link nicht gefunden', 'body' => 'Prüfen Sie den Link oder fordern Sie beim Anbieter einen neuen an.'],
        'unavailable' => ['title' => 'Die Kartenseite ist gerade nicht erreichbar', 'body' => 'Es hat sich nichts geändert. Bitte versuchen Sie es etwas später mit demselben Link erneut.'],
        'done' => ['title' => 'Vielen Dank', 'body' => 'Wenn Sie eine Karte gespeichert haben, bestätigt der Zahlungsdienstleister sie uns in Kürze, und wir versuchen eine offene Zahlung erneut. Sie können diese Seite schließen.'],
        'canceled' => ['title' => 'Es wurde nichts geändert', 'body' => 'Ihre Karte wurde nicht geändert. Solange der Link aus Ihrer E-Mail gültig ist, können Sie damit neu beginnen.'],
    ],
];
