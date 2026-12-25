<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – Rechnung',
    'test_mode' => 'Testmodus: Dies ist keine echte Rechnung, und es wird kein echtes Geld bewegt.',
    'heading' => 'Rechnung',
    'number' => 'Rechnungsnummer',
    'issued_on' => 'Rechnungsdatum',
    'due_on' => 'Fälligkeitsdatum',
    'status_label' => 'Status',
    'not_issued' => 'Das Dokument wird gerade ausgestellt. Rechnungsnummer und PDF erscheinen hier nach der Ausstellung.',
    'items' => 'Positionen',
    'net' => 'Netto',
    'tax' => 'USt.',
    'gross' => 'Brutto',
    'net_total' => 'Netto gesamt',
    'tax_total' => 'USt. gesamt',
    'gross_total' => 'Gesamtbetrag (brutto)',
    'download' => 'Rechnung herunterladen (PDF)',
    'pdf_not_ready' => 'Das PDF der Rechnung wird noch erstellt. Bitte schauen Sie mit demselben Link etwas später wieder vorbei.',
    'buyer_note' => 'Diese Seite zeigt nur, was zur Identifizierung des Dokuments nötig ist. Die Angaben zu Käufer und Verkäufer stehen im PDF.',
    'status' => [
        'open' => 'Zahlung ausstehend',
        'paid' => 'Bezahlt',
        'void' => 'Storniert',
        'uncollectible' => 'Uneinbringlich',
        'credited' => 'Gutgeschrieben',
        'draft' => 'In Vorbereitung',
    ],
    'kind' => [
        'subscription' => 'Abonnement',
        'proration_credit' => 'Anteilige Gutschrift',
        'proration_debit' => 'Anteilige Belastung',
        'usage' => 'Nutzung',
        'one_time' => 'Einmalige Gebühr',
        'discount' => 'Rabatt',
        'token_package' => 'Token-Paket',
    ],
    'states' => [
        'not_found' => ['title' => 'Link nicht gefunden', 'body' => 'Prüfen Sie den Link oder fordern Sie beim Anbieter einen neuen an. Links sind 90 Tage gültig.'],
        'pdf_unavailable' => ['title' => 'Das PDF ist noch nicht verfügbar', 'body' => 'Die Rechnung wurde noch nicht ausgestellt oder abgelegt. Es ist nichts falsch: Bitte versuchen Sie es mit demselben Link etwas später erneut.'],
    ],
];
