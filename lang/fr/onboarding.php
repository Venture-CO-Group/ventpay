<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — configuration du compte de paiement',
    'intro' => ':merchant configure ici son compte de paiement : informations sur l\'entreprise, représentant, compte bancaire. Cela prend quelques minutes.',
    'start' => 'Commencer la configuration',
    'back' => 'Retour à l\'application',
    'webview_title' => 'Ouvrez cette page dans votre navigateur',
    'webview_body' => 'Cette page ne fonctionne pas dans l\'application. Ouvrez-la dans le navigateur du système (Safari ou Chrome) — l\'application le fait si vous relancez la configuration depuis celle-ci.',
    'test_mode' => 'Mode test : aucun compte réel n\'est créé.',
    'page' => [
        'loading' => 'Chargement…',
        'failed' => 'La configuration n\'a pas pu se charger. Vérifiez votre connexion et réessayez.',
        'gone' => 'Cette page de configuration a expiré. Recommencez depuis l\'application.',
        'retry' => 'Réessayer',
        'back' => 'Retour à l\'application',
        'done' => 'Terminé — retour à l\'application',
        'test_mode' => 'Mode test : aucun compte réel n\'est créé.',
        'no_component' => 'Pilote de test : aucun formulaire de configuration à afficher.',
    ],
    'messages' => [
        'gone' => ['title' => 'Lien de configuration expiré', 'body' => 'Ce lien a déjà été utilisé ou a expiré. Relancez la configuration depuis l\'application.'],
        'unavailable' => ['title' => 'Configuration indisponible pour le moment', 'body' => 'Veuillez réessayer plus tard ou contacter le support de l\'application.'],
        'not_found' => ['title' => 'Lien de configuration introuvable', 'body' => 'Veuillez relancer la configuration depuis l\'application.'],
        'webview' => ['title' => 'Ouvrez cette page dans votre navigateur', 'body' => 'Cette page ne fonctionne pas dans l\'application. Relancez la configuration depuis l\'application.'],
    ],
];
