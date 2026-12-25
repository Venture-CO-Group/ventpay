<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – fattura',
    'test_mode' => 'Modalità di prova: questa non è una fattura reale e non si muove denaro reale.',
    'heading' => 'Fattura',
    'number' => 'Numero fattura',
    'issued_on' => 'Data di emissione',
    'due_on' => 'Data di scadenza',
    'status_label' => 'Stato',
    'not_issued' => 'Il documento è in corso di emissione. Il numero di fattura e il PDF compariranno qui dopo l’emissione.',
    'items' => 'Voci',
    'net' => 'Netto',
    'tax' => 'IVA',
    'gross' => 'Lordo',
    'net_total' => 'Totale netto',
    'tax_total' => 'Totale IVA',
    'gross_total' => 'Totale (lordo)',
    'download' => 'Scarica la fattura (PDF)',
    'pdf_not_ready' => 'Il PDF della fattura è in preparazione. Riprova tra poco con lo stesso link.',
    'buyer_note' => 'Questa pagina mostra solo ciò che serve a identificare il documento. I dati di acquirente e venditore sono nel PDF.',
    'status' => [
        'open' => 'In attesa di pagamento',
        'paid' => 'Pagata',
        'void' => 'Annullata',
        'uncollectible' => 'Inesigibile',
        'credited' => 'Accreditata',
        'draft' => 'In preparazione',
    ],
    'kind' => [
        'subscription' => 'Abbonamento',
        'proration_credit' => 'Accredito proporzionale',
        'proration_debit' => 'Addebito proporzionale',
        'usage' => 'Consumo',
        'one_time' => 'Addebito una tantum',
        'discount' => 'Sconto',
        'token_package' => 'Pacchetto di token',
    ],
    'states' => [
        'not_found' => ['title' => 'Link non trovato', 'body' => 'Controlla il link oppure chiedine uno nuovo al fornitore. I link sono validi 90 giorni.'],
        'pdf_unavailable' => ['title' => 'Il PDF non è ancora disponibile', 'body' => 'La fattura non è ancora stata emessa o archiviata. Non c’è alcun errore: riprova tra poco con lo stesso link.'],
    ],
];
