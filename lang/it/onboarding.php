<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — configurazione del conto di pagamento',
    'intro' => ':merchant configura qui il proprio conto di pagamento: dati aziendali, rappresentante, conto bancario. Richiede pochi minuti.',
    'start' => 'Avvia la configurazione',
    'back' => 'Torna all\'app',
    'webview_title' => 'Apri questa pagina nel browser',
    'webview_body' => 'Questa pagina non funziona all\'interno dell\'app. Aprila nel browser di sistema (Safari o Chrome): l\'app lo fa se riavvii la configurazione da lì.',
    'test_mode' => 'Modalità test: non viene creato alcun conto reale.',
    'page' => [
        'loading' => 'Caricamento…',
        'failed' => 'Impossibile caricare la configurazione. Controlla la connessione e riprova.',
        'gone' => 'Questa pagina di configurazione è scaduta. Ricomincia dall\'app.',
        'retry' => 'Riprova',
        'back' => 'Torna all\'app',
        'done' => 'Fatto — torna all\'app',
        'test_mode' => 'Modalità test: non viene creato alcun conto reale.',
        'no_component' => 'Driver di test: nessun modulo di configurazione da mostrare.',
    ],
    'messages' => [
        'gone' => ['title' => 'Link di configurazione non più valido', 'body' => 'Questo link è già stato usato o è scaduto. Riavvia la configurazione dall\'app.'],
        'unavailable' => ['title' => 'Configurazione non disponibile ora', 'body' => 'Riprova più tardi o contatta l\'assistenza dell\'app.'],
        'not_found' => ['title' => 'Link di configurazione non trovato', 'body' => 'Riavvia la configurazione dall\'app.'],
        'webview' => ['title' => 'Apri questa pagina nel browser', 'body' => 'Questa pagina non funziona all\'interno dell\'app. Riavvia la configurazione dall\'app.'],
    ],
];
