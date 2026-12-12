<?php

declare(strict_types=1);

// ventPay's hosted onboarding page (/m/onboarding, Connect V5a). Every product
// locale carries the same keys (HostedOnboardingTranslationsTest).
return [
    'title' => ':merchant — configuración de la cuenta de pagos',
    'intro' => ':merchant configura aquí su cuenta de pagos: datos de la empresa, representante, cuenta bancaria. Tarda unos minutos.',
    'start' => 'Iniciar la configuración',
    'back' => 'Volver a la aplicación',
    'webview_title' => 'Abre esta página en el navegador',
    'webview_body' => 'Esta página no funciona dentro de la aplicación. Ábrela en el navegador del sistema (Safari o Chrome); la aplicación lo hace si vuelves a iniciar la configuración desde ella.',
    'test_mode' => 'Modo de prueba: no se crea ninguna cuenta real.',
    'page' => [
        'loading' => 'Cargando…',
        'failed' => 'No se pudo cargar la configuración. Comprueba la conexión y vuelve a intentarlo.',
        'gone' => 'Esta página de configuración ha caducado. Vuelve a empezar desde la aplicación.',
        'retry' => 'Reintentar',
        'back' => 'Volver a la aplicación',
        'done' => 'Listo — volver a la aplicación',
        'test_mode' => 'Modo de prueba: no se crea ninguna cuenta real.',
        'no_component' => 'Controlador de prueba: no hay formulario de configuración.',
    ],
    'messages' => [
        'gone' => ['title' => 'El enlace de configuración ya no es válido', 'body' => 'Este enlace ya se usó o ha caducado. Vuelve a iniciar la configuración desde la aplicación.'],
        'unavailable' => ['title' => 'La configuración no está disponible ahora', 'body' => 'Vuelve a intentarlo más tarde o contacta con el soporte de la aplicación.'],
        'not_found' => ['title' => 'Enlace de configuración no encontrado', 'body' => 'Vuelve a iniciar la configuración desde la aplicación.'],
        'webview' => ['title' => 'Abre esta página en el navegador', 'body' => 'Esta página no funciona dentro de la aplicación. Vuelve a iniciar la configuración desde la aplicación.'],
    ],
];
