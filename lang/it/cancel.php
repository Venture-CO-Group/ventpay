<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). Same keys and
// placeholders as lang/en/cancel.php (CancellationFlowTest).
return [
    'title' => ':service – disdici l’abbonamento',
    'test_mode' => 'Modalità di prova: nessun abbonamento reale né denaro reale è coinvolto.',
    'heading' => 'Disdici il tuo abbonamento',
    'plan' => 'Piano: :plan',
    'access' => [
        'default' => 'Se disdici, il tuo abbonamento termina il :date. Fino ad allora puoi usare tutto come prima.',
        'paused' => 'Il tuo abbonamento è attualmente in pausa. Se disdici, non riprenderà e terminerà il :date.',
    ],
    'money' => [
        'none' => 'Dopo la disdetta non addebiteremo altri importi. Gli importi dei periodi già pagati non vengono rimborsati.',
        'period' => 'L’importo del periodo in corso verrà ancora fatturato alla fine del periodo; dopo non addebiteremo altri importi.',
        'usage' => 'Il tuo consumo nel periodo in corso verrà ancora fatturato alla fine del periodo; dopo non addebiteremo altri importi. Gli importi già pagati non vengono rimborsati.',
    ],
    'money_past_due' => 'La disdetta non cancella gli importi già scaduti e non ancora pagati.',
    'statutory' => 'La disdetta non pregiudica il diritto di recesso né gli altri diritti previsti dalla legge.',
    'reason' => [
        'label' => 'Perché disdici? (facoltativo)',
        'none' => 'Preferisco non rispondere',
        'text_label' => 'Commento (facoltativo)',
        'text_hint' => 'Al massimo 500 caratteri. Non inserire dati personali. Conserviamo il commento per due anni, poi lo cancelliamo.',
    ],
    'reasons' => [
        'too_expensive' => 'Troppo caro',
        'not_using' => 'Non lo uso abbastanza',
        'missing_features' => 'Manca una funzione di cui ho bisogno',
        'switching_service' => 'Passo a un altro servizio',
        'technical_issues' => 'Problemi tecnici',
        'temporary_pause' => 'Non mi serve per un po’',
        'other' => 'Altro',
    ],
    'offer' => [
        'heading' => 'Un’offerta se resti',
        'intro' => 'Se non disdici, ti offriamo questo sconto: :discount. Non sei obbligato ad accettarlo: la disdetta resta un solo pulsante.',
        'discount' => ':benefit :duration',
        'percent' => 'sconto del :percent',
        'amount' => 'sconto di :amount',
        'duration' => [
            'once' => 'sulla prossima fattura',
            'repeating' => 'per il prossimo periodo di fatturazione|per i prossimi :count periodi di fatturazione',
            'forever' => 'per tutta la durata dell’abbonamento',
        ],
        'accept' => 'Resto e uso lo sconto',
        'unavailable' => 'Questa offerta non è più disponibile. Puoi comunque disdire.',
    ],
    'cancel_button' => 'Disdici il mio abbonamento',
    'back' => 'Indietro, senza disdire',
    'done' => [
        'cancelled' => [
            'title' => 'Il tuo abbonamento è disdetto',
            'body' => 'Il tuo abbonamento termina il :date. Fino ad allora puoi usare tutto come prima.',
            'resume' => 'Se cambi idea, la disdetta può essere revocata prima di quella data. Rivolgiti al fornitore.',
        ],
        'offer_accepted' => [
            'title' => 'Grazie per essere rimasto',
            'body' => 'Lo sconto è registrato: :discount. Il tuo abbonamento continua senza modifiche.',
        ],
        'close' => 'Puoi chiudere questa pagina.',
        'back' => 'Torna al servizio',
    ],
    'states' => [
        'used' => ['title' => 'Questo link è già stato usato', 'body' => 'Con questo link è già stata registrata una disdetta o un’offerta accettata. Per modificare qualcosa, chiedi un nuovo link al fornitore.'],
        'expired' => ['title' => 'Il link è scaduto', 'body' => 'Per sicurezza il link è valido solo per poco tempo. Chiedi un nuovo link al fornitore; anche così la disdetta è un solo passaggio.'],
        'not_found' => ['title' => 'Link non trovato', 'body' => 'Controlla il link o chiedine uno nuovo al fornitore.'],
    ],
];
