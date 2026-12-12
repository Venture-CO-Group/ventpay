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
        'not_found' => ['title' => 'Zahlungslink nicht gefunden', 'body' => 'Bitte prüfen Sie den Link oder fordern Sie beim Händler einen neuen an.'],
    ],
];
