<?php

declare(strict_types=1);

// The hosted card update page (/p/card, M7.6, ADR 0007). Same keys and
// placeholders as the base locale.
return [
    'title' => ':merchant – actualiza tu tarjeta',
    'test_mode' => 'Modo de prueba: no afecta a ninguna tarjeta ni dinero reales.',
    'plan' => 'Suscripción: :plan',
    'heading' => 'Actualiza tu tarjeta de pago',
    'amount_due' => 'está pendiente y aún no se ha pagado. Con una tarjeta nueva volveremos a intentar el cobro.',
    'intro' => 'El botón te lleva a la página de tarjeta de nuestro proveedor de pagos. Allí introduces los datos de la tarjeta, no en esta página; :merchant nunca ve el número completo de tu tarjeta.',
    'button' => 'Continuar a la página de tarjeta segura',
    'secure' => 'Este enlace se puede usar una sola vez y es válido durante 72 horas.',
    'states' => [
        'used' => ['title' => 'Tu tarjeta ya se ha actualizado', 'body' => 'Este enlace ya se ha utilizado. Si necesitas cambiar la tarjeta de nuevo, pide un enlace nuevo al proveedor.'],
        'expired' => ['title' => 'Este enlace ha caducado', 'body' => 'Por seguridad, el enlace solo es válido durante un tiempo limitado. Pide un enlace nuevo al proveedor.'],
        'not_found' => ['title' => 'Enlace no encontrado', 'body' => 'Comprueba el enlace o pide uno nuevo al proveedor.'],
        'unavailable' => ['title' => 'La página de tarjeta no está disponible ahora', 'body' => 'No ha cambiado nada. Inténtalo de nuevo un poco más tarde con el mismo enlace.'],
        'done' => ['title' => 'Gracias', 'body' => 'Si guardaste una tarjeta, el proveedor de pagos nos la confirmará en breve y volveremos a intentar cualquier pago pendiente. Puedes cerrar esta página.'],
        'canceled' => ['title' => 'No se ha hecho ningún cambio', 'body' => 'Tu tarjeta no ha cambiado. Mientras sea válido, puedes empezar de nuevo con el enlace del correo.'],
    ],
];
