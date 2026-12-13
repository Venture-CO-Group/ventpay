<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — Zahlung',
    'button' => 'Bezahlen: :amount',
    'test_mode' => 'Testmodus: Es wird kein echtes Geld bewegt.',
    'mandate_heading' => 'Karte speichern',
    'mandate_accept' => 'Ich stimme zu, dass :merchant diese Karte später wie oben beschrieben belasten darf.',
    'mandate_checkout' => 'Ich stimme zu, dass :merchant diese Karte speichert und später für :purposes belastet, höchstens :cap pro Belastung und :per_day, gemäß den auf der vorherigen Seite vollständig angezeigten Bedingungen (Version :version).',
    'mandate_daily_limit' => 'höchstens :count Belastung pro Tag|höchstens :count Belastungen pro Tag',
    'purposes' => [
        'deposit' => 'Anzahlung',
        'balance' => 'Restbetrag',
        'full' => 'Gesamtbetrag',
        'pass' => 'Abo',
    ],
    'states' => [
        'paid' => 'Diese Zahlung wurde bereits geleistet. Vielen Dank.',
        'processing' => 'Eine Zahlung über diesen Link wird verarbeitet. Bitte nicht erneut bezahlen.',
        'expired' => 'Dieser Zahlungslink ist abgelaufen. Bitte fordern Sie beim Händler einen neuen an.',
        'revoked' => 'Dieser Zahlungslink ist nicht mehr gültig. Bitte fordern Sie beim Händler einen neuen an.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'Zahlungslink aufgebraucht', 'body' => 'Dieser Link hat so viele Zahlungsseiten geöffnet, wie er darf. Bitte fordern Sie beim Händler einen neuen an.'],
        'done' => ['title' => 'Zahlung erhalten', 'body' => 'Vielen Dank. Sie können diese Seite schließen.'],
        'canceled' => ['title' => 'Zahlung nicht abgeschlossen', 'body' => 'Es wurde nichts belastet. Öffnen Sie den erhaltenen Link erneut, um zu bezahlen.'],
        'unavailable' => ['title' => 'Zahlung kann gerade nicht starten', 'body' => 'Es wurde nichts belastet. Bitte versuchen Sie es in einigen Minuten erneut.'],
        'challenge' => ['title' => 'Bestätigung bei Ihrer Bank', 'body' => 'Ihre Bank möchte die Zahlung bestätigen. Es wurde noch nichts belastet. Fahren Sie mit der Bestätigung fort.', 'button' => 'Weiter zur Bestätigung der Bank'],
        'not_found' => ['title' => 'Zahlungslink nicht gefunden', 'body' => 'Bitte prüfen Sie den Link oder fordern Sie beim Händler einen neuen an.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Mit gespeicherter Karte zahlen',
    'cards_intro' => 'Nutzen Sie eine bei uns gespeicherte Karte. :merchant erhält sie nur, wenn Sie unten zustimmen.',
    'card_label' => ':brand, endet auf :last4, gültig bis :expiry',
    'card_label_no_expiry' => ':brand, endet auf :last4',
    'card_button' => ':amount mit dieser Karte zahlen',
    'card_accept' => 'Ich stimme zu, dass :merchant diese Karte später gemäß den oben beschriebenen Bedingungen zur Kartenspeicherung belasten darf.',
    'card_errors' => [
        'mandate_not_accepted' => 'Bitte setzen Sie vor der Zahlung das Häkchen, um den Bedingungen zuzustimmen.',
        'card_not_available' => 'Diese Karte kann für diese Zahlung nicht verwendet werden. Bitte wählen Sie eine andere.',
        'card_declined' => 'Die Karte wurde abgelehnt. Es wurde nichts belastet. Bitte versuchen Sie eine andere Karte.',
    ],
];
