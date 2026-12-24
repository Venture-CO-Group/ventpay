<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). Same keys and
// placeholders as lang/en/cancel.php (CancellationFlowTest).
return [
    'title' => ':service – Abonnement kündigen',
    'test_mode' => 'Testmodus: Es sind kein echtes Abonnement und kein echtes Geld betroffen.',
    'heading' => 'Abonnement kündigen',
    'plan' => 'Tarif: :plan',
    'access' => [
        'default' => 'Wenn Sie kündigen, endet Ihr Abonnement am :date. Bis dahin können Sie alles wie gewohnt nutzen.',
        'paused' => 'Ihr Abonnement ist derzeit pausiert. Wenn Sie kündigen, wird es nicht fortgesetzt und endet am :date.',
    ],
    'money' => [
        'none' => 'Nach der Kündigung berechnen wir keine weiteren Gebühren. Gebühren für bereits bezahlte Zeiträume werden nicht erstattet.',
        'period' => 'Die Gebühr für den laufenden Zeitraum wird am Ende des Zeitraums noch in Rechnung gestellt; danach berechnen wir keine weiteren Gebühren.',
        'usage' => 'Ihre Nutzung im laufenden Zeitraum wird am Ende des Zeitraums noch in Rechnung gestellt; danach berechnen wir keine weiteren Gebühren. Bereits bezahlte Gebühren werden nicht erstattet.',
    ],
    'money_past_due' => 'Bereits fällige, noch nicht bezahlte Gebühren entfallen durch die Kündigung nicht.',
    'statutory' => 'Ein gesetzliches Widerrufsrecht oder andere gesetzliche Rechte bleiben von der Kündigung unberührt.',
    'reason' => [
        'label' => 'Warum kündigen Sie? (optional)',
        'none' => 'Keine Angabe',
        'text_label' => 'Anmerkung (optional)',
        'text_hint' => 'Höchstens 500 Zeichen. Bitte geben Sie keine personenbezogenen Daten ein. Wir bewahren die Anmerkung zwei Jahre auf und löschen sie dann.',
    ],
    'reasons' => [
        'too_expensive' => 'Zu teuer',
        'not_using' => 'Ich nutze es zu wenig',
        'missing_features' => 'Mir fehlt eine Funktion, die ich brauche',
        'switching_service' => 'Ich wechsle zu einem anderen Dienst',
        'technical_issues' => 'Technische Probleme',
        'temporary_pause' => 'Ich brauche es nur vorübergehend nicht',
        'other' => 'Sonstiges',
    ],
    'offer' => [
        'heading' => 'Ein Angebot, falls Sie bleiben',
        'intro' => 'Wenn Sie nicht kündigen, erhalten Sie diesen Rabatt: :discount. Sie müssen ihn nicht annehmen: Die Kündigung bleibt ein einziger Klick.',
        'discount' => ':benefit :duration',
        'percent' => ':percent Rabatt',
        'amount' => ':amount Rabatt',
        'duration' => [
            'once' => 'auf Ihre nächste Rechnung',
            'repeating' => 'für den nächsten Abrechnungszeitraum|für die nächsten :count Abrechnungszeiträume',
            'forever' => 'für die gesamte Laufzeit des Abonnements',
        ],
        'accept' => 'Bleiben und Rabatt nutzen',
        'unavailable' => 'Dieses Angebot ist nicht mehr verfügbar. Sie können weiterhin kündigen.',
    ],
    'cancel_button' => 'Jetzt kündigen',
    'back' => 'Zurück, nicht kündigen',
    'done' => [
        'cancelled' => [
            'title' => 'Ihr Abonnement ist gekündigt',
            'body' => 'Ihr Abonnement endet am :date. Bis dahin können Sie alles wie gewohnt nutzen.',
            'resume' => 'Falls Sie es sich anders überlegen, kann die Kündigung vor diesem Zeitpunkt zurückgenommen werden. Wenden Sie sich dazu an den Anbieter.',
        ],
        'offer_accepted' => [
            'title' => 'Danke, dass Sie bleiben',
            'body' => 'Ihr Rabatt ist erfasst: :discount. Ihr Abonnement läuft unverändert weiter.',
        ],
        'close' => 'Sie können diese Seite schließen.',
        'back' => 'Zurück zum Dienst',
    ],
    'states' => [
        'used' => ['title' => 'Dieser Link wurde bereits verwendet', 'body' => 'Über diesen Link wurde bereits gekündigt oder ein Angebot angenommen. Für Änderungen fordern Sie beim Anbieter einen neuen Link an.'],
        'expired' => ['title' => 'Der Link ist abgelaufen', 'body' => 'Aus Sicherheitsgründen ist der Link nur kurz gültig. Fordern Sie beim Anbieter einen neuen Link an; auch damit ist die Kündigung ein Schritt.'],
        'not_found' => ['title' => 'Link nicht gefunden', 'body' => 'Prüfen Sie den Link oder fordern Sie beim Anbieter einen neuen an.'],
    ],
];
