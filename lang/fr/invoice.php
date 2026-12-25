<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – facture',
    'test_mode' => 'Mode test : ceci n’est pas une vraie facture et aucun argent réel n’est en jeu.',
    'heading' => 'Facture',
    'number' => 'Numéro de facture',
    'issued_on' => 'Date d’émission',
    'due_on' => 'Date d’échéance',
    'status_label' => 'Statut',
    'not_issued' => 'Le document est en cours d’émission. Le numéro de facture et le PDF apparaîtront ici une fois émis.',
    'items' => 'Lignes',
    'net' => 'HT',
    'tax' => 'TVA',
    'gross' => 'TTC',
    'net_total' => 'Total HT',
    'tax_total' => 'Total TVA',
    'gross_total' => 'Total TTC',
    'download' => 'Télécharger la facture (PDF)',
    'pdf_not_ready' => 'Le PDF de la facture est en cours de préparation. Revenez un peu plus tard avec le même lien.',
    'buyer_note' => 'Cette page n’affiche que ce qui est nécessaire pour identifier le document. Les informations de l’acheteur et du vendeur figurent dans le PDF.',
    'status' => [
        'open' => 'En attente de paiement',
        'paid' => 'Payée',
        'void' => 'Annulée',
        'uncollectible' => 'Irrécouvrable',
        'credited' => 'Créditée',
        'draft' => 'En préparation',
    ],
    'kind' => [
        'subscription' => 'Abonnement',
        'proration_credit' => 'Avoir au prorata',
        'proration_debit' => 'Débit au prorata',
        'usage' => 'Consommation',
        'one_time' => 'Frais ponctuels',
        'discount' => 'Remise',
        'token_package' => 'Pack de jetons',
    ],
    'states' => [
        'not_found' => ['title' => 'Lien introuvable', 'body' => 'Vérifiez le lien ou demandez-en un nouveau au prestataire. Les liens sont valables 90 jours.'],
        'pdf_unavailable' => ['title' => 'Le PDF n’est pas encore disponible', 'body' => 'La facture n’a pas encore été émise ou archivée. Rien n’est cassé : réessayez un peu plus tard avec le même lien.'],
    ],
];
