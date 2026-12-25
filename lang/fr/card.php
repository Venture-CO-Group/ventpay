<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). Same keys and
// placeholders as the base locale.
return [
    'title' => ':merchant – mettre à jour votre carte',
    'test_mode' => 'Mode test : aucune carte ni aucun argent réels ne sont concernés.',
    'plan' => 'Abonnement : :plan',
    'heading' => 'Mettre à jour votre carte de paiement',
    'amount_due' => 'est dû et n’a pas encore été payé. Avec une nouvelle carte, nous réessaierons le paiement.',
    'intro' => 'Le bouton vous mène à la page carte de notre prestataire de paiement. Vous y saisissez les données de la carte, pas sur cette page ; :merchant ne voit jamais votre numéro de carte complet.',
    'button' => 'Continuer vers la page carte sécurisée',
    'secure' => 'Ce lien est utilisable une seule fois et valable 72 heures.',
    'states' => [
        'used' => ['title' => 'Votre carte a déjà été mise à jour', 'body' => 'Ce lien a déjà été utilisé. Pour changer à nouveau de carte, demandez un nouveau lien au prestataire.'],
        'expired' => ['title' => 'Ce lien a expiré', 'body' => 'Pour des raisons de sécurité, le lien n’est valable que pour une durée limitée. Demandez un nouveau lien au prestataire.'],
        'not_found' => ['title' => 'Lien introuvable', 'body' => 'Vérifiez le lien ou demandez-en un nouveau au prestataire.'],
        'unavailable' => ['title' => 'La page carte n’est pas disponible pour le moment', 'body' => 'Rien n’a changé. Veuillez réessayer un peu plus tard avec le même lien.'],
        'done' => ['title' => 'Merci', 'body' => 'Si vous avez enregistré une carte, le prestataire de paiement nous la confirme sous peu et nous réessaierons tout paiement en attente. Vous pouvez fermer cette page.'],
        'canceled' => ['title' => 'Aucune modification', 'body' => 'Votre carte n’a pas été modifiée. Tant qu’il est valable, vous pouvez recommencer avec le lien reçu par e-mail.'],
    ],
];
