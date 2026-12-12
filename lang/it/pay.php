<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — pagamento',
    'button' => 'Paga :amount',
    'test_mode' => 'Modalità test: nessun denaro reale viene addebitato.',
    'mandate_heading' => 'Salvataggio della carta',
    'mandate_accept' => 'Acconsento che :merchant addebiti questa carta in seguito, come descritto sopra.',
    'mandate_checkout' => 'Acconsento che :merchant salvi questa carta e la addebiti in seguito per :purposes, al massimo :cap per addebito e :per_day, secondo le condizioni (versione :version) mostrate per intero nella pagina precedente.',
    'mandate_daily_limit' => 'al massimo :count addebito al giorno|al massimo :count addebiti al giorno',
    'purposes' => [
        'deposit' => 'Acconto',
        'balance' => 'Saldo',
        'full' => 'Pagamento completo',
        'pass' => 'Abbonamento',
    ],
    'states' => [
        'paid' => 'Questo pagamento è già stato effettuato. Grazie.',
        'processing' => 'Un pagamento su questo link è in elaborazione. Non pagare di nuovo.',
        'expired' => 'Questo link di pagamento è scaduto. Chiedine uno nuovo all’esercente.',
        'revoked' => 'Questo link di pagamento non è più valido. Chiedine uno nuovo all’esercente.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'Link di pagamento esaurito', 'body' => 'Questo link ha aperto tutte le pagine di pagamento consentite. Chiedi un nuovo link al commerciante.'],
        'done' => ['title' => 'Pagamento ricevuto', 'body' => 'Grazie. Puoi chiudere questa pagina.'],
        'canceled' => ['title' => 'Pagamento non completato', 'body' => 'Non è stato addebitato nulla. Riapri il link ricevuto per pagare.'],
        'unavailable' => ['title' => 'Il pagamento non può iniziare ora', 'body' => 'Non è stato addebitato nulla. Riprova tra qualche minuto.'],
        'not_found' => ['title' => 'Link di pagamento non trovato', 'body' => 'Controlla il link o chiedine uno nuovo all’esercente.'],
    ],
];
