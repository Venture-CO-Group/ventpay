<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — paiement',
    'button' => 'Payer :amount',
    'test_mode' => 'Mode test : aucun argent réel n’est débité.',
    'mandate_heading' => 'Enregistrement de votre carte',
    'mandate_accept' => 'J’accepte que :merchant débite cette carte ultérieurement, comme décrit ci-dessus.',
    'mandate_checkout' => 'J’accepte que :merchant enregistre cette carte et la débite ultérieurement pour :purposes, au plus :cap par débit et :per_day, selon les conditions (version :version) affichées en entier sur la page précédente.',
    'mandate_daily_limit' => 'au plus :count débit par jour|au plus :count débits par jour',
    'purposes' => [
        'deposit' => 'Acompte',
        'balance' => 'Solde',
        'full' => 'Paiement intégral',
        'pass' => 'Abonnement',
    ],
    'states' => [
        'paid' => 'Ce paiement a déjà été effectué. Merci.',
        'processing' => 'Un paiement sur ce lien est en cours de traitement. Merci de ne pas payer à nouveau.',
        'expired' => 'Ce lien de paiement a expiré. Demandez-en un nouveau au commerçant.',
        'revoked' => 'Ce lien de paiement n’est plus valable. Demandez-en un nouveau au commerçant.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'Lien de paiement épuisé', 'body' => 'Ce lien a ouvert autant de pages de paiement qu’il le pouvait. Demandez-en un nouveau au commerçant.'],
        'done' => ['title' => 'Paiement reçu', 'body' => 'Merci. Vous pouvez fermer cette page.'],
        'canceled' => ['title' => 'Paiement non finalisé', 'body' => 'Aucun montant n’a été débité. Rouvrez le lien reçu pour payer.'],
        'unavailable' => ['title' => 'Le paiement ne peut pas démarrer', 'body' => 'Aucun montant n’a été débité. Réessayez dans quelques minutes.'],
        'challenge' => ['title' => 'Vérification auprès de votre banque', 'body' => 'Votre banque souhaite vérifier ce paiement. Rien n’a encore été débité. Continuez pour terminer la vérification.', 'button' => 'Continuer vers la vérification de la banque'],
        'not_found' => ['title' => 'Lien de paiement introuvable', 'body' => 'Vérifiez le lien ou demandez-en un nouveau au commerçant.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Payer avec une carte enregistrée',
    'cards_intro' => 'Utilisez une carte enregistrée chez nous. Elle n\'est transmise à :merchant que si vous acceptez ci-dessous.',
    'card_label' => ':brand se terminant par :last4, expire :expiry',
    'card_label_no_expiry' => ':brand se terminant par :last4',
    'card_button' => 'Payer :amount avec cette carte',
    'card_accept' => 'J\'accepte que :merchant puisse débiter cette carte plus tard, comme décrit dans les conditions d\'enregistrement de carte ci-dessus.',
    'card_errors' => [
        'mandate_not_accepted' => 'Veuillez cocher la case pour accepter les conditions avant de payer.',
        'card_not_available' => 'Cette carte ne peut pas être utilisée pour ce paiement. Veuillez en choisir une autre.',
        'card_declined' => 'La carte a été refusée. Rien n\'a été débité. Veuillez essayer une autre carte.',
    ],
];
