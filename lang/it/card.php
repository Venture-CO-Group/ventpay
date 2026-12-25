<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). Same keys and
// placeholders as the base locale.
return [
    'title' => ':merchant – aggiorna la tua carta',
    'test_mode' => 'Modalità di prova: nessuna carta né denaro reali sono coinvolti.',
    'plan' => 'Abbonamento: :plan',
    'heading' => 'Aggiorna la tua carta di pagamento',
    'amount_due' => 'è dovuto e non è ancora stato pagato. Con una nuova carta riproveremo il pagamento.',
    'intro' => 'Il pulsante ti porta alla pagina carta del nostro fornitore di pagamento. Inserisci lì i dati della carta, non in questa pagina; :merchant non vede mai il numero completo della tua carta.',
    'button' => 'Continua alla pagina carta sicura',
    'secure' => 'Questo link è utilizzabile una sola volta ed è valido 72 ore.',
    'states' => [
        'used' => ['title' => 'La tua carta è già stata aggiornata', 'body' => 'Questo link è già stato utilizzato. Per cambiare di nuovo la carta, chiedi un nuovo link al fornitore.'],
        'expired' => ['title' => 'Questo link è scaduto', 'body' => 'Per sicurezza il link è valido solo per un tempo limitato. Chiedi un nuovo link al fornitore.'],
        'not_found' => ['title' => 'Link non trovato', 'body' => 'Controlla il link o chiedine uno nuovo al fornitore.'],
        'unavailable' => ['title' => 'La pagina carta non è disponibile al momento', 'body' => 'Non è cambiato nulla. Riprova un po’ più tardi con lo stesso link.'],
        'done' => ['title' => 'Grazie', 'body' => 'Se hai salvato una carta, il fornitore di pagamento ce la conferma a breve e riproveremo un eventuale pagamento in sospeso. Puoi chiudere questa pagina.'],
        'canceled' => ['title' => 'Nessuna modifica', 'body' => 'La tua carta non è stata modificata. Finché è valido, puoi ricominciare con il link ricevuto via e-mail.'],
    ],
];
