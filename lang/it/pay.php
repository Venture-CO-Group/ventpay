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
        'challenge' => ['title' => 'Verifica con la tua banca', 'body' => 'La tua banca vuole verificare questo pagamento. Non è ancora stato addebitato nulla. Continua per completare la verifica.', 'button' => 'Continua con la verifica della banca'],
        'not_found' => ['title' => 'Link di pagamento non trovato', 'body' => 'Controlla il link o chiedine uno nuovo all’esercente.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Paga con una carta salvata',
    'cards_intro' => 'Usa una carta salvata da noi. Viene condivisa con :merchant solo se acconsenti qui sotto.',
    'card_label' => ':brand che termina con :last4, scade :expiry',
    'card_label_no_expiry' => ':brand che termina con :last4',
    'card_button' => 'Paga :amount con questa carta',
    'card_accept' => 'Acconsento che :merchant possa addebitare questa carta in seguito, come descritto nelle condizioni di salvataggio della carta qui sopra.',
    'card_errors' => [
        'mandate_not_accepted' => 'Seleziona la casella per accettare le condizioni prima di pagare.',
        'card_not_available' => 'Questa carta non può essere usata per questo pagamento. Scegline un\'altra.',
        'card_declined' => 'La carta è stata rifiutata. Non è stato addebitato nulla. Prova con un\'altra carta.',
    ],
];
