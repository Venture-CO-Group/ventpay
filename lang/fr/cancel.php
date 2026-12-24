<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). Same keys and
// placeholders as lang/en/cancel.php (CancellationFlowTest).
return [
    'title' => ':service – résilier l’abonnement',
    'test_mode' => 'Mode test : aucun abonnement réel ni argent réel n’est concerné.',
    'heading' => 'Résilier votre abonnement',
    'plan' => 'Formule : :plan',
    'access' => [
        'default' => 'Si vous résiliez, votre abonnement prend fin le :date. D’ici là, vous pouvez tout utiliser comme avant.',
        'paused' => 'Votre abonnement est actuellement suspendu. Si vous résiliez, il ne reprendra pas et prendra fin le :date.',
    ],
    'money' => [
        'none' => 'Après la résiliation, aucun autre frais ne sera facturé. Les frais des périodes déjà payées ne sont pas remboursés.',
        'period' => 'Les frais de la période en cours seront encore facturés à la fin de la période ; ensuite, aucun autre frais ne sera facturé.',
        'usage' => 'Votre consommation de la période en cours sera encore facturée à la fin de la période ; ensuite, aucun autre frais ne sera facturé. Les frais déjà payés ne sont pas remboursés.',
    ],
    'money_past_due' => 'La résiliation n’annule pas les frais déjà dus et encore impayés.',
    'statutory' => 'La résiliation n’affecte pas votre droit de rétractation ni les autres droits que vous tenez de la loi.',
    'reason' => [
        'label' => 'Pourquoi résiliez-vous ? (facultatif)',
        'none' => 'Je préfère ne pas répondre',
        'text_label' => 'Commentaire (facultatif)',
        'text_hint' => '500 caractères au maximum. Merci de ne pas indiquer de données personnelles. Nous conservons le commentaire deux ans, puis nous le supprimons.',
    ],
    'reasons' => [
        'too_expensive' => 'Trop cher',
        'not_using' => 'Je ne l’utilise pas assez',
        'missing_features' => 'Il manque une fonctionnalité dont j’ai besoin',
        'switching_service' => 'Je passe à un autre service',
        'technical_issues' => 'Problèmes techniques',
        'temporary_pause' => 'Je n’en ai pas besoin pour un temps',
        'other' => 'Autre',
    ],
    'offer' => [
        'heading' => 'Une offre si vous restez',
        'intro' => 'Si vous ne résiliez pas, nous vous offrons cette réduction : :discount. Vous n’êtes pas obligé de l’accepter : la résiliation reste un seul bouton.',
        'discount' => ':benefit :duration',
        'percent' => ':percent de réduction',
        'amount' => ':amount de réduction',
        'duration' => [
            'once' => 'sur votre prochaine facture',
            'repeating' => 'pour la prochaine période de facturation|pour les :count prochaines périodes de facturation',
            'forever' => 'pendant toute la durée de l’abonnement',
        ],
        'accept' => 'Rester et profiter de la réduction',
        'unavailable' => 'Cette offre n’est plus disponible. Vous pouvez toujours résilier.',
    ],
    'cancel_button' => 'Résilier mon abonnement',
    'back' => 'Retour, sans résilier',
    'done' => [
        'cancelled' => [
            'title' => 'Votre abonnement est résilié',
            'body' => 'Votre abonnement prend fin le :date. D’ici là, vous pouvez tout utiliser comme avant.',
            'resume' => 'Si vous changez d’avis, la résiliation peut être annulée avant cette date. Contactez pour cela le prestataire.',
        ],
        'offer_accepted' => [
            'title' => 'Merci de rester',
            'body' => 'Votre réduction est enregistrée : :discount. Votre abonnement continue sans changement.',
        ],
        'close' => 'Vous pouvez fermer cette page.',
        'back' => 'Retour au service',
    ],
    'states' => [
        'used' => ['title' => 'Ce lien a déjà été utilisé', 'body' => 'Une résiliation ou une offre acceptée a déjà été enregistrée avec ce lien. Pour toute modification, demandez un nouveau lien au prestataire.'],
        'expired' => ['title' => 'Ce lien a expiré', 'body' => 'Pour des raisons de sécurité, le lien n’est valable que peu de temps. Demandez un nouveau lien au prestataire ; la résiliation reste alors une seule étape.'],
        'not_found' => ['title' => 'Lien introuvable', 'body' => 'Vérifiez le lien ou demandez-en un nouveau au prestataire.'],
    ],
];
